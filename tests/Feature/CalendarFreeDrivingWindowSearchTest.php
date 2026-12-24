<?php

namespace Tests\Feature;

use App\Modules\CalendarTraining\CalendarDrivingLessonService;
use App\Modules\ResourcesCore\LocationService;
use App\Modules\ResourcesCore\StaffService;
use App\Modules\ResourcesCore\VehicleService;
use App\Modules\StudentsCourses\CourseEnrollmentService;
use App\Modules\StudentsCourses\StudentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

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

        DB::table('availability_slots')->insert([
            'id' => (string) Str::uuid7(),
            'organization_id' => $fixture['actor']['organization_id'],
            'instructor_id' => $fixture['instructor']['id'],
            'vehicle_id' => null,
            'location_id' => null,
            'starts_at' => '2026-09-11T09:00:00+00:00',
            'ends_at' => '2026-09-11T10:00:00+00:00',
            'status' => 'available',
            'booked_student_id' => null,
            'booked_at' => null,
            'training_session_id' => null,
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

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
            ->assertJsonCount(1, 'blocked_windows')
            ->assertJsonPath('blocked_windows.0.reasons.0', 'instructor_busy')
            ->assertJsonPath('candidates.0.starts_at', '2026-09-11T09:00:00+00:00')
            ->assertJsonPath('candidates.0.ends_at', '2026-09-11T10:00:00+00:00')
            ->assertJsonPath('candidates.0.kind', 'suggested_free_window')
            ->assertJsonPath('candidates.0.published_window', true);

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

    public function test_search_uses_half_open_claim_boundaries_and_returns_adjacent_windows(): void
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
            'starts_at' => '2026-09-11T09:00:00+02:00',
            'ends_at' => '2026-09-11T10:00:00+02:00',
            'instructor_id' => $fixture['instructor']['id'],
        ], (string) Str::uuid7());

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->getJson('/api/v1/calendar/free-driving-windows?from=2026-09-11&to=2026-09-11&duration_minutes=60&instructor_id='.$fixture['instructor']['id']);

        $response->assertOk()->assertJsonCount(2, 'candidates')
            ->assertJsonPath('candidates.0.starts_at', '2026-09-11T08:00:00+00:00')
            ->assertJsonPath('candidates.0.ends_at', '2026-09-11T09:00:00+00:00')
            ->assertJsonPath('candidates.1.starts_at', '2026-09-11T09:00:00+00:00')
            ->assertJsonPath('candidates.1.ends_at', '2026-09-11T10:00:00+00:00');
    }

    public function test_search_suggestions_are_read_only_and_create_rechecks_a_claim_inserted_after_search(): void
    {
        $fixture = $this->fixture();
        $preferences = json_decode((string) DB::table('organization_settings')
            ->where('organization_id', $fixture['actor']['organization_id'])->value('preferences'), true);
        $preferences['instructor_weekly_templates'][$fixture['instructor']['id']] = [
            ['day' => 5, 'start' => '10:00', 'end' => '12:00'],
        ];
        DB::table('organization_settings')->where('organization_id', $fixture['actor']['organization_id'])
            ->update(['preferences' => json_encode($preferences, JSON_THROW_ON_ERROR)]);

        $sessionCount = DB::table('training_sessions')->count();
        $claimCount = DB::table('calendar_resource_claims')->count();
        $search = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->getJson('/api/v1/calendar/free-driving-windows?from=2026-09-11&to=2026-09-11&duration_minutes=60&instructor_id='.$fixture['instructor']['id']);
        $search->assertOk()->assertJsonCount(2, 'candidates');
        $this->assertSame($sessionCount, DB::table('training_sessions')->count());
        $this->assertSame($claimCount, DB::table('calendar_resource_claims')->count());

        $candidate = $search->json('candidates.0');
        $payload = [
            'course_enrollment_id' => $fixture['course']['id'],
            'starts_at' => $candidate['starts_at'],
            'ends_at' => $candidate['ends_at'],
            'instructor_id' => $fixture['instructor']['id'],
        ];
        $created = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->postJson('/api/v1/calendar/driving-lessons', $payload, ['Idempotency-Key' => (string) Str::uuid7()]);
        $created->assertCreated();

        $staleWrite = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->postJson('/api/v1/calendar/driving-lessons', $payload, ['Idempotency-Key' => (string) Str::uuid7()]);
        $staleWrite->assertStatus(409);

        $after = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->getJson('/api/v1/calendar/free-driving-windows?from=2026-09-11&to=2026-09-11&duration_minutes=60&instructor_id='.$fixture['instructor']['id']);
        $after->assertOk()->assertJsonCount(1, 'candidates');
    }

    public function test_search_caps_results_and_returns_them_in_stable_start_order(): void
    {
        $fixture = $this->fixture();
        $preferences = json_decode((string) DB::table('organization_settings')
            ->where('organization_id', $fixture['actor']['organization_id'])->value('preferences'), true);
        $preferences['instructor_weekly_templates'][$fixture['instructor']['id']] = [];
        for ($day = 1; $day <= 7; $day++) {
            $preferences['instructor_weekly_templates'][$fixture['instructor']['id']][] = [
                'day' => $day,
                'start' => '08:00',
                'end' => '10:00',
            ];
        }
        DB::table('organization_settings')->where('organization_id', $fixture['actor']['organization_id'])
            ->update(['preferences' => json_encode($preferences, JSON_THROW_ON_ERROR)]);

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->getJson('/api/v1/calendar/free-driving-windows?from=2026-09-01&to=2026-11-29&duration_minutes=30&instructor_id='.$fixture['instructor']['id']);

        $response->assertOk()->assertJsonPath('limit', 100)
            ->assertJsonPath('truncated', true)
            ->assertJsonCount(100, 'candidates');
        $starts = array_column($response->json('candidates'), 'starts_at');
        $sorted = $starts;
        sort($sorted);
        $this->assertSame($sorted, $starts);
    }

    public function test_search_skips_nonexistent_and_repeated_local_minutes_in_los_angeles(): void
    {
        $fixture = $this->fixture();
        DB::table('organizations')->where('id', $fixture['actor']['organization_id'])
            ->update(['timezone' => 'America/Los_Angeles']);
        $preferences = json_decode((string) DB::table('organization_settings')
            ->where('organization_id', $fixture['actor']['organization_id'])->value('preferences'), true);
        $preferences['instructor_weekly_templates'][$fixture['instructor']['id']] = [
            ['day' => 7, 'start' => '01:00', 'end' => '04:00'],
        ];
        DB::table('organization_settings')->where('organization_id', $fixture['actor']['organization_id'])
            ->update(['preferences' => json_encode($preferences, JSON_THROW_ON_ERROR)]);

        $spring = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->getJson('/api/v1/calendar/free-driving-windows?from=2026-03-08&to=2026-03-08&duration_minutes=60&instructor_id='.$fixture['instructor']['id']);
        $spring->assertOk()->assertJsonPath('timezone', 'America/Los_Angeles')
            ->assertJsonCount(1, 'candidates')
            ->assertJsonPath('candidates.0.starts_at', '2026-03-08T10:00:00+00:00')
            ->assertJsonPath('candidates.0.ends_at', '2026-03-08T11:00:00+00:00');

        $fall = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->getJson('/api/v1/calendar/free-driving-windows?from=2026-11-01&to=2026-11-01&duration_minutes=60&instructor_id='.$fixture['instructor']['id']);
        $fall->assertOk()->assertJsonPath('timezone', 'America/Los_Angeles')
            // The ambiguous 01:00 wall-clock start is rejected. The following
            // unique 02:00 and 03:00 windows remain distinct UTC intervals.
            ->assertJsonCount(2, 'candidates')
            ->assertJsonPath('candidates.0.starts_at', '2026-11-01T10:00:00+00:00')
            ->assertJsonPath('candidates.0.ends_at', '2026-11-01T11:00:00+00:00')
            ->assertJsonPath('candidates.1.starts_at', '2026-11-01T11:00:00+00:00')
            ->assertJsonPath('candidates.1.ends_at', '2026-11-01T12:00:00+00:00');
        $fallStarts = array_column($fall->json('candidates'), 'starts_at');
        $this->assertSame(
            ['2026-11-01T10:00:00+00:00', '2026-11-01T11:00:00+00:00'],
            $fallStarts,
            'Each unique local start must map to one distinct UTC instant, with no duplicate result.'
        );
    }

    public function test_search_enforces_assigned_student_scope_and_hides_unassigned_student_candidates(): void
    {
        $fixture = $this->fixture();
        $secondInstructor = app(StaffService::class)->create($fixture['actor']['session_id'], [
            'email' => 'free-window-second.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
            'first_name' => 'Ewa',
            'last_name' => 'Instruktorka',
            'staff_type_codes' => ['Instructor'],
            'category_ids' => [],
            'location_ids' => [],
        ], (string) Str::uuid7());
        $secondStudent = app(StudentService::class)->create($fixture['actor']['session_id'], [
            'first_name' => 'Piotr', 'last_name' => 'Nowak', 'pesel' => '02070803635', 'no_pesel' => false,
        ], (string) Str::uuid7());
        app(CourseEnrollmentService::class)->create($fixture['actor']['session_id'], $secondStudent['id'], [
            'training_type' => 'basic',
            'driving_category_code' => 'B',
            'pkk_number' => 'FREE-WINDOW-'.str_replace('-', '', (string) Str::uuid7()),
            'started_at' => '2026-09-11T08:00:00+02:00',
            'declared_theory_minutes' => 0,
            'declared_practical_minutes' => 0,
            'recognized_external_theory_minutes' => 0,
            'recognized_external_practical_minutes' => 0,
            'lead_instructor_id' => $secondInstructor['id'],
            'location_id' => null,
        ], (string) Str::uuid7());

        $preferences = json_decode((string) DB::table('organization_settings')
            ->where('organization_id', $fixture['actor']['organization_id'])->value('preferences'), true);
        foreach ([$fixture['instructor']['id'], $secondInstructor['id']] as $instructorId) {
            $preferences['instructor_weekly_templates'][$instructorId] = [
                ['day' => 5, 'start' => '10:00', 'end' => '11:00'],
            ];
        }
        DB::table('organization_settings')->where('organization_id', $fixture['actor']['organization_id'])
            ->update(['preferences' => json_encode($preferences, JSON_THROW_ON_ERROR)]);

        app(StaffService::class)->createPanelAccount(
            $fixture['actor']['session_id'],
            $fixture['instructor']['id'],
            (string) Str::uuid7(),
        );
        $link = DB::table('staff_membership_links')
            ->where('organization_id', $fixture['actor']['organization_id'])
            ->where('staff_profile_id', $fixture['instructor']['id'])
            ->whereNull('unlinked_at')
            ->firstOrFail();
        DB::table('organization_memberships')->where('id', $link->organization_membership_id)
            ->update(['status' => 'active']);
        FoundationSchema::grant((string) $link->organization_membership_id, 'calendar.view', ['assigned_students']);
        $sessionId = $this->sessionForMembership((string) $link->organization_membership_id);

        $assigned = $this->withSession(['auth_session_id' => $sessionId])
            ->getJson('/api/v1/calendar/free-driving-windows?from=2026-09-11&to=2026-09-11&duration_minutes=60&student_id='.$fixture['student']['id']);
        $assigned->assertOk()->assertJsonCount(1, 'candidates')
            ->assertJsonPath('candidates.0.instructor_id', $fixture['instructor']['id']);

        $unassigned = $this->withSession(['auth_session_id' => $sessionId])
            ->getJson('/api/v1/calendar/free-driving-windows?from=2026-09-11&to=2026-09-11&duration_minutes=60&student_id='.$secondStudent['id']);
        $unassigned->assertNotFound();

        $broad = $this->withSession(['auth_session_id' => $sessionId])
            ->getJson('/api/v1/calendar/free-driving-windows?from=2026-09-11&to=2026-09-11&duration_minutes=60');
        $broad->assertOk()->assertJsonCount(1, 'candidates')
            ->assertJsonPath('candidates.0.instructor_id', $fixture['instructor']['id']);
    }

    public function test_search_enforces_assigned_location_scope_for_location_and_instructor_filters(): void
    {
        $fixture = $this->fixture();
        $locationType = (string) DB::table('location_types')->where('active', true)->value('code');
        $assignedLocation = app(LocationService::class)->create(
            $fixture['actor']['session_id'],
            [
                'type_code' => $locationType,
                'name' => 'Przypisana lokalizacja',
                'street_and_number' => '1 Testowa',
                'postal_code' => '00-001',
                'city_reference' => 'Warszawa',
            ],
            (string) Str::uuid7(),
        );
        $unassignedLocation = app(LocationService::class)->create(
            $fixture['actor']['session_id'],
            [
                'type_code' => $locationType,
                'name' => 'Nieprzypisana lokalizacja',
                'street_and_number' => '2 Testowa',
                'postal_code' => '00-002',
                'city_reference' => 'Warszawa',
            ],
            (string) Str::uuid7(),
        );
        DB::table('staff_location_assignments')->insert([
            'organization_id' => $fixture['actor']['organization_id'],
            'staff_profile_id' => $fixture['instructor']['id'],
            'location_id' => $assignedLocation['id'],
        ]);
        $preferences = json_decode((string) DB::table('organization_settings')
            ->where('organization_id', $fixture['actor']['organization_id'])->value('preferences'), true);
        $preferences['instructor_weekly_templates'][$fixture['instructor']['id']] = [
            ['day' => 5, 'start' => '10:00', 'end' => '11:00'],
        ];
        DB::table('organization_settings')->where('organization_id', $fixture['actor']['organization_id'])
            ->update(['preferences' => json_encode($preferences, JSON_THROW_ON_ERROR)]);

        app(StaffService::class)->createPanelAccount(
            $fixture['actor']['session_id'],
            $fixture['instructor']['id'],
            (string) Str::uuid7(),
        );
        $link = DB::table('staff_membership_links')
            ->where('organization_id', $fixture['actor']['organization_id'])
            ->where('staff_profile_id', $fixture['instructor']['id'])
            ->whereNull('unlinked_at')
            ->firstOrFail();
        DB::table('organization_memberships')->where('id', $link->organization_membership_id)
            ->update(['status' => 'active']);
        FoundationSchema::grant((string) $link->organization_membership_id, 'calendar.view', ['assigned_locations']);
        $sessionId = $this->sessionForMembership((string) $link->organization_membership_id);

        $assigned = $this->withSession(['auth_session_id' => $sessionId])
            ->getJson('/api/v1/calendar/free-driving-windows?from=2026-09-11&to=2026-09-11&duration_minutes=60&location_id='.$assignedLocation['id']);
        $assigned->assertOk()->assertJsonCount(1, 'candidates')
            ->assertJsonPath('candidates.0.instructor_id', $fixture['instructor']['id'])
            ->assertJsonPath('candidates.0.location_id', $assignedLocation['id']);

        $unassigned = $this->withSession(['auth_session_id' => $sessionId])
            ->getJson('/api/v1/calendar/free-driving-windows?from=2026-09-11&to=2026-09-11&duration_minutes=60&location_id='.$unassignedLocation['id']);
        $unassigned->assertNotFound();
    }

    public function test_search_rejects_foreign_tenant_instructor_and_student_filters(): void
    {
        $fixture = $this->fixture();
        $foreign = FoundationSchema::actor();
        FoundationSchema::grant($foreign['membership_id'], 'students.create', ['organization']);
        $foreignInstructor = app(StaffService::class)->create($foreign['session_id'], [
            'email' => 'foreign-free-window.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
            'first_name' => 'Obcy',
            'last_name' => 'Instruktor',
            'staff_type_codes' => ['Instructor'],
            'category_ids' => [],
            'location_ids' => [],
        ], (string) Str::uuid7());
        $foreignStudent = app(StudentService::class)->create($foreign['session_id'], [
            'first_name' => 'Obcy', 'last_name' => 'Kursant', 'pesel' => '03070803625', 'no_pesel' => false,
        ], (string) Str::uuid7());

        $foreignInstructorResponse = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->getJson('/api/v1/calendar/free-driving-windows?from=2026-09-11&to=2026-09-11&duration_minutes=60&instructor_id='.$foreignInstructor['id']);
        $foreignInstructorResponse->assertNotFound();

        $foreignStudentResponse = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->getJson('/api/v1/calendar/free-driving-windows?from=2026-09-11&to=2026-09-11&duration_minutes=60&student_id='.$foreignStudent['id']);
        $foreignStudentResponse->assertNotFound();
    }

    private function sessionForMembership(string $membershipId): string
    {
        $sessionId = (string) Str::uuid7();
        $membership = DB::table('organization_memberships')->where('id', $membershipId)->firstOrFail();
        DB::table('auth_sessions')->insert([
            'id' => $sessionId,
            'user_id' => $membership->user_id,
            'organization_membership_id' => $membershipId,
            'token_or_framework_session_hash' => hash('sha256', $sessionId),
            'created_at' => now(),
        ]);

        return $sessionId;
    }

    public function test_search_excludes_vehicle_location_and_student_claims_for_selected_filters(): void
    {
        $fixture = $this->fixture();
        $preferences = json_decode((string) DB::table('organization_settings')
            ->where('organization_id', $fixture['actor']['organization_id'])->value('preferences'), true);
        $preferences['instructor_weekly_templates'][$fixture['instructor']['id']] = [
            ['day' => 5, 'start' => '10:00', 'end' => '12:00'],
        ];
        DB::table('organization_settings')->where('organization_id', $fixture['actor']['organization_id'])
            ->update(['preferences' => json_encode($preferences, JSON_THROW_ON_ERROR)]);

        $otherInstructor = app(StaffService::class)->create($fixture['actor']['session_id'], [
            'email' => 'free-window-other.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
            'first_name' => 'Adam',
            'last_name' => 'Drugi',
            'staff_type_codes' => ['Instructor'],
            'category_ids' => [],
            'location_ids' => [],
        ], (string) Str::uuid7());
        $vehicle = app(VehicleService::class)->create($fixture['actor']['session_id'], [
            'registration_number' => 'KR'.substr(str_replace('-', '', (string) Str::uuid7()), 0, 6),
            'make' => 'Toyota',
            'model' => 'Yaris',
            'category_ids' => [],
            'location_ids' => [],
        ], (string) Str::uuid7());
        $location = app(LocationService::class)->create($fixture['actor']['session_id'], [
            'type_code' => 'branch',
            'name' => 'Filia wolnych okien',
            'street_and_number' => 'Testowa 2',
            'postal_code' => '00-002',
            'city_reference' => 'Warszawa',
        ], (string) Str::uuid7());

        app(CalendarDrivingLessonService::class)->create($fixture['actor']['session_id'], [
            'course_enrollment_id' => $fixture['course']['id'],
            'starts_at' => '2026-09-11T10:00:00+02:00',
            'ends_at' => '2026-09-11T11:00:00+02:00',
            'instructor_id' => $otherInstructor['id'],
            'vehicle_id' => $vehicle['id'],
            'location_id' => $location['id'],
        ], (string) Str::uuid7());

        foreach ([
            'vehicle_id' => $vehicle['id'],
            'location_id' => $location['id'],
            'student_id' => $fixture['student']['id'],
        ] as $filter => $value) {
            $query = http_build_query([
                'from' => '2026-09-11',
                'to' => '2026-09-11',
                'duration_minutes' => 60,
                'instructor_id' => $fixture['instructor']['id'],
                $filter => $value,
            ]);
            $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
                ->getJson('/api/v1/calendar/free-driving-windows?'.$query);

            $response->assertOk()->assertJsonCount(1, 'candidates')
                ->assertJsonPath('candidates.0.starts_at', '2026-09-11T09:00:00+00:00')
                ->assertJsonPath('candidates.0.ends_at', '2026-09-11T10:00:00+00:00');
        }
    }

    public function test_search_excludes_instructor_absence_without_creating_schedule_state(): void
    {
        $fixture = $this->fixture();
        $preferences = json_decode((string) DB::table('organization_settings')
            ->where('organization_id', $fixture['actor']['organization_id'])->value('preferences'), true);
        $preferences['instructor_weekly_templates'][$fixture['instructor']['id']] = [
            ['day' => 5, 'start' => '10:00', 'end' => '12:00'],
        ];
        $preferences['instructor_absences'][$fixture['instructor']['id']] = [[
            'starts_at' => '2026-09-11T08:00:00+00:00',
            'ends_at' => '2026-09-11T09:00:00+00:00',
        ]];
        DB::table('organization_settings')->where('organization_id', $fixture['actor']['organization_id'])
            ->update(['preferences' => json_encode($preferences, JSON_THROW_ON_ERROR)]);

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->getJson('/api/v1/calendar/free-driving-windows?from=2026-09-11&to=2026-09-11&duration_minutes=60&instructor_id='.$fixture['instructor']['id']);

        $response->assertOk()->assertJsonCount(1, 'candidates')
            ->assertJsonPath('candidates.0.starts_at', '2026-09-11T09:00:00+00:00')
            ->assertJsonPath('candidates.0.ends_at', '2026-09-11T10:00:00+00:00');
        $this->assertSame(0, DB::table('training_sessions')->count());
        $this->assertSame(0, DB::table('calendar_resource_claims')->count());
    }

    public function test_search_hides_foreign_tenant_instructors_and_limits_own_scope_to_linked_instructor(): void
    {
        $fixture = $this->fixture();
        $foreign = $this->fixture();
        $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->getJson('/api/v1/calendar/free-driving-windows?from=2026-09-11&to=2026-09-11&duration_minutes=60&instructor_id='.$foreign['instructor']['id'])
            ->assertNotFound();

        $preferences = json_decode((string) DB::table('organization_settings')
            ->where('organization_id', $fixture['actor']['organization_id'])->value('preferences'), true);
        $preferences['instructor_weekly_templates'][$fixture['instructor']['id']] = [
            ['day' => 5, 'start' => '10:00', 'end' => '11:00'],
        ];
        $preferences['instructor_weekly_templates'][$foreign['instructor']['id']] = [
            ['day' => 5, 'start' => '10:00', 'end' => '11:00'],
        ];
        DB::table('organization_settings')->where('organization_id', $fixture['actor']['organization_id'])
            ->update(['preferences' => json_encode($preferences, JSON_THROW_ON_ERROR)]);

        app(StaffService::class)->createPanelAccount($fixture['actor']['session_id'], $fixture['instructor']['id'], (string) Str::uuid7());
        $link = DB::table('staff_membership_links')->where('staff_profile_id', $fixture['instructor']['id'])->whereNull('unlinked_at')->firstOrFail();
        $membershipId = (string) $link->organization_membership_id;
        DB::table('organization_memberships')->where('id', $membershipId)->update(['status' => 'active']);
        FoundationSchema::grant($membershipId, 'calendar.view', ['own']);
        $readSession = (string) Str::uuid7();
        DB::table('auth_sessions')->insert([
            'id' => $readSession,
            'user_id' => DB::table('organization_memberships')->where('id', $membershipId)->value('user_id'),
            'organization_membership_id' => $membershipId,
            'token_or_framework_session_hash' => hash('sha256', $readSession),
            'created_at' => now(),
        ]);

        $own = $this->withSession(['auth_session_id' => $readSession])
            ->getJson('/api/v1/calendar/free-driving-windows?from=2026-09-11&to=2026-09-11&duration_minutes=60&instructor_id='.$fixture['instructor']['id']);
        $own->assertOk()->assertJsonCount(1, 'candidates')
            ->assertJsonPath('candidates.0.instructor_id', $fixture['instructor']['id']);

        $this->withSession(['auth_session_id' => $readSession])
            ->getJson('/api/v1/calendar/free-driving-windows?from=2026-09-11&to=2026-09-11&duration_minutes=60&instructor_id='.$foreign['instructor']['id'])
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
