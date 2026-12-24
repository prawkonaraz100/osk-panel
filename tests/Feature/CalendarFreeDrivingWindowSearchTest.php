<?php

namespace Tests\\Feature;

use App\\Modules\\CalendarTraining\\CalendarDrivingLessonService;
use App\\Modules\\ResourcesCore\\StaffService;
use App\\Modules\\StudentsCourses\\CourseEnrollmentService;
use App\\Modules\\StudentsCourses\\StudentService;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Str;
use Tests\\Support\\FoundationSchema;
use Tests\\TestCase;

final class CalendarFreeDrivingWindowSearchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FoundationSchema::reset();
    }

    public function test_search_projects_template_windows_and_excludes_claims_without_writing_schedule_state(): void
    {
        $fixture = $this->fixture();
        $preferences = json_decode((string) DB::table('organization_settings')
            ->where('organization_id', $fixture['actor']['organization_id'])->value('preferences'), true);
        $preferences['instructor_weekly_templates'][$fixture['instructor']['id']] = [
            ['day' => 5, 'start' => '10:00', 'end' => '12:00'],
        ];
        DB::table('organization_settings')->where('organization_id', $fixture['actor']['organization_id'])
            ->update(['preferences' => json_encode($preferences, JSON_THROW_ON_ERROR)]);

        app(CalendarDrivingLessonService::class)->create($fixture['actor']['session_id'], [
            'course_enrollment_id' => $fixture['course']['id'],
            'starts_at' => '2026-09-11T10:00:00+02:00',
            'ends_at' => '2026-09-11T11:00:00+02:00',
            'instructor_id' => $fixture['instructor']['id'],
        ], (string) Str::uuid7());

        $beforeSessions = DB::table('training_sessions')->count();
        $beforeClaims = DB::table('calendar_resource_claims')->count();
        $beforeSlots = DB::table('availability_slots')->count();

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->getJson('/api/v1/calendar/free-driving-windows?from=2026-09-11&to=2026-09-11&duration_minutes=60&instructor_id='.$fixture['instructor']['id']);

        $response->assertOk()
            ->assertJsonPath('read_only', true)
            ->assertJsonPath('timezone', 'Europe/Warsaw')
            ->assertJsonPath('truncated', false)
            ->assertJsonCount(1, 'candidates')
            ->assertJsonPath('candidates.0.starts_at', '2026-09-11T09:00:00+00:00')
            ->assertJsonPath('candidates.0.ends_at', '2026-09-11T10:00:00+00:00')
            ->assertJsonPath('candidates.0.kind', 'suggested_free_window');

        $this->assertSame($beforeSessions, DB::table('training_sessions')->count());
        $this->assertSame($beforeClaims, DB::table('calendar_resource_claims')->count());
        $this->assertSame($beforeSlots, DB::table('availability_slots')->count());
    }

    public function test_search_fails_closed_for_ambiguous_dst_wall_clock_and_keeps_unique_window(): void
    {
        $fixture = $this->fixture();
        $preferences = json_decode((string) DB::table('organization_settings')
            ->where('organization_id', $fixture['actor']['organization_id'])->value('preferences'), true);
        $preferences['instructor_weekly_templates'][$fixture['instructor']['id']] = [
            ['day' => 7, 'start' => '02:00', 'end' => '04:00'],
        ];
        DB::table('organization_settings')->where('organization_id', $fixture['actor']['organization_id'])
            ->update(['preferences' => json_encode($preferences, JSON_THROW_ON_ERROR)]);

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->getJson('/api/v1/calendar/free-driving-windows?from=2026-10-25&to=2026-10-25&duration_minutes=60&instructor_id='.$fixture['instructor']['id']);

        $response->assertOk()->assertJsonCount(1, 'candidates')
            ->assertJsonPath('candidates.0.starts_at', '2026-10-25T02:00:00+00:00')
            ->assertJsonPath('candidates.0.ends_at', '2026-10-25T03:00:00+00:00');
    }

    public function test_search_rejects_ranges_over_ninety_days_and_unsupported_durations(): void
    {
        $fixture = $this->fixture();
        $base = '/api/v1/calendar/free-driving-windows?from=2026-09-01&to=2026-09-01&duration_minutes=60';
        $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->getJson(str_replace('to=2026-09-01', 'to=2026-11-30', $base))
            ->assertStatus(422);
        $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->getJson(str_replace('duration_minutes=60', 'duration_minutes=75', $base))
            ->assertStatus(422);
        $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->getJson('/api/v1/calendar/free-driving-windows?from=2026-09-01&to=2026-09-01&duration_minutes=60&instructor_id='.(string) Str::uuid7())
            ->assertNotFound();
    }

    private function fixture(): array
    {
        $actor = FoundationSchema::actor();
        DB::table('organizations')->where('id', $actor['organization_id'])->update(['timezone' => 'Europe/Warsaw']);
        foreach ([
            'calendar.view', 'calendar.manage.organization',
            'students.view', 'students.create', 'courses.view', 'courses.create',
            'training_sessions.view', 'training_sessions.create', 'training_sessions.edit', 'training_sessions.cancel',
        ] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $instructor = app(StaffService::class)->create($actor['session_id'], [
            'email' => 'free-window.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
            'first_name' => 'Jan',
            'last_name' => 'Instruktor',
            'staff_type_codes' => ['Instructor'],
            'category_ids' => [],
            'location_ids' => [],
        ], (string) Str::uuid7());
        $student = app(StudentService::class)->create($actor['session_id'], [
            'first_name' => 'Anna', 'last_name' => 'Nowak', 'pesel' => '02070803628', 'no_pesel' => false,
        ], (string) Str::uuid7());
        $course = app(CourseEnrollmentService::class)->create($actor['session_id'], $student['id'], [
            'training_type' => 'basic',
            'driving_category_code' => 'B',
            'pkk_number' => 'FREE-WINDOW-'.str_replace('-', '', (string) Str::uuid7()),
            'started_at' => '2026-09-11T08:00:00+02:00',
            'declared_theory_minutes' => 0,
            'declared_practical_minutes' => 0,
            'recognized_external_theory_minutes' => 0,
            'recognized_external_practical_minutes' => 0,
            'lead_instructor_id' => $instructor['id'],
            'location_id' => null,
        ], (string) Str::uuid7());

        return compact('actor', 'instructor', 'student', 'course');
    }
}
