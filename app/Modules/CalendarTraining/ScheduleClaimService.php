<?php

namespace App\Modules\CalendarTraining;

use App\Modules\ResourcesCore\ResourceDomainException;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

final class ScheduleClaimService
{
    private const RESOURCE_COLUMNS = [
        'student' => 'student_id',
        'instructor' => 'instructor_id',
        'vehicle' => 'vehicle_id',
        'location' => 'location_id',
    ];

    private const RESOURCE_ORDER = [
        'student' => 0,
        'instructor' => 1,
        'vehicle' => 2,
        'location' => 3,
    ];

    public function replaceForTrainingSession(
        string $organizationId,
        string $trainingSessionId,
        string $studentId,
        string $instructorId,
        ?string $vehicleId,
        ?string $locationId,
        string $startsAt,
        string $endsAt,
    ): void {
        $this->replace(
            $organizationId,
            'training_session',
            $trainingSessionId,
            $this->desiredResources($studentId, $instructorId, $vehicleId, $locationId),
            $startsAt,
            $endsAt,
        );
    }

    public function releaseTrainingSession(string $organizationId, string $trainingSessionId): void
    {
        $this->release($organizationId, 'training_session', $trainingSessionId);
    }

    /** @param list<string> $studentIds */
    public function replaceForGroupTrainingSession(
        string $organizationId,
        string $groupTrainingSessionId,
        string $instructorId,
        array $studentIds,
        string $startsAt,
        string $endsAt,
    ): void {
        $desired = [['kind' => 'instructor', 'id' => $instructorId]];
        foreach (array_values(array_unique($studentIds)) as $studentId) {
            $desired[] = ['kind' => 'student', 'id' => $studentId];
        }

        $this->replace(
            $organizationId,
            'group_training_session',
            $groupTrainingSessionId,
            $desired,
            $startsAt,
            $endsAt,
        );
    }

    public function releaseGroupTrainingSession(string $organizationId, string $groupTrainingSessionId): void
    {
        $this->release($organizationId, 'group_training_session', $groupTrainingSessionId);
    }

    public function replaceForCalendarEvent(
        string $organizationId,
        string $eventId,
        ?string $studentId,
        ?string $instructorId,
        ?string $vehicleId,
        ?string $locationId,
        string $startsAt,
        string $endsAt,
    ): void {
        $this->replace(
            $organizationId,
            'calendar_event',
            $eventId,
            $this->desiredResources($studentId, $instructorId, $vehicleId, $locationId),
            $startsAt,
            $endsAt,
        );
    }

    public function releaseCalendarEvent(string $organizationId, string $eventId): void
    {
        $this->release($organizationId, 'calendar_event', $eventId);
    }

    public function replaceForAvailabilityBooking(
        string $organizationId,
        string $slotId,
        string $studentId,
        ?string $instructorId,
        ?string $vehicleId,
        ?string $locationId,
        string $startsAt,
        string $endsAt,
    ): void {
        $this->replace(
            $organizationId,
            'availability_slot_booking',
            $slotId,
            $this->desiredResources($studentId, $instructorId, $vehicleId, $locationId),
            $startsAt,
            $endsAt,
        );
    }

    /**
     * Serialize publication eligibility checks with actual resource-claim writers.
     * Publication itself never creates a claim.
     */
    public function lockAvailabilityPublicationResources(string $organizationId, ?string $instructorId, ?string $vehicleId, ?string $locationId): void
    {
        $this->assertTransaction();
        $this->lockResources($organizationId, $this->desiredResources(null, $instructorId, $vehicleId, $locationId));
    }

    /**
     * Acquire the same transaction locks as claim writers before learner offer
     * revalidation. Always include the student in canonical resource order.
     * This method does not create claims or authorize a booking.
     */
    public function lockAvailabilityBookingResources(string $organizationId, string $studentId, ?string $instructorId, ?string $vehicleId, ?string $locationId): void
    {
        $this->assertTransaction();
        $this->lockResources($organizationId, $this->desiredResources($studentId, $instructorId, $vehicleId, $locationId));
    }

    public function lockAvailabilityRescheduleResources(
        string $organizationId,
        string $studentId,
        ?string $oldInstructorId,
        ?string $oldVehicleId,
        ?string $oldLocationId,
        ?string $newInstructorId,
        ?string $newVehicleId,
        ?string $newLocationId,
    ): void {
        $this->assertTransaction();
        $resources = [
            ...$this->desiredResources($studentId, $oldInstructorId, $oldVehicleId, $oldLocationId),
            ...$this->desiredResources($studentId, $newInstructorId, $newVehicleId, $newLocationId),
        ];
        $this->lockResources($organizationId, $resources);
    }

