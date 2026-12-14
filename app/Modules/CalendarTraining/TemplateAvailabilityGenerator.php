<?php

namespace App\Modules\CalendarTraining;

use App\Modules\ResourcesCore\ResourceDomainException;
use App\Support\OrganizationLocalDateTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class TemplateAvailabilityGenerator
{
    public function __construct(
        private readonly AvailabilityScopeAuthorizer $scope,
        private readonly InstructorWeeklyTemplateService $templates,
        private readonly WeeklyAvailabilityService $weekly,
    ) {}

    /**
     * @param  array{from:string,to:string,duration_minutes:int,vehicle_id?:?string,location_id?:?string}  $input
     * @return array{created:list<array<string,mixed>>,skipped:int}
     */
    public function generate(string $sessionId, string $instructorId, array $input, string $requestId): array
    {
        $actor = $this->scope->requireCreate($sessionId, $instructorId);
        $zone = (string) DB::table('organizations')->where('id', $actor['organization_id'])->value('timezone');
        $from = CarbonImmutable::parse($input['from'], $zone)->startOfDay();
        $to = CarbonImmutable::parse($input['to'], $zone)->startOfDay();
        $duration = $input['duration_minutes'];
        if ($from > $to || $to > $from->addDays(13) || $duration < 30 || $duration > 180) {
            throw ResourceDomainException::rule('Select up to 14 days and a slot duration of 30–180 minutes.');
        }

        return DB::transaction(function () use ($sessionId, $instructorId, $input, $requestId, $actor, $from, $to, $duration, $zone): array {
            DB::table('organizations')->where('id', $actor['organization_id'])->lockForUpdate()->firstOrFail();
            $current = $this->scope->requireCreate($sessionId, $instructorId);
            if ($current['organization_id'] !== $actor['organization_id'] || $current['id'] !== $actor['id']) {
                throw ResourceDomainException::notFound();
            }
            $intervals = $this->templates->read($sessionId, $instructorId)['intervals'];
            $candidates = [];
            for ($day = $from; $day <= $to; $day = $day->addDay()) {
                foreach ($intervals as $interval) {
                    if ($interval['day'] !== $day->dayOfWeekIso) {
                        continue;
                    }
                    $start = CarbonImmutable::parse($day->toDateString().' '.$interval['start'], $zone);
                    $end = CarbonImmutable::parse($day->toDateString().' '.$interval['end'], $zone);
                    if ($start->format('H:i') !== $interval['start'] || $end->format('H:i') !== $interval['end']
                        || ! OrganizationLocalDateTime::isUniqueLocalMinute($start->toDateTimeImmutable(), $zone)
                        || ! OrganizationLocalDateTime::isUniqueLocalMinute($end->toDateTimeImmutable(), $zone)) {
                        throw ResourceDomainException::rule('Intervals on a daylight-saving transition day require manual scheduling.');
                    }
                    for ($slot = $start; $slot->addMinutes($duration) <= $end; $slot = $slot->addMinutes($duration)) {
                        $candidates[] = [$slot->toIso8601String(), $slot->addMinutes($duration)->toIso8601String()];
                        if (count($candidates) > 200) {
                            throw ResourceDomainException::rule('A generation request may contain at most 200 slots.');
                        }
                    }
                }
            }

            $created = [];
            $skipped = 0;
            foreach ($candidates as [$start, $end]) {
                $result = $this->weekly->generate($sessionId, [
                    'instructor_id' => $instructorId,
                    'vehicle_id' => $input['vehicle_id'] ?? null,
                    'location_id' => $input['location_id'] ?? null,
                    'starts_at' => $start,
                    'ends_at' => $end,
                    'weeks' => 1,
                ], $requestId);
                $created = [...$created, ...$result['created']];
                $skipped += $result['skipped'];
            }

            return ['created' => $created, 'skipped' => $skipped];
        });
    }
}
