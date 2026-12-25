<?php

namespace Tests\Feature;

use App\Modules\CalendarTraining\CalendarDrivingLessonService;
use App\Modules\ResourcesCore\StaffService;
use App\Modules\StudentsCourses\CourseEnrollmentService;
use App\Modules\StudentsCourses\StudentService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class CalendarRecurringDrivingLessonCoreTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FoundationSchema::reset();
    }

    public function test_series_creates_all_practical_lessons_on_the_same_warsaw_weekday_and_time(): void
    {
        $fixture = $this->fixture();
        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/series', $this->payload($fixture, 3));

        $response->assertCreated()->assertJsonCount(3, 'created')->assertJsonPath('weeks', 3);
        $lessons = $response->json('created');
        $this->assertCount(3, $lessons);
        $this->assertSame(
            ['2026-09-11T08:00:00+00:00', '2026-09-18T08:00:00+00:00', '2026-09-25T08:00:00+00:00'],
            array_map(static fn (array $lesson): string => CarbonImmutable::parse($lesson['starts_at'])->utc()->toIso8601String(), $lessons),
        );
        $this->assertSame(3, DB::table('training_sessions')->where('session_type', 'practical')->count());
        $this->assertSame(6, DB::table('calendar_resource_claims')->count());

        $calendar = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->getJson('/api/v1/calendar/events?event_type[]=driving_lesson');
        $calendar->assertOk()->assertJsonCount(3);
    }

    public function test_series_preserves_the_active_organizations_local_weekday_and_clock(): void
    {
        $fixture = $this->fixture();
        DB::table('organizations')->where('id', $fixture['actor']['organization_id'])->update([
            'timezone' => 'America/Los_Angeles',
        ]);
        $payload = $this->payload($fixture, 2);
        $payload['starts_at'] = '2026-09-11T10:00:00-07:00';
        $payload['ends_at'] = '2026-09-11T11:00:00-07:00';

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/series', $payload);

        $response->assertCreated()->assertJsonCount(2, 'created');
        $this->assertSame(
            ['10:00', '10:00'],
            array_map(
                static fn (array $lesson): string => CarbonImmutable::parse($lesson['starts_at'])->setTimezone('America/Los_Angeles')->format('H:i'),
                $response->json('created'),
            ),
        );
    }

    public function test_conflict_in_later_occurrence_rolls_back_the_entire_series(): void
    {
        $fixture = $this->fixture();
        app(CalendarDrivingLessonService::class)->create($fixture['actor']['session_id'], [
            'course_enrollment_id' => $fixture['course']['id'],
            'starts_at' => '2026-09-18T10:00:00+02:00',
            'ends_at' => '2026-09-18T11:00:00+02:00',
            'instructor_id' => $fixture['instructor']['id'],
        ], (string) Str::uuid7());

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/series', $this->payload($fixture, 3));

        $response->assertStatus(409);
        $this->assertSame(1, DB::table('training_sessions')->count());
        $this->assertSame(2, DB::table('calendar_resource_claims')->count());
    }

    public function test_series_request_is_idempotent_and_does_not_duplicate_lessons(): void
    {
        $fixture = $this->fixture();
        $key = (string) Str::uuid7();
        $first = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/calendar/driving-lessons/series', $this->payload($fixture, 2));
        $first->assertCreated()->assertJsonCount(2, 'created');

        $replay = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/calendar/driving-lessons/series', $this->payload($fixture, 2));
        $replay->assertCreated()->assertExactJson($first->json());
        $this->assertSame(2, DB::table('training_sessions')->count());
    }

    public function test_series_rejects_invalid_duration_week_count_and_dst_gap_without_partial_writes(): void
    {
        $fixture = $this->fixture();
        $session = $fixture['actor']['session_id'];
        $invalidCount = $this->withSession(['auth_session_id' => $session])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/series', $this->payload($fixture, 13));
        $invalidCount->assertUnprocessable();

        $dst = $this->payload($fixture, 2);
        $dst['starts_at'] = '2027-03-21T02:30:00+01:00';
        $dst['ends_at'] = '2027-03-21T03:30:00+01:00';
        $invalidDst = $this->withSession(['auth_session_id' => $session])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/series', $dst);
        $invalidDst->assertUnprocessable();

        $autumn = $this->payload($fixture, 2);
        $autumn['starts_at'] = '2026-10-18T02:30:00+02:00';
        $autumn['ends_at'] = '2026-10-18T03:30:00+02:00';
        $invalidAutumn = $this->withSession(['auth_session_id' => $session])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/series', $autumn);
        $invalidAutumn->assertUnprocessable();
        $this->assertSame(0, DB::table('training_sessions')->count());
        $this->assertSame(0, DB::table('calendar_resource_claims')->count());
    }

    public function test_series_creates_each_selected_weekday_from_the_first_date_across_the_requested_weeks(): void
    {
        $fixture = $this->fixture();
        $payload = $this->payload($fixture, 2);
        $payload['weekdays'] = [5, 1, 3];

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/series', $payload);

        $response->assertCreated()->assertJsonCount(4, 'created')->assertJsonPath('weeks', 2);
        $this->assertSame(
            ['2026-09-11', '2026-09-14', '2026-09-16', '2026-09-18'],
            array_map(
                static fn (array $lesson): string => CarbonImmutable::parse($lesson['starts_at'])->setTimezone('Europe/Warsaw')->toDateString(),
                $response->json('created'),
            ),
        );
        $this->assertSame(4, DB::table('training_sessions')->count());
        $this->assertSame(8, DB::table('calendar_resource_claims')->count());
    }

    public function test_series_rejects_empty_duplicate_or_nonmatching_weekdays_without_partial_writes(): void
    {
        $fixture = $this->fixture();
        foreach ([[], [5, 5], [1, 3]] as $weekdays) {
            $payload = $this->payload($fixture, 2);
            $payload['weekdays'] = $weekdays;
            $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
                ->withHeader('Idempotency-Key', (string) Str::uuid7())
                ->postJson('/api/v1/calendar/driving-lessons/series', $payload);
            $response->assertUnprocessable();
        }
        $this->assertSame(0, DB::table('training_sessions')->count());
        $this->assertSame(0, DB::table('calendar_resource_claims')->count());
    }

    public function test_series_requires_training_session_create_permission(): void
    {
        $fixture = $this->fixture();
        DB::table('membership_permission_scopes')
            ->where('membership_id', $fixture['actor']['membership_id'])
            ->where('permission_code', 'training_sessions.create')->delete();
        DB::table('membership_permissions')
            ->where('membership_id', $fixture['actor']['membership_id'])
            ->where('permission_code', 'training_sessions.create')->delete();

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/series', $this->payload($fixture, 2));

        $response->assertForbidden();
        $this->assertSame(0, DB::table('training_sessions')->count());
    }

    public function test_series_preserves_local_weekly_clock_across_non_warsaw_spring_and_fall_dst_transitions(): void
    {
        $fixture = $this->fixture();
        DB::table('organizations')->where('id', $fixture['actor']['organization_id'])->update([
            'timezone' => 'America/Los_Angeles',
        ]);

        foreach ([
            [
                'starts_at' => '2026-10-30T10:00',
                'ends_at' => '2026-10-30T11:00',
                'local_starts' => ['2026-10-30 10:00', '2026-11-06 10:00', '2026-11-13 10:00'],
                'utc_starts' => ['2026-10-30T17:00:00+00:00', '2026-11-06T18:00:00+00:00', '2026-11-13T18:00:00+00:00'],
            ],
            [
                'starts_at' => '2027-03-05T10:00',
                'ends_at' => '2027-03-05T11:00',
                'local_starts' => ['2027-03-05 10:00', '2027-03-12 10:00', '2027-03-19 10:00'],
                'utc_starts' => ['2027-03-05T18:00:00+00:00', '2027-03-12T18:00:00+00:00', '2027-03-19T17:00:00+00:00'],
            ],
        ] as $case) {
            $payload = $this->payload($fixture, 3);
            $payload['starts_at'] = $case['starts_at'];
            $payload['ends_at'] = $case['ends_at'];

            $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
                ->withHeader('Idempotency-Key', (string) Str::uuid7())
                ->postJson('/api/v1/calendar/driving-lessons/series', $payload);

            $response->assertCreated()->assertJsonCount(3, 'created');
            $created = $response->json('created');
            $this->assertSame(
                $case['utc_starts'],
                array_map(
                    static fn (array $lesson): string => CarbonImmutable::parse($lesson['starts_at'])->utc()->toIso8601String(),
                    $created,
                ),
            );
            $this->assertSame(
                $case['local_starts'],
                array_map(
                    static fn (array $lesson): string => CarbonImmutable::parse($lesson['starts_at'])
                        ->setTimezone('America/Los_Angeles')
                        ->format('Y-m-d H:i'),
                    $created,
                ),
            );
        }

        $this->assertSame(6, DB::table('training_sessions')->count());
        $this->assertSame(12, DB::table('calendar_resource_claims')->count());
    }

    /** @return array<string,mixed> */
    private function fixture(): array
    {
        $actor = FoundationSchema::actor();
        foreach ([
            'calendar.view', 'calendar.manage.organization',
            'students.view', 'students.create', 'courses.view', 'courses.create',
            'training_sessions.view', 'training_sessions.create', 'training_sessions.edit', 'training_sessions.cancel',
        ] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $instructor = app(StaffService::class)->create($actor['session_id'], [
            'email' => 'series.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
            'first_name' => 'Jan', 'last_name' => 'Instruktor',
            'staff_type_codes' => ['Instructor'], 'category_ids' => [], 'location_ids' => [],
        ], (string) Str::uuid7());
        $student = app(StudentService::class)->create($actor['session_id'], [
            'first_name' => 'Anna', 'last_name' => 'Nowak', 'pesel' => '02070803628', 'no_pesel' => false,
        ], (string) Str::uuid7());
        $course = app(CourseEnrollmentService::class)->create($actor['session_id'], $student['id'], [
            'training_type' => 'basic', 'driving_category_code' => 'B',
            'pkk_number' => 'PKK-'.str_replace('-', '', (string) Str::uuid7()),
            'started_at' => '2026-09-11T08:00:00+02:00',
            'declared_theory_minutes' => 0, 'declared_practical_minutes' => 0,
            'recognized_external_theory_minutes' => 0, 'recognized_external_practical_minutes' => 0,
            'lead_instructor_id' => $instructor['id'], 'location_id' => null,
        ], (string) Str::uuid7());

        return compact('actor', 'instructor', 'student', 'course');
    }

    /** @return array<string,mixed> */
    private function payload(array $fixture, int $weeks): array
    {
        return [
            'course_enrollment_id' => $fixture['course']['id'],
            'starts_at' => '2026-09-11T10:00:00+02:00',
            'ends_at' => '2026-09-11T11:00:00+02:00',
            'weeks' => $weeks,
            'instructor_id' => $fixture['instructor']['id'],
            'display_name' => 'Jazda cykliczna',
        ];
    }

    public function test_series_resolves_local_wall_time_in_non_warsaw_organization_timezone(): void
    {
        $fixture = $this->fixture();
        DB::table('organizations')->where('id', $fixture['actor']['organization_id'])->update(['timezone' => 'America/Los_Angeles']);
        $payload = $this->payload($fixture, 2);
        $payload['starts_at'] = '2026-09-11T10:00';
        $payload['ends_at'] = '2026-09-11T11:00';

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/series', $payload);
        $response->assertCreated()->assertJsonCount(2, 'created');
        $this->assertSame('2026-09-11T17:00:00+00:00', CarbonImmutable::parse($response->json('created.0.starts_at'))->utc()->toIso8601String());
        $this->assertSame('2026-09-18T17:00:00+00:00', CarbonImmutable::parse($response->json('created.1.starts_at'))->utc()->toIso8601String());
    }
}