    /**
     * Read-only counterpart to replaceForTrainingSession. It uses the same
     * half-open resource claims and instructor-absence authority as writes.
     *
     * @return list<array{resource:string,source_kind:string,starts_at:string,ends_at:string}>
     */
    public function inspectTrainingSessionConflicts(
        string $organizationId,
        string $studentId,
        string $instructorId,
        ?string $vehicleId,
        ?string $locationId,
        string $startsAt,
        string $endsAt,
        ?string $excludeTrainingSessionId = null,
    ): array {
        $conflicts = [];
        foreach ($this->desiredResources($studentId, $instructorId, $vehicleId, $locationId) as $resource) {
            $column = self::RESOURCE_COLUMNS[$resource['kind']];
            $rows = DB::table('calendar_resource_claims')
                ->where('organization_id', $organizationId)
                ->where($column, $resource['id'])
                ->when($excludeTrainingSessionId !== null, function (Builder $query) use ($excludeTrainingSessionId): void {
                    $query->where(function (Builder $owner) use ($excludeTrainingSessionId): void {
                        $owner->where('claim_owner_kind', '!=', 'training_session')
                            ->orWhere('claim_owner_id', '!=', $excludeTrainingSessionId);
                    });
                })
                ->whereRaw(
                    "tstzrange(starts_at, ends_at, '[)') && tstzrange(CAST(? AS timestamptz), CAST(? AS timestamptz), '[)')",
                    [$startsAt, $endsAt],
                )
                ->orderBy('starts_at')
                ->limit(10)
                ->get(['claim_owner_kind', 'starts_at', 'ends_at']);

            foreach ($rows as $row) {
                $conflicts[] = [
                    'resource' => $resource['kind'],
                    'source_kind' => (string) $row->claim_owner_kind,
                    'starts_at' => CarbonImmutable::parse((string) $row->starts_at)->toIso8601String(),
                    'ends_at' => CarbonImmutable::parse((string) $row->ends_at)->toIso8601String(),
                ];
            }
        }

        if (app(InstructorAbsenceService::class)->overlaps($organizationId, $instructorId, $startsAt, $endsAt)) {
            $conflicts[] = [
                'resource' => 'instructor_absence',
                'source_kind' => 'instructor_absence',
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
            ];
        }

        usort($conflicts, static fn (array $left, array $right): int => strcmp($left['starts_at'], $right['starts_at'])
            ?: strcmp($left['resource'], $right['resource'])
            ?: strcmp($left['source_kind'], $right['source_kind']));

        return $conflicts;
    }

    public function releaseAvailabilityBooking(string $organizationId, string $slotId): void
    {
        $this->release($organizationId, 'availability_slot_booking', $slotId);
    }

    public function transferAvailabilityBookingToTrainingSession(
        string $organizationId,
        string $slotId,
        string $trainingSessionId,
        string $studentId,
        string $instructorId,
        ?string $vehicleId,
        ?string $locationId,
        string $startsAt,
        string $endsAt,
    ): void {
        $this->assertTransaction();

        $desired = $this->desiredResources($studentId, $instructorId, $vehicleId, $locationId);
        $existingRows = DB::table('calendar_resource_claims')
            ->where('organization_id', $organizationId)
            ->where('claim_owner_kind', 'availability_slot_booking')
            ->where('claim_owner_id', $slotId)
            ->get();
        $existing = $this->resourcesFromClaims($existingRows->all());
        $matchingIntervalCount = DB::table('calendar_resource_claims')
            ->where('organization_id', $organizationId)
            ->where('claim_owner_kind', 'availability_slot_booking')
            ->where('claim_owner_id', $slotId)
            ->whereRaw(
                'starts_at = CAST(? AS timestamptz) AND ends_at = CAST(? AS timestamptz)',
                [$startsAt, $endsAt],
            )
            ->count();

        if (count($existing) !== count($desired)
            || $matchingIntervalCount !== count($desired)
            || $this->resourceKeys($existing) !== $this->resourceKeys($desired)) {
            throw ResourceDomainException::conflict(
                'AvailabilitySlot booking claims do not match the reservation being formalized.',
            );
        }

        $this->release($organizationId, 'availability_slot_booking', $slotId);
        $this->replace(
            $organizationId,
            'training_session',
            $trainingSessionId,
            $desired,
            $startsAt,
            $endsAt,
        );
    }

