<?php

namespace App\Modules\CalendarTraining;

use App\Modules\ResourcesCore\ResourceDomainException;
use App\Support\OrganizationLocalDateTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class RecurringDrivingLessonSeriesService
{
    public function __construct(
        private readonly TrainingSessionService $training,
        private readonly TrainingSessionScopeAuthorizer $scope,
    ) {}

    /**
     * @param  array{course_enrollment_id:string,starts_at:string,ends_at:string,weeks:int,instructor_id:string,vehicle_id?:?string,location_id?:?string,display_name?:?string}  $input
     * @return array{created:list<array<string,mixed>>,weeks:int}
     */
    public function create(string $sessionId, array $input, string $requestId): array
    {
        $membership = $this->scope->requireCourseForCreate($sessionId, 'training_sessions.create', $input['course_enrollment_id'], $input['instructor_id']);
        $zone = (string) DB::table('organizations')->where('id', $membership['organization_id'])->value('timezone');
        try {
            $startUtc = OrganizationLocalDateTime::toUtc($input['starts_at'], $zone);
            $endUtc = OrganizationLocalDateTime::toUtc($input['ends_at'], $zone);
            $start = CarbonImmutable::parse((string) $startUtc)->setTimezone($zone);
            $end = CarbonImmutable::parse((string) $endUtc)->setTimezone($zone);
        } catch (\Throwable) {
            throw ResourceDomainException::rule('Recurring lesson dates must be valid date-time values.');
        }

        $weeks = $input['weeks'];
        $duration = $start->diffInMinutes($end);
        if ($weeks < 2 || $weeks > 12 || $start >= $end
            || $start->toDateString() !== $end->toDateString()
            || $duration < 15 || $duration > 240) {
            throw ResourceDomainException::rule('A recurring series requires 2–12 weekly lessons on the same local day, lasting 15–240 minutes.');
        }

        return DB::transaction(function () use ($sessionId, $input, $requestId, $start, $end, $weeks, $duration, $zone): array {
            $created = [];
            for ($week = 0; $week < $weeks; $week++) {
                $occurrenceStart = $start->addWeeks($week);
                $occurrenceEnd = $end->addWeeks($week);
                if ($occurrenceStart->format('H:i') !== $start->format('H:i')
                    || $occurrenceEnd->format('H:i') !== $end->format('H:i')
                    || $occurrenceStart->toDateString() !== $occurrenceEnd->toDateString()
                    || ! OrganizationLocalDateTime::isUniqueLocalMinute($occurrenceStart->toDateTimeImmutable(), $zone)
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

            return ['created' => $created, 'weeks' => $weeks];
        });
    }

}
