<?php

namespace App\Modules\CalendarTraining;

use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\ResourcesCore\ResourceDomainException;
use App\Support\OrganizationLocalDateTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class RecurringDrivingLessonSeriesService
{
    public function __construct(
        private readonly TrainingSessionService $training,
        private readonly TenantAuthorizer $tenantAuthorizer,
    ) {}

    /**
     * @param  array{course_enrollment_id:string,starts_at:string,ends_at:string,weeks:int,weekdays?:list<int>,instructor_id:string,vehicle_id?:?string,location_id?:?string,display_name?:?string}  $input
     * @return array{created:list<array<string,mixed>>,weeks:int}
     */
    public function create(string $sessionId, array $input, string $requestId): array
    {
        $organizationId = $this->tenantAuthorizer->activeMembershipForSession($sessionId)['organization_id'];
        $zone = CalendarOrganizationTimezone::forOrganization($organizationId);
        try {
            $startUtc = OrganizationLocalDateTime::toUtc($input['starts_at'], $zone);
            $endUtc = OrganizationLocalDateTime::toUtc($input['ends_at'], $zone);
            $start = CarbonImmutable::parse((string) $startUtc)->setTimezone($zone);
            $end = CarbonImmutable::parse((string) $endUtc)->setTimezone($zone);
        } catch (\Throwable) {
            throw ResourceDomainException::rule('Recurring lesson dates must be valid date-time values.');
        }

        $weeks = $input['weeks'];
        $weekdays = $input['weekdays'] ?? [$start->isoWeekday()];
        $weekdays = array_values(array_unique($weekdays));
        sort($weekdays);
        $duration = $start->diffInMinutes($end);
        if ($weeks < 2 || $weeks > 12 || $weekdays === []
            || array_filter($weekdays, static fn (int $day): bool => $day < 1 || $day > 7) !== []
            || ! in_array($start->isoWeekday(), $weekdays, true)
            || $start >= $end || $start->toDateString() !== $end->toDateString()
            || $duration < 15 || $duration > 240) {
            throw ResourceDomainException::rule('A recurring series requires 2–12 weeks, selected weekdays including the first date, and lessons lasting 15–240 minutes.');
        }

        return DB::transaction(function () use ($sessionId, $input, $requestId, $start, $end, $weeks, $weekdays, $duration, $zone): array {
            $created = [];
            $firstWeek = $start->startOfWeek(CarbonImmutable::MONDAY);
            for ($week = 0; $week < $weeks; $week++) {
                foreach ($weekdays as $weekday) {
                    $occurrenceDate = $firstWeek->addWeeks($week)->addDays($weekday - 1);
                    if ($occurrenceDate->toDateString() < $start->toDateString()) {
                        continue;
                    }
                    $occurrenceStart = $occurrenceDate->setTime($start->hour, $start->minute, $start->second);
                    $occurrenceEnd = $occurrenceDate->setTime($end->hour, $end->minute, $end->second);
                    if (! OrganizationLocalDateTime::isUniqueLocalMinute($occurrenceStart->toDateTimeImmutable(), $zone)
                        || ! OrganizationLocalDateTime::isUniqueLocalMinute($occurrenceEnd->toDateTimeImmutable(), $zone)
                        || $occurrenceStart->diffInMinutes($occurrenceEnd) !== $duration) {
                        throw ResourceDomainException::rule('A weekly occurrence falls on an invalid local time or daylight-saving boundary; schedule that date separately.');
                    }

                    $created[] = $this->training->create($sessionId, $input['course_enrollment_id'], [
                        'session_type' => 'practical',
                        'starts_at' => $occurrenceStart->toIso8601String(),
                        'ends_at' => $occurrenceEnd->toIso8601String(),
                        'instructor_id' => $input['instructor_id'],
                        'vehicle_id' => $input['vehicle_id'] ?? null,
                        'location_id' => $input['location_id'] ?? null,
                        'display_name' => $input['display_name'] ?? null,
                    ], $requestId);
                }
            }

            return ['created' => $created, 'weeks' => $weeks];
        });
    }
}
