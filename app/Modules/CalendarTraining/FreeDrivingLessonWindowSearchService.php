<?php

namespace App\Modules\CalendarTraining;

use App\Modules\ResourcesCore\ResourceDomainException;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;

final class FreeDrivingLessonWindowSearchService
{
    private const DURATIONS = [30, 45, 60, 90, 120];

    public function __construct(private readonly CalendarEventScopeAuthorizer $scope) {}

    /** @param array{from:string,to:string,duration_minutes:int|string,instructor_id?:?string,vehicle_id?:?string,location_id?:?string,student_id?:?string} $filters
     * @return array{timezone:string,range:array{from:string,to:string},duration_minutes:int,candidates:list<array<string,mixed>>,truncated:bool,limit:int,read_only:bool}
     */
    public function search(string $sessionId, array $filters): array
    {
        $visibility = $this->scope->visibility($sessionId);
        $organizationId = (string) $visibility['membership']['organization_id'];
        $timezone = CalendarOrganizationTimezone::forOrganization($organizationId);
        $from = CarbonImmutable::createFromFormat('!Y-m-d', $filters['from'], $timezone);
        $to = CarbonImmutable::createFromFormat('!Y-m-d', $filters['to'], $timezone);
        if ($from === null || $to === null || $from->toDateString() !== $filters['from']
            || $to->toDateString() !== $filters['to'] || $to->lessThan($from)
            || $from->diffInDays($to) > 89) {
            throw ResourceDomainException::rule('Select an ordered OSK-local date range of at most 90 inclusive days.');
        }

        $duration = (int) $filters['duration_minutes'];
        if (! in_array($duration, self::DURATIONS, true)) {
            throw ResourceDomainException::rule('Lesson duration must be 30, 45, 60, 90 or 120 minutes.');
        }

        $instructorId = $filters['instructor_id'] ?? null;
        $vehicleId = $filters['vehicle_id'] ?? null;
        $locationId = $filters['location_id'] ?? null;
        $studentId = $filters['student_id'] ?? null;

        if ($studentId !== null && ! $visibility['unrestricted']
            && ! in_array($studentId, $visibility['assigned_student_ids'], true)) {
            throw ResourceDomainException::notFound();
        }
        if ($locationId !== null && ! $visibility['unrestricted']
            && ! in_array($locationId, $visibility['assigned_location_ids'], true)) {
            throw ResourceDomainException::notFound();
        }
        if ($instructorId !== null && $visibility['own_instructor_id'] !== null
            && $instructorId !== $visibility['own_instructor_id']) {
            throw ResourceDomainException::notFound();
        }

        $instructors = DB::table('staff_profiles')
            ->where('organization_id', $organizationId)
            ->whereNull('archived_at')
            ->whereExists(function ($subquery): void {
                $subquery->selectRaw('1')->from('staff_type_assignments as sta')
                    ->whereColumn('sta.staff_profile_id', 'staff_profiles.id')
                    ->where('sta.staff_type_code', 'Instructor');
            })
            ->when($instructorId !== null, fn ($query) => $query->where('id', $instructorId))
            ->when($visibility['own_instructor_id'] !== null, fn ($query) => $query->where('id', $visibility['own_instructor_id']))
            ->when(! $visibility['unrestricted'] && $visibility['own_instructor_id'] === null && $visibility['assigned_location_ids'] !== [],
                fn ($query) => $query->whereExists(function ($subquery) use ($organizationId, $visibility): void {
                    $subquery->selectRaw('1')->from('staff_location_assignments as sla')
                        ->whereColumn('sla.staff_profile_id', 'staff_profiles.id')
                        ->where('sla.organization_id', $organizationId)
                        ->whereIn('sla.location_id', $visibility['assigned_location_ids']);
                }))
            ->when(! $visibility['unrestricted'] && $visibility['own_instructor_id'] === null
                && $visibility['assigned_student_ids'] !== [] && $visibility['assigned_location_ids'] === [],
                function ($query) use ($organizationId, $visibility): void {
                    $query->whereExists(function ($subquery) use ($organizationId, $visibility): void {
                        $subquery->selectRaw('1')->from('course_enrollments as ce')
                            ->whereColumn('ce.lead_instructor_id', 'staff_profiles.id')
                            ->where('ce.organization_id', $organizationId)
                            ->whereIn('ce.student_id', $visibility['assigned_student_ids']);
                    });
                })
            ->orderBy('id')
            ->limit(100)
            ->get(['id']);

        if ($instructorId !== null && ! $instructors->contains('id', $instructorId)) {
            throw ResourceDomainException::notFound();
        }
        if ($vehicleId !== null && ! DB::table('vehicles')->where('organization_id', $organizationId)->where('id', $vehicleId)->whereNull('archived_at')->exists()) {
            throw ResourceDomainException::notFound();
        }
        if ($locationId !== null && ! DB::table('locations')->where('organization_id', $organizationId)->where('id', $locationId)->whereNull('archived_at')->exists()) {
            throw ResourceDomainException::notFound();
        }
        if ($studentId !== null && ! DB::table('students')->where('organization_id', $organizationId)->where('id', $studentId)->whereNull('archived_at')->exists()) {
            throw ResourceDomainException::notFound();
        }

        $raw = DB::table('organization_settings')->where('organization_id', $organizationId)->value('preferences');
        $preferences = json_decode((string) ($raw ?? '{}'), true, 512, JSON_THROW_ON_ERROR);
        $candidates = [];
        $blockedWindows = [];
        $blockedTruncated = false;
        $truncated = false;
        foreach ($instructors as $instructor) {
            $template = $preferences['instructor_weekly_templates'][(string) $instructor->id] ?? [];
            $absences = $preferences['instructor_absences'][(string) $instructor->id] ?? [];
            for ($day = $from; $day <= $to; $day = $day->addDay()) {
                foreach ($template as $interval) {
                    if ((int) ($interval['day'] ?? 0) !== $day->dayOfWeekIso) {
                        continue;
                    }
                    $start = CarbonImmutable::createFromFormat('!Y-m-d H:i', $day->toDateString().' '.$interval['start'], $timezone);
                    $end = CarbonImmutable::createFromFormat('!Y-m-d H:i', $day->toDateString().' '.$interval['end'], $timezone);
                    if ($start === null || $end === null || $start->format('H:i') !== $interval['start']
                        || $end->format('H:i') !== $interval['end'] || $end <= $start) {
                        continue;
                    }
                    // Build candidate boundaries in local wall-clock time. Stepping an instant
                    // across a DST transition can silently turn a requested 60-minute
                    // lesson into a shifted 01:00–03:00 interval or leak a slot past
                    // the configured local end of the instructor's work window.
                    $wallClockZone = new DateTimeZone('UTC');
                    $wallStart = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $day->toDateString().' '.$interval['start'], $wallClockZone);
                    $wallEnd = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $day->toDateString().' '.$interval['end'], $wallClockZone);
                    if ($wallStart === false || $wallEnd === false) {
                        continue;
                    }
                    for ($wallSlot = $wallStart; $wallSlot->modify('+'.$duration.' minutes') <= $wallEnd; $wallSlot = $wallSlot->modify('+'.$duration.' minutes')) {
                        $wallSlotEnd = $wallSlot->modify('+'.$duration.' minutes');
                        $localStart = $wallSlot->format('Y-m-d H:i');
                        $localEnd = $wallSlotEnd->format('Y-m-d H:i');
                        $slot = CarbonImmutable::createFromFormat('!Y-m-d H:i', $localStart, $timezone);
                        $slotEnd = CarbonImmutable::createFromFormat('!Y-m-d H:i', $localEnd, $timezone);
                        if ($slot === null || $slotEnd === null
                            || $slot->format('Y-m-d H:i') !== $localStart
                            || $slotEnd->format('Y-m-d H:i') !== $localEnd
                            || ! CalendarOrganizationTimezone::isUniqueLocalMinute($slot, $timezone)
                            || ! CalendarOrganizationTimezone::isUniqueLocalMinute($slotEnd, $timezone)) {
                            continue;
                        }
                        $startUtc = $slot->utc();
                        $endUtc = $slotEnd->utc();
                        $fromIso = $startUtc->toIso8601String();
                        $toIso = $endUtc->toIso8601String();
                        $absent = false;
                        foreach ($absences as $absence) {
                            if (CarbonImmutable::parse($absence['starts_at']) < $endUtc
                                && CarbonImmutable::parse($absence['ends_at']) > $startUtc) {
                                $absent = true;
                                break;
                            }
                        }
                        $reasons = $this->conflictReasons($organizationId, (string) $instructor->id, $vehicleId, $locationId, $studentId, $fromIso, $toIso);
                        if ($absent) {
                            $reasons[] = 'instructor_absence';
                        }
                        $publishedWindow = DB::table('availability_slots')
                            ->where('organization_id', $organizationId)
                            ->where('instructor_id', (string) $instructor->id)
                            ->where('status', 'available')
                            ->whereNull('booked_student_id')
                            ->whereNull('training_session_id')
                            ->where('starts_at', '<=', $fromIso)
                            ->where('ends_at', '>=', $toIso)
                            ->when($vehicleId !== null, fn ($query) => $query->where('vehicle_id', $vehicleId))
                            ->when($locationId !== null, fn ($query) => $query->where('location_id', $locationId))
                            ->exists();
                        $window = [
                            'starts_at' => $fromIso, 'ends_at' => $toIso, 'timezone' => $timezone,
                            'instructor_id' => (string) $instructor->id, 'vehicle_id' => $vehicleId,
                            'location_id' => $locationId, 'duration_minutes' => $duration,
                            'published_window' => $publishedWindow,
                        ];
                        if ($reasons !== []) {
                            $blockedWindows[] = [...$window, 'kind' => 'blocked_window', 'reasons' => array_values(array_unique($reasons))];
                            if (count($blockedWindows) > 100) {
                                $blockedTruncated = true;
                                $blockedWindows = array_slice($blockedWindows, 0, 100);
                            }

                            continue;
                        }
                        $candidates[] = [
                            ...$window,
                            'kind' => 'suggested_free_window',
                        ];
                        if (count($candidates) > 100) {
                            $truncated = true;
                            break 3;
                        }
                    }
                }
            }
        }

        usort($candidates, static fn (array $a, array $b): int => [$a['starts_at'], $a['instructor_id'], $a['vehicle_id'], $a['location_id']] <=> [$b['starts_at'], $b['instructor_id'], $b['vehicle_id'], $b['location_id']]);

        return [
            'timezone' => $timezone,
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'duration_minutes' => $duration,
            'candidates' => array_slice($candidates, 0, 100),
            'blocked_windows' => array_slice($blockedWindows, 0, 100),
            'blocked_truncated' => $blockedTruncated,
            'truncated' => $truncated,
            'limit' => 100,
            'read_only' => true,
        ];
    }

    /** @return list<string> */
    private function conflictReasons(string $organizationId, string $instructorId, ?string $vehicleId, ?string $locationId, ?string $studentId, string $from, string $to): array
    {
        $claims = DB::table('calendar_resource_claims')
            ->where('organization_id', $organizationId)->where('starts_at', '<', $to)->where('ends_at', '>', $from)
            ->where(function ($query) use ($instructorId, $vehicleId, $locationId, $studentId): void {
                $query->where('instructor_id', $instructorId);
                if ($vehicleId !== null) {
                    $query->orWhere('vehicle_id', $vehicleId);
                }
                if ($locationId !== null) {
                    $query->orWhere('location_id', $locationId);
                }
                if ($studentId !== null) {
                    $query->orWhere('student_id', $studentId);
                }
            })->get(['instructor_id', 'vehicle_id', 'location_id', 'student_id']);
        $reasons = [];
        foreach ($claims as $claim) {
            if ((string) $claim->instructor_id === $instructorId) {
                $reasons[] = 'instructor_busy';
            }
            if ($vehicleId !== null && (string) $claim->vehicle_id === $vehicleId) {
                $reasons[] = 'vehicle_busy';
            }
            if ($locationId !== null && (string) $claim->location_id === $locationId) {
                $reasons[] = 'location_busy';
            }
            if ($studentId !== null && (string) $claim->student_id === $studentId) {
                $reasons[] = 'student_busy';
            }
        }

        return array_values(array_unique($reasons));
    }
}