    /**
     * @param  list<array{kind:string,id:string}>  $desired
     */
    private function replace(
        string $organizationId,
        string $ownerKind,
        string $ownerId,
        array $desired,
        string $startsAt,
        string $endsAt,
    ): void {
        $this->assertTransaction();

        $existingRows = DB::table('calendar_resource_claims')
            ->where('organization_id', $organizationId)
            ->where('claim_owner_kind', $ownerKind)
            ->where('claim_owner_id', $ownerId)
            ->get();
        $existing = $this->resourcesFromClaims($existingRows->all());

        $this->lockResources($organizationId, [...$existing, ...$desired]);

        foreach ($desired as $resource) {
            if ($resource['kind'] === 'instructor' && app(InstructorAbsenceService::class)->overlaps($organizationId, $resource['id'], $startsAt, $endsAt)) {
                throw new ResourceDomainException('CALENDAR_RESOURCE_CONFLICT', 409, 'Instructor is absent in the requested time range.');
            }
            $column = self::RESOURCE_COLUMNS[$resource['kind']];
            $conflict = DB::table('calendar_resource_claims')
                ->where('organization_id', $organizationId)
                ->where($column, $resource['id'])
                ->where(function ($query) use ($ownerKind, $ownerId): void {
                    $query->where('claim_owner_kind', '!=', $ownerKind)
                        ->orWhere('claim_owner_id', '!=', $ownerId);
                })
                ->whereRaw(
                    "tstzrange(starts_at, ends_at, '[)') && tstzrange(CAST(? AS timestamptz), CAST(? AS timestamptz), '[)')",
                    [$startsAt, $endsAt],
                )
                ->exists();

            if ($conflict) {
                throw new ResourceDomainException(
                    'CALENDAR_RESOURCE_CONFLICT',
                    409,
                    ucfirst($resource['kind']).' is already occupied in the requested time range.',
                );
            }
        }

        DB::table('calendar_resource_claims')
            ->where('organization_id', $organizationId)
            ->where('claim_owner_kind', $ownerKind)
            ->where('claim_owner_id', $ownerId)
            ->delete();

        $now = now();
        foreach ($desired as $resource) {
            $row = [
                'id' => (string) Str::uuid7(),
                'organization_id' => $organizationId,
                'claim_owner_kind' => $ownerKind,
                'claim_owner_id' => $ownerId,
                'student_id' => null,
                'instructor_id' => null,
                'vehicle_id' => null,
                'location_id' => null,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'created_at' => $now,
            ];
            $row[self::RESOURCE_COLUMNS[$resource['kind']]] = $resource['id'];
            DB::table('calendar_resource_claims')->insert($row);
        }
    }

    private function release(string $organizationId, string $ownerKind, string $ownerId): void
    {
        $this->assertTransaction();

        $rows = DB::table('calendar_resource_claims')
            ->where('organization_id', $organizationId)
            ->where('claim_owner_kind', $ownerKind)
            ->where('claim_owner_id', $ownerId)
            ->get();

        $this->lockResources($organizationId, $this->resourcesFromClaims($rows->all()));

        DB::table('calendar_resource_claims')
            ->where('organization_id', $organizationId)
            ->where('claim_owner_kind', $ownerKind)
            ->where('claim_owner_id', $ownerId)
            ->delete();
    }

    /**
     * @return list<array{kind:string,id:string}>
     */
    private function desiredResources(
        ?string $studentId,
        ?string $instructorId,
        ?string $vehicleId,
        ?string $locationId,
    ): array {
        $resources = [];
        if ($studentId !== null) {
            $resources[] = ['kind' => 'student', 'id' => $studentId];
        }
        if ($instructorId !== null) {
            $resources[] = ['kind' => 'instructor', 'id' => $instructorId];
        }
        if ($vehicleId !== null) {
            $resources[] = ['kind' => 'vehicle', 'id' => $vehicleId];
        }
        if ($locationId !== null) {
            $resources[] = ['kind' => 'location', 'id' => $locationId];
        }

        return $resources;
    }

    /**
     * @param  array<int, \stdClass>  $rows
     * @return list<array{kind:string,id:string}>
     */
    private function resourcesFromClaims(array $rows): array
    {
        $resources = [];
        foreach ($rows as $row) {
            foreach (self::RESOURCE_COLUMNS as $kind => $column) {
                $value = $row->{$column} ?? null;
                if (is_string($value) && $value !== '') {
                    $resources[] = ['kind' => $kind, 'id' => $value];
                }
            }
        }

        return $resources;
    }

    /**
     * @param  list<array{kind:string,id:string}>  $resources
     * @return list<string>
     */
    private function resourceKeys(array $resources): array
    {
        $keys = array_map(
            static fn (array $resource): string => $resource['kind'].'|'.$resource['id'],
            $resources,
        );
        sort($keys);

        return array_values(array_unique($keys));
    }

    /**
     * @param  list<array{kind:string,id:string}>  $resources
     */
    private function lockResources(string $organizationId, array $resources): void
    {
        $unique = [];
        foreach ($resources as $resource) {
            $unique[$resource['kind'].'|'.$resource['id']] = $resource;
        }
        $resources = array_values($unique);

        usort($resources, static function (array $left, array $right): int {
            $rank = self::RESOURCE_ORDER[$left['kind']] <=> self::RESOURCE_ORDER[$right['kind']];

            return $rank !== 0 ? $rank : strcmp($left['id'], $right['id']);
        });

        foreach ($resources as $resource) {
            $key = 'calendar-resource|'.$organizationId.'|'.$resource['kind'].'|'.$resource['id'];
            DB::selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$key]);
        }
    }

    private function assertTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Schedule claims must be changed inside a PostgreSQL business transaction.');
        }
    }
}
