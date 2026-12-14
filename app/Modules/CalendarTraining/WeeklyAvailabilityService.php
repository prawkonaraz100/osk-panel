<?php

namespace App\Modules\CalendarTraining;

use App\Modules\ResourcesCore\ResourceDomainException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class WeeklyAvailabilityService
{
    public function __construct(
        private readonly AvailabilityScopeAuthorizer $scope,
        private readonly AvailabilitySlotService $slots,
        private readonly ScheduleClaimService $claims,
        private readonly InstructorAbsenceService $absences,
    ) {}

    /**
     * @param  array{instructor_id:string,vehicle_id?:?string,location_id?:?string,starts_at:string,ends_at:string,weeks:int}  $input
     * @return array{created:list<array<string,mixed>>,skipped:int}
     */
    public function generate(string $sessionId, array $input, string $requestId): array
    {
        $actor = $this->scope->requireCreate($sessionId, $input['instructor_id']);
        $zone = CalendarOrganizationTimezone::forOrganization($actor['organization_id']);
        $start = CarbonImmutable::parse($input['starts_at'])->setTimezone($zone);
        $end = CarbonImmutable::parse($input['ends_at'])->setTimezone($zone);
        if ($input['weeks'] < 1 || $input['weeks'] > 12 || $start >= $end || $start->toDateString() !== $end->toDateString()) {
            throw ResourceDomainException::rule('Weekly availability requires 1–12 weeks and a positive same-day interval.');
        }

        return DB::transaction(function () use ($sessionId, $input, $requestId, $actor, $start, $end, $zone): array {
            $organizationId = $actor['organization_id'];
            DB::table('organizations')->where('id', $organizationId)->lockForUpdate()->firstOrFail();
            $current = $this->scope->requireCreate($sessionId, $input['instructor_id']);
            if ($current['id'] !== $actor['id'] || $current['organization_id'] !== $organizationId) {
                throw ResourceDomainException::notFound();
            }
            $resources = array_filter([
                'instructor_id' => $input['instructor_id'],
                'vehicle_id' => $input['vehicle_id'] ?? null,
                'location_id' => $input['location_id'] ?? null,
            ]);
            $this->claims->lockAvailabilityPublicationResources($organizationId, $input['instructor_id'], $input['vehicle_id'] ?? null, $input['location_id'] ?? null);

            $created = [];
            $skipped = 0;
            for ($week = 0; $week < $input['weeks']; $week++) {
                $weekStart = $start->addWeeks($week);
                $weekEnd = $end->addWeeks($week);
                if ($weekStart->format('H:i:s') !== $start->format('H:i:s')
                    || $weekEnd->format('H:i:s') !== $end->format('H:i:s')
                    || $weekStart->offset !== $weekEnd->offset
                    || $weekStart->diffInMinutes($weekEnd) !== $start->diffInMinutes($end)
                    || ! CalendarOrganizationTimezone::isUniqueLocalMinute($weekStart, $zone)
                    || ! CalendarOrganizationTimezone::isUniqueLocalMinute($weekEnd, $zone)) {
                    throw ResourceDomainException::rule('A weekly availability occurrence falls on an invalid or ambiguous local time. Split the generation around the daylight-saving transition.');
                }
                $from = $weekStart->toIso8601String();
                $to = $weekEnd->toIso8601String();
                $occupied = $this->absences->overlaps($organizationId, $input['instructor_id'], $from, $to);
                foreach ($resources as $column => $id) {
                    $claimed = DB::table('calendar_resource_claims')->where('organization_id', $organizationId)
                        ->where($column, $id)->where('starts_at', '<', $to)->where('ends_at', '>', $from)->exists();
                    $overlapping = DB::table('availability_slots')->where('organization_id', $organizationId)
                        ->where($column, $id)->whereIn('status', ['available', 'booked'])
                        ->where('starts_at', '<', $to)->where('ends_at', '>', $from)->exists();
                    if ($claimed || $overlapping) {
                        $occupied = true;

                        break;
                    }
                }
                if ($occupied) {
                    $skipped++;

                    continue;
                }

                $created[] = $this->slots->create($sessionId, [
                    'instructor_id' => $input['instructor_id'],
                    'vehicle_id' => $input['vehicle_id'] ?? null,
                    'location_id' => $input['location_id'] ?? null,
                    'starts_at' => $from,
                    'ends_at' => $to,
                ], $requestId);
            }

            return ['created' => $created, 'skipped' => $skipped];
        });
    }
}
