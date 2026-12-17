<?php

namespace App\Modules\CalendarTraining;

use App\Modules\AuditNotification\AtomicAuditOutbox;
use App\Modules\ResourcesCore\ResourceDomainException;
use App\Support\OrganizationLocalDateTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class InstructorAbsenceService
{
    public function __construct(
        private readonly AvailabilityScopeAuthorizer $scope,
        private readonly AtomicAuditOutbox $audit,
        private readonly BulkDrivingLessonRescheduleService $bulkReschedule,
    ) {}

    /** @return array{intervals:list<array{starts_at:string,ends_at:string}>} */
    public function read(string $sessionId, string $instructorId): array
    {
        $actor = $this->scope->requireCreate($sessionId, $instructorId);
        $this->assertInstructor($actor['organization_id'], $instructorId);

        return ['intervals' => $this->intervals($actor['organization_id'], $instructorId)];
    }

    /**
     * Return a read-only, tenant-scoped preview of claims that would prevent
     * an instructor absence from being saved. No schedule state is changed.
     *
     * @return array{conflicts:list<array{kind:string,id:string,starts_at:string,ends_at:string,status:?string}>,truncated:bool}
     */
    public function previewConflicts(string $sessionId, string $instructorId, string $from, string $to): array
    {
        $actor = $this->scope->requireCreate($sessionId, $instructorId);
        $this->assertInstructor($actor['organization_id'], $instructorId);
        $start = CarbonImmutable::parse($from);
        $end = CarbonImmutable::parse($to);
        if ($end <= $start || $start->diffInDays($end) > 90) {
            throw ResourceDomainException::rule('Absence conflict preview range must be positive and no longer than 90 days.');
        }

        $organizationId = $actor['organization_id'];
        $claims = DB::table('calendar_resource_claims as claims')
            ->leftJoin('training_sessions as sessions', function ($join): void {
                $join->on('sessions.id', '=', 'claims.claim_owner_id')
                    ->on('sessions.organization_id', '=', 'claims.organization_id')
                    ->where('claims.claim_owner_kind', '=', 'training_session');
            })
            ->where('claims.organization_id', $organizationId)
            ->where('claims.instructor_id', $instructorId)
            ->where('claims.starts_at', '<', $end->toIso8601String())
            ->where('claims.ends_at', '>', $start->toIso8601String())
            ->orderBy('claims.starts_at')
            ->limit(101)
            ->get([
                'claims.claim_owner_kind',
                'claims.claim_owner_id',
                'claims.starts_at',
                'claims.ends_at',
                'sessions.status',
            ]);

        $conflicts = $claims->map(static function (\stdClass $row): array {
            $kind = match ($row->claim_owner_kind) {
                'training_session' => 'driving_lesson',
                'calendar_event' => 'calendar_event',
                'group_training_session' => 'group_training_session',
                'availability_slot_booking' => 'availability_booking',
                default => 'calendar_claim',
            };

            return [
                'kind' => $kind,
                'id' => (string) $row->claim_owner_id,
                'starts_at' => (string) $row->starts_at,
                'ends_at' => (string) $row->ends_at,
                'status' => $row->status === null ? null : (string) $row->status,
            ];
        })->all();

        $availableSlots = DB::table('availability_slots')
            ->where('organization_id', $organizationId)
            ->where('instructor_id', $instructorId)
            ->where('status', 'available')
            ->where('starts_at', '<', $end->toIso8601String())
            ->where('ends_at', '>', $start->toIso8601String())
            ->orderBy('starts_at')
            ->limit(101)
            ->get(['id', 'starts_at', 'ends_at']);

        foreach ($availableSlots as $slot) {
            $conflicts[] = [
                'kind' => 'available_slot',
                'id' => (string) $slot->id,
                'starts_at' => (string) $slot->starts_at,
                'ends_at' => (string) $slot->ends_at,
                'status' => 'available',
            ];
        }

        usort($conflicts, static fn (array $left, array $right): int => $left['starts_at'] <=> $right['starts_at']);
        $truncated = count($conflicts) > 100;

        return ['conflicts' => array_slice($conflicts, 0, 100), 'truncated' => $truncated];
    }

    /**
     * Atomically move every conflicting planned practical lesson and persist
     * the instructor absence. Non-lesson claims must be resolved separately.
     *
     * @param  list<array{starts_at:string,ends_at:string}>  $intervals
     * @param  list<array{training_session_id:string,version:int,starts_at:string,ends_at:string,instructor_id:string,vehicle_id:?string,location_id:?string}>  $updates
     * @return array{intervals:list<array{starts_at:string,ends_at:string}>,rescheduled_count:int,updated:list<array<string,mixed>>}
     */
    public function resolveAndReplace(
        string $sessionId,
        string $instructorId,
        array $intervals,
        array $updates,
        string $requestId,
    ): array {
        if (count($updates) > 20) {
            throw ResourceDomainException::rule('An absence resolution plan can move at most 20 practical lessons.');
        }

        $snapshot = $this->scope->requireCreate($sessionId, $instructorId);

        return DB::transaction(function () use ($sessionId, $instructorId, $intervals, $updates, $requestId, $snapshot): array {
            $organizationId = (string) $snapshot['organization_id'];
            DB::table('organizations')->where('id', $organizationId)->lockForUpdate()->firstOrFail();
            $actor = $this->scope->requireCreate($sessionId, $instructorId);
            if ($actor['organization_id'] !== $organizationId || $actor['id'] !== $snapshot['id']) {
                throw ResourceDomainException::notFound();
            }

            $expectedIds = [];
            foreach ($intervals as $interval) {
                $preview = $this->previewConflicts(
                    $sessionId,
                    $instructorId,
                    $interval['starts_at'],
                    $interval['ends_at'],
                );
                if ($preview['truncated']) {
                    throw ResourceDomainException::rule('Narrow the absence interval: conflict preview is limited to 100 entries.');
                }
                foreach ($preview['conflicts'] as $conflict) {
                    if ($conflict['kind'] !== 'driving_lesson') {
                        throw ResourceDomainException::conflict('Resolve non-driving calendar conflicts or published availability slots separately before saving this absence.');
                    }
                    $expectedIds[$conflict['id']] = true;
                }
            }

            $expected = array_keys($expectedIds);
            $provided = array_column($updates, 'training_session_id');
            sort($expected);
            sort($provided);
            if ($expected !== $provided) {
                throw ResourceDomainException::conflict('The resolution plan must include every and only conflicting driving lesson. Refresh the preview and try again.');
            }
            if (count($expected) > 20) {
                throw ResourceDomainException::rule('An absence resolution plan can move at most 20 practical lessons. Narrow the absence interval or resolve it in smaller steps.');
            }

            if ($expected !== []) {
                $rows = DB::table('training_sessions')
                    ->where('organization_id', $organizationId)
                    ->whereIn('id', $expected)
                    ->orderBy('id')
                    ->get()
                    ->keyBy('id');

                if ($rows->count() !== count($expected)) {
                    throw ResourceDomainException::notFound('One or more conflicting driving lessons are no longer available.');
                }
                foreach ($expected as $id) {
                    $row = $rows->get($id);
                    if ($row === null || $row->session_type !== 'practical' || $row->status !== 'planned'
                        || (string) $row->instructor_id !== $instructorId) {
                        throw ResourceDomainException::conflict('A conflicting lesson is no longer a planned practical lesson assigned to this instructor. Refresh the preview.');
                    }
                }
            }

            /** @var list<array<string,mixed>> $updatedRows */
            $updatedRows = [];
            if ($expected !== []) {
                $rescheduleResult = $this->bulkReschedule->reschedule($sessionId, $updates, $requestId);
                $updatedRows = $rescheduleResult['updated'];
            }
            $saved = $this->replace($sessionId, $instructorId, $intervals, $requestId);

            return [
                'intervals' => $saved['intervals'],
                'rescheduled_count' => count($updatedRows),
                'updated' => $updatedRows,
            ];
        });
    }

    /** @return list<array{starts_at:string,ends_at:string}> */
    private function intervals(string $organizationId, string $instructorId): array
    {
        $raw = DB::table('organization_settings')->where('organization_id', $organizationId)->value('preferences');
        $preferences = json_decode((string) ($raw ?? '{}'), true);

        return $preferences['instructor_absences'][$instructorId] ?? [];
    }

    public function overlaps(string $organizationId, string $instructorId, string $from, string $to): bool
    {
        foreach ($this->intervals($organizationId, $instructorId) as $interval) {
            if (CarbonImmutable::parse($interval['starts_at']) < CarbonImmutable::parse($to)
                && CarbonImmutable::parse($interval['ends_at']) > CarbonImmutable::parse($from)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array{starts_at:string,ends_at:string}>  $intervals
     * @return array{intervals:list<array{starts_at:string,ends_at:string}>}
     */
    public function replace(string $sessionId, string $instructorId, array $intervals, string $requestId): array
    {
        $snapshot = $this->scope->requireCreate($sessionId, $instructorId);
        if (count($intervals) > 100) {
            throw ResourceDomainException::rule('At most 100 absence intervals are allowed.');
        }
        $timezone = (string) DB::table('organizations')->where('id', $snapshot['organization_id'])->value('timezone');
        foreach ($intervals as &$interval) {
            $start = CarbonImmutable::parse((string) OrganizationLocalDateTime::toUtc($interval['starts_at'], $timezone))->utc();
            $end = CarbonImmutable::parse((string) OrganizationLocalDateTime::toUtc($interval['ends_at'], $timezone))->utc();
            if ($start >= $end) {
                throw ResourceDomainException::rule('An absence requires a positive interval.');
            }
            $interval = ['starts_at' => $start->toIso8601String(), 'ends_at' => $end->toIso8601String()];
        }
        unset($interval);
        usort($intervals, static fn (array $a, array $b): int => $a['starts_at'] <=> $b['starts_at']);

        return DB::transaction(function () use ($sessionId, $instructorId, $intervals, $requestId, $snapshot): array {
            $organizationId = $snapshot['organization_id'];
            DB::table('organizations')->where('id', $organizationId)->lockForUpdate()->firstOrFail();
            $actor = $this->scope->requireCreate($sessionId, $instructorId);
            if ($actor['organization_id'] !== $organizationId || $actor['id'] !== $snapshot['id']) {
                throw ResourceDomainException::notFound();
            }
            $this->assertInstructor($organizationId, $instructorId);
            app(ScheduleClaimService::class)->lockAvailabilityPublicationResources($organizationId, $instructorId, null, null);
            $settings = DB::table('organization_settings')->where('organization_id', $organizationId)->lockForUpdate()->firstOrFail();
            $preferences = json_decode((string) ($settings->preferences ?? '{}'), true, 512, JSON_THROW_ON_ERROR);
            $before = $preferences['instructor_absences'][$instructorId] ?? [];
            if ($before === $intervals) {
                return ['intervals' => $intervals];
            }
            foreach ($intervals as $interval) {
                foreach (['availability_slots', 'calendar_resource_claims'] as $table) {
                    $query = DB::table($table)->where('organization_id', $organizationId)
                        ->where('instructor_id', $instructorId)
                        ->where('starts_at', '<', $interval['ends_at'])->where('ends_at', '>', $interval['starts_at']);
                    if ($table === 'availability_slots') {
                        $query->whereIn('status', ['available', 'booked']);
                    }
                    if ($query->exists()) {
                        throw ResourceDomainException::rule('Resolve existing availability or calendar conflicts before saving an absence.');
                    }
                }
            }
            $preferences['instructor_absences'][$instructorId] = $intervals;
            $version = (int) $settings->version + 1;
            DB::table('organization_settings')->where('organization_id', $organizationId)->update([
                'preferences' => json_encode($preferences, JSON_THROW_ON_ERROR),
                'version' => $version,
                'updated_at' => now(),
            ]);
            $this->audit->recordOrganizationEvent(
                $organizationId, $actor['id'], $actor['user_id'],
                'organization.settings.updated', 'organization', $organizationId, $requestId,
                ['fields' => ['instructor_absences'], 'version' => (int) $settings->version],
                ['fields' => ['instructor_absences'], 'version' => $version],
            );

            return ['intervals' => $intervals];
        });
    }

    private function assertInstructor(string $organizationId, string $instructorId): void
    {
        if (! DB::table('staff_profiles')->where('organization_id', $organizationId)
            ->where('id', $instructorId)->whereNull('archived_at')->exists()) {
            throw ResourceDomainException::notFound();
        }
    }
}
