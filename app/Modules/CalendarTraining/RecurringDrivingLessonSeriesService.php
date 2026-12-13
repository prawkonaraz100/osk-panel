<?php

namespace App\Modules\CalendarTraining;

use App\Modules\ResourcesCore\ResourceDomainException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class RecurringDrivingLessonSeriesService
{
    public function __construct(
        private readonly TrainingSessionService $training,
    ) {}

    /**
     * @param  array{course_enrollment_id:string,starts_at:string,ends_at:string,weeks:int,instructor_id:string,vehicle_id?:?string,location_id?:?string,display_name?:?string}  $input
     * @return array{created:list<array<string,mixed>>,weeks:int}
     */
    public function create(string $sessionId, array $input, string $requestId): array
    {
        $zone = 'Europe/Warsaw';
        try {
            $start = CarbonImmutable::parse($input['starts_at'])->setTimezone($zone);
            $end = CarbonImmutable::parse($input['ends_at'])->setTimezone($zone);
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

        return DB::transaction(function () use ($sessionId, $input, $requestId, $start, $end, $weeks, $duration): array {
            $created = [];
            for ($week = 0; $week < $weeks; $week++) {
                $occurrenceStart = $start->addWeeks($week);
                $occurrenceEnd = $end->addWeeks($week);
                if ($occurrenceStart->format('H:i') !== $start->format('H:i')
                    || $occurrenceEnd->format('H:i') !== $end->format('H:i')
                    || $occurrenceStart->toDateString() !== $occurrenceEnd->toDateString()
                    || ! $this->isUniqueWarsawMinute($occurrenceStart)
                    || ! $this->isUniqueWarsawMinute($occurrenceEnd)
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
    private function isUniqueWarsawMinute(CarbonImmutable $instant): bool
    {
        $zone = new \\DateTimeZone('Europe/Warsaw');
        $local = $instant->format('Y-m-d H:i');
        $wallClock = \\DateTimeImmutable::createFromFormat('!Y-m-d H:i', $local, new \\DateTimeZone('UTC'));
        if ($wallClock === false) {
            return false;
        }

        $transitions = $zone->getTransitions($wallClock->getTimestamp() - 86400, $wallClock->getTimestamp() + 86400) ?: [];
        $offsets = array_unique(array_map(static fn (array $transition): int => (int) $transition['offset'], $transitions));
        $matches = 0;
        foreach ($offsets as $offset) {
            $candidate = (new \\DateTimeImmutable('@'.($wallClock->getTimestamp() - $offset)))->setTimezone($zone);
            if ($candidate->format('Y-m-d H:i') === $local) {
                $matches++;
            }
        }

        return $matches === 1;
    }

}
