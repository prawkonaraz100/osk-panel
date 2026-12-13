<?php

namespace App\Modules\CalendarTraining;

use App\Modules\ResourcesCore\ResourceDomainException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Throwable;

final class DrivingScheduleProposalService
{
    public function __construct(
        private readonly TrainingSessionScopeAuthorizer $scope,
        private readonly TrainingSessionService $training,
        private readonly InstructorAbsenceService $absences,
    ) {
    }

    /**
     * @param array{course_enrollment_id:string,instructor_id:string,from:string,to:string,duration_minutes:int,step_minutes:int,vehicle_id?:?string,location_id?:?string} $input
     * @return array{proposal_token:string,candidates:list<array<string,mixed>>,available_count:int,conflict_count:int,expires_in_seconds:int}
     */
    public function preview(string $sessionId, array $input): array
    {
        $membership = $this->scope->requireCourseForCreate(
            $sessionId,
            'training_sessions.create',
            $input['course_enrollment_id'],
            $input['instructor_id'],
        );
        $organizationId = $membership['organization_id'];
        $course = $this->activeCourse($organizationId, $input['course_enrollment_id']);
        $this->assertResources(
            $organizationId,
            $input['instructor_id'],
            $input['vehicle_id'] ?? null,
            $input['location_id'] ?? null,
        );

        $zone = 'Europe/Warsaw';
        try {
            $from = CarbonImmutable::parse($input['from'], $zone)->startOfDay();
            $to = CarbonImmutable::parse($input['to'], $zone)->startOfDay();
        } catch (Throwable) {
            throw ResourceDomainException::rule('The proposal date range must contain valid local dates.');
        }
        $duration = $input['duration_minutes'];
        $step = $input['step_minutes'];
        if ($from > $to || $to > $from->addDays(13)
            || $duration < 30 || $duration > 180
            || $step < 15 || $step > 120 || $step % 15 !== 0) {
            throw ResourceDomainException::rule('Choose a range of up to 14 days, duration 30–180 minutes and a 15–120 minute step divisible by 15.');
        }

        $settings = DB::table('organization_settings')
            ->where('organization_id', $organizationId)
            ->value('preferences');
        $preferences = json_decode((string) ($settings ?? '{}'), true, 512, JSON_THROW_ON_ERROR);
        $intervals = $preferences['instructor_weekly_templates'][$input['instructor_id']] ?? [];
        if (is_array($intervals) === false || $intervals === []) {
            throw ResourceDomainException::rule('The instructor has no saved weekly availability template. Configure it before generating proposals.');
        }

        $candidates = [];
        for ($day = $from; $day <= $to; $day = $day->addDay()) {
            foreach ($intervals as $interval) {
                if (is_array($interval) === false || (int) ($interval['day'] ?? 0) !== $day->dayOfWeekIso) {
                    continue;
                }
                $startText = (string) ($interval['start'] ?? '');
                $endText = (string) ($interval['end'] ?? '');
                if (preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $startText) === 0
                    || preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $endText) === 0
                    || $startText >= $endText) {
                    throw ResourceDomainException::conflict('The instructor weekly template contains an invalid interval.');
                }

                $windowStart = CarbonImmutable::parse($day->toDateString().' '.$startText, $zone);
                $windowEnd = CarbonImmutable::parse($day->toDateString().' '.$endText, $zone);
                if ($windowStart->format('H:i') !== $startText || $windowEnd->format('H:i') !== $endText
                    || $this->isUniqueWarsawMinute($windowStart) === false || $this->isUniqueWarsawMinute($windowEnd) === false) {
                    continue;
                }

                for ($slot = $windowStart; $slot->addMinutes($duration) <= $windowEnd; $slot = $slot->addMinutes($step)) {
                    if ($this->isUniqueWarsawMinute($slot) === false || $this->isUniqueWarsawMinute($slot->addMinutes($duration)) === false) {
                        continue;
                    }
                    $startsAt = $slot->toIso8601String();
                    $endsAt = $slot->addMinutes($duration)->toIso8601String();
                    $conflicts = $this->conflicts(
                        $organizationId,
                        (string) $course->student_id,
                        $input['instructor_id'],
                        $input['vehicle_id'] ?? null,
                        $input['location_id'] ?? null,
                        $startsAt,
                        $endsAt,
                    );
                    $candidates[] = [
                        'id' => substr(hash('sha256', $startsAt.'|'.$endsAt), 0, 24),
                        'starts_at' => $startsAt,
                        'ends_at' => $endsAt,
                        'available' => $conflicts === [],
                        'conflicts' => $conflicts,
                    ];
                    if (count($candidates) > 60) {
                        throw ResourceDomainException::rule('A proposal preview may contain at most 60 candidate times. Narrow the date range or increase the step.');
                    }
                }
            }
        }

        if ($candidates === []) {
            throw ResourceDomainException::rule('No candidate times fit the instructor template and selected duration in this date range.');
        }

        $expiresAt = now()->addMinutes(20)->timestamp;
        $token = Crypt::encryptString(json_encode([
            'session_id' => $sessionId,
            'membership_id' => $membership['id'],
            'organization_id' => $organizationId,
            'course_enrollment_id' => $input['course_enrollment_id'],
            'student_id' => (string) $course->student_id,
            'instructor_id' => $input['instructor_id'],
            'vehicle_id' => $input['vehicle_id'] ?? null,
            'location_id' => $input['location_id'] ?? null,
            'duration_minutes' => $duration,
            'candidates' => array_map(
                static fn (array $candidate): array => [
                    'id' => $candidate['id'],
                    'starts_at' => $candidate['starts_at'],
                    'ends_at' => $candidate['ends_at'],
                    'available' => $candidate['available'],
                ],
                $candidates,
            ),
            'expires_at' => $expiresAt,
        ], JSON_THROW_ON_ERROR));

        return [
            'proposal_token' => $token,
            'candidates' => $candidates,
            'available_count' => count(array_filter($candidates, static fn (array $candidate): bool => $candidate['available'])),
            'conflict_count' => count(array_filter($candidates, static fn (array $candidate): bool => $candidate['available'] === false)),
            'expires_in_seconds' => 1200,
        ];
    }

    /**
     * @param list<string> $candidateIds
     * @return array{created:list<array<string,mixed>>,created_count:int}
     */
    public function accept(string $sessionId, string $token, array $candidateIds, string $requestId): array
    {
        try {
            $payload = json_decode(Crypt::decryptString($token), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw ResourceDomainException::rule('The proposal has expired or is invalid. Generate a fresh preview.');
        }
        $membership = $this->scope->membership($sessionId);
        if (is_array($payload) === false
            || ($payload['session_id'] ?? null) !== $sessionId
            || ($payload['membership_id'] ?? null) !== $membership['id']
            || ($payload['organization_id'] ?? null) !== $membership['organization_id']
            || is_int($payload['expires_at'] ?? null) === false
            || $payload['expires_at'] < now()->timestamp) {
            throw ResourceDomainException::conflict('The proposal is expired or belongs to a different authenticated organization session.');
        }
        if ($candidateIds === [] || count($candidateIds) > 12 || count(array_unique($candidateIds)) !== count($candidateIds)) {
            throw ResourceDomainException::rule('Select between 1 and 12 distinct proposal times.');
        }

        $candidateMap = [];
        foreach (($payload['candidates'] ?? []) as $candidate) {
            if (is_array($candidate) && ($candidate['available'] ?? false) === true) {
                $candidateMap[(string) $candidate['id']] = $candidate;
            }
        }
        $selected = [];
        foreach ($candidateIds as $candidateId) {
            if (isset($candidateMap[$candidateId]) === false) {
                throw ResourceDomainException::rule('Only conflict-free times from the generated preview may be accepted.');
            }
            $selected[] = $candidateMap[$candidateId];
        }
        usort($selected, static fn (array $a, array $b): int => strcmp($a['starts_at'], $b['starts_at']));
        for ($i = 1; $i < count($selected); $i += 1) {
            if ($selected[$i]['starts_at'] < $selected[$i - 1]['ends_at']) {
                throw ResourceDomainException::rule('Selected proposals overlap each other. Choose non-overlapping times.');
            }
        }

        $this->scope->requireCourseForCreate(
            $sessionId,
            'training_sessions.create',
            (string) $payload['course_enrollment_id'],
            (string) $payload['instructor_id'],
        );

        return DB::transaction(function () use ($sessionId, $payload, $selected, $requestId): array {
            DB::table('organizations')
                ->where('id', $payload['organization_id'])
                ->lockForUpdate()
                ->firstOrFail();
            $created = [];
            foreach ($selected as $candidate) {
                $created[] = $this->training->create($sessionId, (string) $payload['course_enrollment_id'], [
                    'session_type' => 'practical',
                    'starts_at' => (string) $candidate['starts_at'],
                    'ends_at' => (string) $candidate['ends_at'],
                    'instructor_id' => (string) $payload['instructor_id'],
                    'vehicle_id' => $payload['vehicle_id'] ?? null,
                    'location_id' => $payload['location_id'] ?? null,
                    'display_name' => 'Jazda z propozycji grafiku',
                ], $requestId);
            }

            return ['created' => $created, 'created_count' => count($created)];
        });
    }

    private function activeCourse(string $organizationId, string $courseId): \stdClass
    {
        $course = DB::table('course_enrollments')
            ->where('organization_id', $organizationId)
            ->where('id', $courseId)
            ->first();
        if ($course === null) {
            throw ResourceDomainException::notFound();
        }
        if ($course->completed_at !== null || $course->interrupted_at !== null || $course->cancelled_at !== null) {
            throw ResourceDomainException::conflict('Schedule proposals require an active CourseEnrollment.');
        }

        return $course;
    }

    private function assertResources(string $organizationId, string $instructorId, ?string $vehicleId, ?string $locationId): void
    {
        foreach ([
            [$instructorId, 'staff_profiles', 'Instructor'],
            [$vehicleId, 'vehicles', 'Vehicle'],
            [$locationId, 'locations', 'Location'],
        ] as [$id, $table, $label]) {
            if ($id === null) {
                continue;
            }
            if (DB::table($table)->where('organization_id', $organizationId)->where('id', $id)->whereNull('archived_at')->exists() === false) {
                throw ResourceDomainException::rule($label.' must be an active resource in the same organization.');
            }
        }
    }

    /**
     * @return list<array{resource:string,starts_at:string,ends_at:string}>
     */
    private function conflicts(
        string $organizationId,
        string $studentId,
        string $instructorId,
        ?string $vehicleId,
        ?string $locationId,
        string $startsAt,
        string $endsAt,
    ): array {
        $resources = [
            ['student', 'student_id', $studentId],
            ['instructor', 'instructor_id', $instructorId],
            ['vehicle', 'vehicle_id', $vehicleId],
            ['location', 'location_id', $locationId],
        ];
        $conflicts = [];
        foreach ($resources as [$kind, $column, $id]) {
            if ($id === null) {
                continue;
            }
            $rows = DB::table('calendar_resource_claims')
                ->where('organization_id', $organizationId)
                ->where($column, $id)
                ->where('starts_at', '<', $endsAt)
                ->where('ends_at', '>', $startsAt)
                ->orderBy('starts_at')
                ->limit(5)
                ->get(['starts_at', 'ends_at']);
            foreach ($rows as $row) {
                $conflicts[] = [
                    'resource' => $kind,
                    'starts_at' => (string) $row->starts_at,
                    'ends_at' => (string) $row->ends_at,
                ];
            }
        }
        $publishedSlots = DB::table('availability_slots')
            ->where('organization_id', $organizationId)
            ->where('status', 'available')
            ->whereNull('booked_student_id')
            ->whereNull('training_session_id')
            ->where('starts_at', '<', $endsAt)
            ->where('ends_at', '>', $startsAt)
            ->where(function ($query) use ($instructorId, $vehicleId, $locationId): void {
                $query->where('instructor_id', $instructorId);
                if ($vehicleId !== null) {
                    $query->orWhere('vehicle_id', $vehicleId);
                }
                if ($locationId !== null) {
                    $query->orWhere('location_id', $locationId);
                }
            })
            ->exists();
        if ($publishedSlots) {
            $conflicts[] = ['resource' => 'published_availability', 'starts_at' => $startsAt, 'ends_at' => $endsAt];
        }
        if ($this->absences->overlaps($organizationId, $instructorId, $startsAt, $endsAt)) {
            $conflicts[] = ['resource' => 'instructor_absence', 'starts_at' => $startsAt, 'ends_at' => $endsAt];
        }

        return $conflicts;
    }

    private function isUniqueWarsawMinute(CarbonImmutable $instant): bool
    {
        $zone = new \DateTimeZone('Europe/Warsaw');
        $local = $instant->format('Y-m-d H:i');
        $wallClock = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $local, new \DateTimeZone('UTC'));
        if ($wallClock === false) {
            return false;
        }
        $transitions = $zone->getTransitions($wallClock->getTimestamp() - 86400, $wallClock->getTimestamp() + 86400) ?: [];
        $offsets = array_unique(array_map(static fn (array $transition): int => (int) $transition['offset'], $transitions));
        $matches = 0;
        foreach ($offsets as $offset) {
            $candidate = (new \DateTimeImmutable('@'.($wallClock->getTimestamp() - $offset)))->setTimezone($zone);
            if ($candidate->format('Y-m-d H:i') === $local) {
                $matches += 1;
            }
        }

        return $matches === 1;
    }
}
