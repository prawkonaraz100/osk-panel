<?php

namespace App\Modules\CalendarTraining;

use App\Modules\AuditNotification\AtomicAuditOutbox;
use App\Modules\ResourcesCore\ResourceDomainException;
use Illuminate\Support\Facades\DB;

final class InstructorWeeklyTemplateService
{
    public function __construct(
        private readonly AvailabilityScopeAuthorizer $scope,
        private readonly AtomicAuditOutbox $audit,
    ) {}

    /** @return array{intervals:list<array{day:int,start:string,end:string}>} */
    public function read(string $sessionId, string $instructorId): array
    {
        $actor = $this->scope->requireCreate($sessionId, $instructorId);
        $this->assertInstructor($actor['organization_id'], $instructorId);
        $raw = DB::table('organization_settings')->where('organization_id', $actor['organization_id'])->value('preferences');
        $preferences = json_decode((string) ($raw ?? '{}'), true);

        return ['intervals' => $preferences['instructor_weekly_templates'][$instructorId] ?? []];
    }

    /**
     * @param  list<array{day:int,start:string,end:string}>  $intervals
     * @return array{intervals:list<array{day:int,start:string,end:string}>}
     */
    public function replace(string $sessionId, string $instructorId, array $intervals, string $requestId): array
    {
        if (count($intervals) > 28) {
            throw ResourceDomainException::rule('At most 28 weekly intervals are allowed.');
        }
        usort($intervals, static fn (array $a, array $b): int => [$a['day'], $a['start']] <=> [$b['day'], $b['start']]);
        $previous = [];
        foreach ($intervals as $interval) {
            $day = $interval['day'];
            if ($day < 1 || $day > 7
                || ! preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $interval['start'])
                || ! preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $interval['end'])
                || $interval['start'] >= $interval['end']
                || (isset($previous[$day]) && $previous[$day] > $interval['start'])) {
                throw ResourceDomainException::rule('Weekly intervals must be valid, same-day and non-overlapping.');
            }
            $previous[$day] = $interval['end'];
        }

        $snapshot = $this->scope->requireCreate($sessionId, $instructorId);

        return DB::transaction(function () use ($sessionId, $instructorId, $intervals, $requestId, $snapshot): array {
            $organizationId = $snapshot['organization_id'];
            DB::table('organizations')->where('id', $organizationId)->lockForUpdate()->firstOrFail();
            $actor = $this->scope->requireCreate($sessionId, $instructorId);
            if ($actor['organization_id'] !== $organizationId || $actor['id'] !== $snapshot['id']) {
                throw ResourceDomainException::notFound();
            }
            $this->assertInstructor($organizationId, $instructorId);
            $settings = DB::table('organization_settings')->where('organization_id', $organizationId)->lockForUpdate()->firstOrFail();
            $preferences = json_decode((string) ($settings->preferences ?? '{}'), true, 512, JSON_THROW_ON_ERROR);
            $before = $preferences['instructor_weekly_templates'][$instructorId] ?? [];
            if ($before === $intervals) {
                return ['intervals' => $intervals];
            }
            $preferences['instructor_weekly_templates'][$instructorId] = $intervals;
            $version = (int) $settings->version + 1;
            DB::table('organization_settings')->where('organization_id', $organizationId)->update([
                'preferences' => json_encode($preferences, JSON_THROW_ON_ERROR),
                'version' => $version,
                'updated_at' => now(),
            ]);
            $this->audit->recordOrganizationEvent(
                $organizationId, $actor['id'], $actor['user_id'],
                'organization.settings.updated', 'organization', $organizationId, $requestId,
                ['fields' => ['instructor_weekly_templates'], 'version' => (int) $settings->version],
                ['fields' => ['instructor_weekly_templates'], 'version' => $version],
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
