<?php

namespace Tests\Feature;

use App\Modules\CalendarTraining\CalendarDrivingLessonService;
use App\Modules\CalendarTraining\CalendarEventService;
use App\Modules\CalendarTraining\TrainingSessionService;
use App\Modules\ResourcesCore\LocationService;
use App\Modules\ResourcesCore\StaffService;
use App\Modules\ResourcesCore\VehicleService;
use App\Modules\StudentsCourses\CourseEnrollmentService;
use App\Modules\StudentsCourses\StudentService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class CalendarDrivingLessonCoreTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FoundationSchema::reset();
    }

    public function test_calendar_create_and_list_project_one_practical_training_session_without_calendar_event_copy(): void
    {
        $fixture = $this->fixture();
        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons', [
                'course_enrollment_id' => $fixture['course']['id'],
                'name' => 'Jazda miejska',
                'starts_at' => '2026-09-11T10:00:00+02:00',
                'ends_at' => '2026-09-11T11:00:00+02:00',
                'instructor_id' => $fixture['instructor']['id'],
                'custom_meeting_place' => 'Plac przy WORD',
            ]);

        $response->assertCreated()
            ->assertHeader('ETag', '"v1"')
            ->assertJsonPath('event_type', 'driving_lesson')
            ->assertJsonPath('source_kind', 'training_session')
            ->assertJsonPath('student_id', $fixture['student']['id'])
            ->assertJsonPath('name', 'Jazda miejska')
            ->assertJsonPath('custom_meeting_place', 'Plac przy WORD');

        $sessionId = (string) $response->json('source_id');
        $this->assertSame(0, DB::table('calendar_events')->count());
        $this->assertSame(1, DB::table('training_sessions')->where('id', $sessionId)->where('session_type', 'practical')->count());
        $this->assertSame(1, DB::table('training_session_calendar_details')->where('training_session_id', $sessionId)->count());

        $calendar = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->getJson('/api/v1/calendar/events?event_type[]=driving_lesson');
        $calendar->assertOk()->assertJsonCount(1);
        $this->assertSame($sessionId, $calendar->json('0.source_id'));

        $manualEndpoint = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->getJson("/api/v1/calendar/events/{$sessionId}");
        $manualEndpoint->assertNotFound();

        $sourceEndpoint = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->getJson("/api/v1/calendar/driving-lessons/{$sessionId}");
        $sourceEndpoint->assertOk()->assertJsonPath('source_id', $sessionId);
    }

    public function test_server_preflight_reports_all_overlapping_resource_claims_without_reserving_them(): void
    {
        $fixture = $this->fixture();
        $vehicle = app(VehicleService::class)->create(
            $fixture['actor']['session_id'],
            [
                'registration_number' => 'KR'.substr(str_replace('-', '', (string) Str::uuid7()), 0, 6),
                'make' => 'Toyota',
                'model' => 'Yaris',
                'category_ids' => [],
                'location_ids' => [],
            ],
            (string) Str::uuid7(),
        );
        $location = app(LocationService::class)->create(
            $fixture['actor']['session_id'],
            [
                'type_code' => 'branch',
                'name' => 'Filia preflight',
                'street_and_number' => 'Testowa 1',
                'postal_code' => '00-001',
                'city_reference' => 'Warszawa',
            ],
            (string) Str::uuid7(),
        );
        $lesson = app(CalendarDrivingLessonService::class)->create(
            $fixture['actor']['session_id'],
            [
                'course_enrollment_id' => $fixture['course']['id'],
                'starts_at' => '2026-09-11T10:00:00+02:00',
                'ends_at' => '2026-09-11T11:00:00+02:00',
                'instructor_id' => $fixture['instructor']['id'],
                'vehicle_id' => $vehicle['id'],
                'location_id' => $location['id'],
            ],
            (string) Str::uuid7(),
        );
        $foreign = $this->fixture();
        app(CalendarDrivingLessonService::class)->create(
            $foreign['actor']['session_id'],
            [
                'course_enrollment_id' => $foreign['course']['id'],
                'starts_at' => '2026-09-11T12:00:00+02:00',
                'ends_at' => '2026-09-11T13:00:00+02:00',
                'instructor_id' => $foreign['instructor']['id'],
            ],
            (string) Str::uuid7(),
        );
        $beforeSessions = DB::table('training_sessions')->count();
        $beforeClaims = DB::table('calendar_resource_claims')->count();

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->postJson('/api/v1/calendar/driving-lessons/preflight', [
                'course_enrollment_id' => $fixture['course']['id'],
                'starts_at' => '2026-09-11T10:30:00+02:00',
                'ends_at' => '2026-09-11T11:30:00+02:00',
                'instructor_id' => $fixture['instructor']['id'],
                'vehicle_id' => $vehicle['id'],
                'location_id' => $location['id'],
            ]);

        $response->assertOk()
            ->assertJsonPath('available', false)
            ->assertJsonCount(4, 'conflicts')
            ->assertJsonPath('conflicts.0.source_kind', 'training_session');
        $this->assertEqualsCanonicalizing(
            ['student', 'instructor', 'vehicle', 'location'],
            array_column($response->json('conflicts'), 'resource'),
        );
        $this->assertSame($beforeSessions, DB::table('training_sessions')->count());
        $this->assertSame($beforeClaims, DB::table('calendar_resource_claims')->count());
        $this->assertSame($lesson['source_id'], DB::table('training_sessions')->orderBy('created_at')->value('id'));

        $adjacent = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->postJson('/api/v1/calendar/driving-lessons/preflight', [
                'course_enrollment_id' => $fixture['course']['id'],
                'starts_at' => '2026-09-11T11:00:00+02:00',
                'ends_at' => '2026-09-11T12:00:00+02:00',
                'instructor_id' => $fixture['instructor']['id'],
                'vehicle_id' => $vehicle['id'],
                'location_id' => $location['id'],
            ]);
        $adjacent->assertOk()->assertJsonPath('available', true)->assertJsonCount(0, 'conflicts');
        $this->assertSame($beforeSessions, DB::table('training_sessions')->count());
        $this->assertSame($beforeClaims, DB::table('calendar_resource_claims')->count());
    }

    public function test_server_preflight_rechecks_course_scope_and_create_permission(): void
    {
        $fixture = $this->fixture();
        $foreign = $this->fixture();
        $payload = [
            'course_enrollment_id' => $fixture['course']['id'],
            'starts_at' => '2026-09-11T10:00:00+02:00',
            'ends_at' => '2026-09-11T11:00:00+02:00',
            'instructor_id' => $fixture['instructor']['id'],
        ];

        $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->postJson('/api/v1/calendar/driving-lessons/preflight', [
                ...$payload,
                'course_enrollment_id' => $foreign['course']['id'],
            ])->assertNotFound();

        DB::table('membership_permissions')
            ->where('membership_id', $fixture['actor']['membership_id'])
            ->where('permission_code', 'training_sessions.create')
            ->delete();
        DB::table('membership_permission_scopes')
            ->where('membership_id', $fixture['actor']['membership_id'])
            ->where('permission_code', 'training_sessions.create')
            ->delete();

        $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->postJson('/api/v1/calendar/driving-lessons/preflight', $payload)
            ->assertForbidden();
    }

    public function test_expired_required_instructor_and_vehicle_documents_block_preflight_and_create(): void
    {
        $fixture = $this->fixture();
        $vehicle = app(VehicleService::class)->create($fixture['actor']['session_id'], [
            'registration_number' => 'KR'.substr(str_replace('-', '', (string) Str::uuid7()), 0, 6),
            'make' => 'Toyota', 'model' => 'Yaris', 'category_ids' => [], 'location_ids' => [],
        ], (string) Str::uuid7());
        DB::table('staff_documents')->insert([
            'id' => (string) Str::uuid7(), 'organization_id' => $fixture['actor']['organization_id'],
            'staff_profile_id' => $fixture['instructor']['id'], 'document_type' => 'medical_exam',
            'valid_until' => '2026-09-10', 'created_at' => now(), 'created_by_user_id' => $fixture['actor']['user_id'],
        ]);
        DB::table('vehicle_documents')->insert([
            'id' => (string) Str::uuid7(), 'organization_id' => $fixture['actor']['organization_id'],
            'vehicle_id' => $vehicle['id'], 'document_type' => 'technical_inspection',
            'valid_until' => '2026-09-10', 'created_at' => now(), 'created_by_user_id' => $fixture['actor']['user_id'],
        ]);
        $payload = [
            'course_enrollment_id' => $fixture['course']['id'], 'starts_at' => '2026-09-11T10:00:00+02:00',
            'ends_at' => '2026-09-11T11:00:00+02:00', 'instructor_id' => $fixture['instructor']['id'],
            'vehicle_id' => $vehicle['id'],
        ];
        $preflight = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->postJson('/api/v1/calendar/driving-lessons/preflight', $payload);
        $preflight->assertOk()->assertJsonPath('available', false)->assertJsonPath('blocked', true)
            ->assertJsonPath('document_checks.blocked', true)->assertJsonCount(2, 'document_checks.blockers')
            ->assertJsonFragment(['resource' => 'instructor', 'document_type' => 'medical_exam', 'valid_until' => '2026-09-10'])
            ->assertJsonFragment(['resource' => 'vehicle', 'document_type' => 'technical_inspection', 'valid_until' => '2026-09-10']);
        $before = DB::table('training_sessions')->count();
        $write = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons', $payload);
        $write->assertStatus(409);
        $this->assertStringContainsString('Badanie lekarskie', $write->getContent());
        $this->assertSame($before, DB::table('training_sessions')->count());
    }

    public function test_documents_expiring_within_thirty_days_warn_but_do_not_block_and_optional_ac_is_ignored(): void
    {
        $fixture = $this->fixture();
        $vehicle = app(VehicleService::class)->create($fixture['actor']['session_id'], [
            'registration_number' => 'KR'.substr(str_replace('-', '', (string) Str::uuid7()), 0, 6),
            'make' => 'Toyota', 'model' => 'Yaris', 'category_ids' => [], 'location_ids' => [],
        ], (string) Str::uuid7());
        DB::table('staff_documents')->insert([
            'id' => (string) Str::uuid7(), 'organization_id' => $fixture['actor']['organization_id'],
            'staff_profile_id' => $fixture['instructor']['id'], 'document_type' => 'psychological_exam',
            'valid_until' => '2026-09-20', 'created_at' => now(), 'created_by_user_id' => $fixture['actor']['user_id'],
        ]);
        DB::table('vehicle_documents')->insert([
            'id' => (string) Str::uuid7(), 'organization_id' => $fixture['actor']['organization_id'],
            'vehicle_id' => $vehicle['id'], 'document_type' => 'oc_insurance',
            'valid_until' => '2026-10-11', 'created_at' => now(), 'created_by_user_id' => $fixture['actor']['user_id'],
        ]);
        DB::table('vehicle_documents')->insert([
            'id' => (string) Str::uuid7(), 'organization_id' => $fixture['actor']['organization_id'],
            'vehicle_id' => $vehicle['id'], 'document_type' => 'ac_insurance',
            'valid_until' => '2026-09-01', 'created_at' => now(), 'created_by_user_id' => $fixture['actor']['user_id'],
        ]);
        $payload = [
            'course_enrollment_id' => $fixture['course']['id'], 'starts_at' => '2026-09-11T10:00:00+02:00',
            'ends_at' => '2026-09-11T11:00:00+02:00', 'instructor_id' => $fixture['instructor']['id'],
            'vehicle_id' => $vehicle['id'],
        ];
        $preflight = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->postJson('/api/v1/calendar/driving-lessons/preflight', $payload);
        $preflight->assertOk()->assertJsonPath('available', true)->assertJsonPath('blocked', false)
            ->assertJsonPath('document_checks.blocked', false)->assertJsonCount(0, 'document_checks.blockers')
            ->assertJsonCount(2, 'document_checks.warnings')
            ->assertJsonFragment(['resource' => 'instructor', 'document_type' => 'psychological_exam', 'valid_until' => '2026-09-20'])
            ->assertJsonFragment(['resource' => 'vehicle', 'document_type' => 'oc_insurance', 'valid_until' => '2026-10-11']);
        $write = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons', $payload);
        $write->assertCreated();
    }

    public function test_dashboard_projects_planned_driving_lesson_in_same_month_and_scope_as_calendar(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-03T05:30:00+01:00'));
        $fixture = $this->fixture();
        $session = $fixture['actor']['session_id'];
        $create = function (array $fixture, string $day, string $name): array {
            return app(CalendarDrivingLessonService::class)->create(
                $fixture['actor']['session_id'],
                [
                    'course_enrollment_id' => $fixture['course']['id'],
                    'name' => $name,
                    'starts_at' => $day.'T11:00:00+01:00',
                    'ends_at' => $day.'T12:00:00+01:00',
                    'instructor_id' => $fixture['instructor']['id'],
                ],
                (string) Str::uuid7(),
            );
        };
        $lesson = $create($fixture, '2026-12-02', 'Demo – jazda planowana');
        $create($fixture, '2027-01-02', 'Jazda poza miesiącem');
        $create($this->fixture(), '2026-12-02', 'Jazda obcego OSK');

        $general = app(CalendarEventService::class)->create(
            $session,
            [
                'event_type' => 'general_event',
                'name' => 'Wydarzenie ogólne',
                'starts_at' => '2026-12-02T09:00:00+01:00',
                'ends_at' => '2026-12-02T10:00:00+01:00',
            ],
            (string) Str::uuid7(),
        );

        $this->withSession(['auth_session_id' => $session]);
        $dashboard = $this->getJson('/api/v1/dashboard')->assertOk();
        $range = http_build_query([
            'from' => $dashboard->json('calendar.period_start'),
            'to' => $dashboard->json('calendar.period_end'),
            'event_type' => ['general_event', 'driving_lesson'],
        ]);
        $calendar = $this->getJson('/api/v1/calendar/events?'.$range)->assertOk()->assertJsonCount(2);
        $expected = [$general['id'], $lesson['id']];
        $this->assertSame($expected, array_column($calendar->json(), 'id'));
        $this->assertSame($expected, array_column($dashboard->json('calendar.events'), 'id'));
        $dashboard->assertJsonPath('calendar.events.1.name', 'Demo – jazda planowana')
            ->assertJsonPath('calendar.events.1.event_type', 'driving_lesson')
            ->assertJsonPath('calendar.events.1.status', 'planned');
        $this->assertSame(0, DB::table('calendar_events')->where('id', $lesson['id'])->count());
        $this->assertSame($expected, array_column($this->getJson('/api/v1/dashboard')->assertOk()->json('calendar.events'), 'id'));

        // A linked instructor can only see their own lesson, not an unassigned general event.
        app(StaffService::class)->createPanelAccount($session, $fixture['instructor']['id'], (string) Str::uuid7());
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
        $this->withSession(['auth_session_id' => $readSession]);
        $this->getJson('/api/v1/calendar/events?'.$range)->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $lesson['id']);
        $this->getJson('/api/v1/dashboard')->assertOk()->assertJsonCount(1, 'calendar.events')->assertJsonPath('calendar.events.0.id', $lesson['id']);

        DB::table('membership_permission_scopes')->where('membership_id', $membershipId)->where('permission_code', 'calendar.view')->delete();
        DB::table('membership_permissions')->where('membership_id', $membershipId)->where('permission_code', 'calendar.view')->delete();
        $this->getJson('/api/v1/calendar/events?'.$range)->assertForbidden();
        $this->getJson('/api/v1/dashboard')->assertOk()->assertJsonCount(0, 'calendar.events');
    }

    public function test_dashboard_uses_warsaw_month_boundaries_in_winter_and_summer(): void
    {
        $fixture = $this->fixture();
        $session = $fixture['actor']['session_id'];
        foreach ([
            ['2026-12-01', '+01:00', '2027-01-01'],
            ['2027-07-01', '+02:00', '2027-08-01'],
        ] as [$day, $offset, $nextMonth]) {
            $this->travelTo(CarbonImmutable::parse($day.'T00:15:00'.$offset));
            $lesson = app(CalendarDrivingLessonService::class)->create(
                $session,
                [
                    'course_enrollment_id' => $fixture['course']['id'],
                    'name' => 'Jazda na początku miesiąca',
                    'starts_at' => $day.'T00:30:00'.$offset,
                    'ends_at' => $day.'T00:50:00'.$offset,
                    'instructor_id' => $fixture['instructor']['id'],
                ],
                (string) Str::uuid7(),
            );
            $range = [
                'from' => $day.'T00:00:00'.$offset,
                'to' => $nextMonth.'T00:00:00'.$offset,
            ];
            $this->withSession(['auth_session_id' => $session]);
            $this->getJson('/api/v1/calendar/events?'.http_build_query($range))
                ->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $lesson['id']);
            $dashboard = $this->getJson('/api/v1/dashboard')->assertOk();
            $this->assertSame(
                CarbonImmutable::parse($range['from'])->utc()->toIso8601String(),
                CarbonImmutable::parse($dashboard->json('calendar.period_start'))->utc()->toIso8601String(),
            );
            $this->assertSame(
                CarbonImmutable::parse($range['to'])->utc()->toIso8601String(),
                CarbonImmutable::parse($dashboard->json('calendar.period_end'))->utc()->toIso8601String(),
            );
            $dashboard->assertJsonCount(1, 'calendar.events')->assertJsonPath('calendar.events.0.id', $lesson['id']);
        }
    }

    public function test_student_only_create_requires_exactly_one_active_course(): void
    {
        $fixture = $this->fixture();
        app(CourseEnrollmentService::class)->create(
            $fixture['actor']['session_id'],
            $fixture['student']['id'],
            $this->coursePayload($fixture['instructor']['id']),
            (string) Str::uuid7(),
        );

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons', [
                'student_id' => $fixture['student']['id'],
                'starts_at' => '2026-09-12T10:00:00+02:00',
                'ends_at' => '2026-09-12T11:00:00+02:00',
                'instructor_id' => $fixture['instructor']['id'],
            ]);

        $response->assertUnprocessable()->assertJsonPath('error.code', 'VALIDATION_FAILED');
        $this->assertSame(0, DB::table('training_sessions')->count());
    }

    public function test_calendar_manage_permission_alone_cannot_create_formal_training(): void
    {
        $fixture = $this->fixture();
        DB::table('membership_permission_scopes')
            ->where('membership_id', $fixture['actor']['membership_id'])
            ->where('permission_code', 'training_sessions.create')
            ->delete();
        DB::table('membership_permissions')
            ->where('membership_id', $fixture['actor']['membership_id'])
            ->where('permission_code', 'training_sessions.create')
            ->delete();

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons', [
                'course_enrollment_id' => $fixture['course']['id'],
                'starts_at' => '2026-09-12T10:00:00+02:00',
                'ends_at' => '2026-09-12T11:00:00+02:00',
                'instructor_id' => $fixture['instructor']['id'],
            ]);

        $response->assertForbidden();
        $this->assertSame(0, DB::table('training_sessions')->count());
        $this->assertSame(0, DB::table('calendar_events')->count());
    }

    public function test_calendar_metadata_patch_uses_training_session_version_and_preserves_meeting_place_xor(): void
    {
        $fixture = $this->fixture();
        $projection = app(CalendarDrivingLessonService::class)->create(
            $fixture['actor']['session_id'],
            [
                'course_enrollment_id' => $fixture['course']['id'],
                'name' => 'Pierwsza nazwa',
                'starts_at' => '2026-09-13T10:00:00+02:00',
                'ends_at' => '2026-09-13T11:00:00+02:00',
                'instructor_id' => $fixture['instructor']['id'],
                'custom_meeting_place' => 'Brama WORD',
            ],
            (string) Str::uuid7(),
        );
        $sessionId = (string) $projection['source_id'];

        $patched = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('If-Match', '"v1"')
            ->patchJson("/api/v1/training-sessions/{$sessionId}", [
                'display_name' => 'Druga nazwa',
            ]);
        $patched->assertOk()
            ->assertHeader('ETag', '"v2"')
            ->assertJsonPath('display_name', 'Druga nazwa')
            ->assertJsonPath('custom_meeting_place', 'Brama WORD');
        $this->assertSame(1, DB::table('training_session_calendar_details')->where('training_session_id', $sessionId)->count());

        $location = app(LocationService::class)->create(
            $fixture['actor']['session_id'],
            [
                'type_code' => 'branch',
                'name' => 'Filia',
                'street_and_number' => 'Testowa 1',
                'postal_code' => '00-001',
                'city_reference' => 'Warszawa',
            ],
            (string) Str::uuid7(),
        );

        $invalid = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('If-Match', '"v2"')
            ->patchJson("/api/v1/training-sessions/{$sessionId}", [
                'location_id' => $location['id'],
            ]);
        $invalid->assertUnprocessable()->assertJsonPath('error.code', 'VALIDATION_FAILED');

        $valid = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('If-Match', '"v2"')
            ->patchJson("/api/v1/training-sessions/{$sessionId}", [
                'location_id' => $location['id'],
                'custom_meeting_place' => null,
            ]);
        $valid->assertOk()
            ->assertHeader('ETag', '"v3"')
            ->assertJsonPath('custom_meeting_place', null)
            ->assertJsonPath('location_id', $location['id']);
    }

    public function test_calendar_view_can_read_formal_projection_without_training_view_permission_and_theory_is_not_projected(): void
    {
        $fixture = $this->fixture();
        $practical = app(CalendarDrivingLessonService::class)->create(
            $fixture['actor']['session_id'],
            [
                'course_enrollment_id' => $fixture['course']['id'],
                'starts_at' => '2026-09-14T10:00:00+02:00',
                'ends_at' => '2026-09-14T11:00:00+02:00',
                'instructor_id' => $fixture['instructor']['id'],
            ],
            (string) Str::uuid7(),
        );
        app(TrainingSessionService::class)->create(
            $fixture['actor']['session_id'],
            $fixture['course']['id'],
            [
                'session_type' => 'theory',
                'starts_at' => '2026-09-14T12:00:00+02:00',
                'ends_at' => '2026-09-14T13:00:00+02:00',
                'instructor_id' => $fixture['instructor']['id'],
                'vehicle_id' => null,
                'location_id' => null,
            ],
            (string) Str::uuid7(),
        );

        $membershipId = FoundationSchema::member($fixture['actor']['organization_id']);
        FoundationSchema::grant($membershipId, 'calendar.view', ['organization']);
        $userId = (string) DB::table('organization_memberships')->where('id', $membershipId)->value('user_id');
        $readSessionId = (string) Str::uuid7();
        DB::table('auth_sessions')->insert([
            'id' => $readSessionId,
            'user_id' => $userId,
            'organization_membership_id' => $membershipId,
            'token_or_framework_session_hash' => hash('sha256', $readSessionId),
            'created_at' => now(),
        ]);

        $detail = $this->withSession(['auth_session_id' => $readSessionId])
            ->getJson('/api/v1/calendar/driving-lessons/'.(string) $practical['source_id']);
        $detail->assertOk()->assertJsonPath('event_type', 'driving_lesson');

        $list = $this->withSession(['auth_session_id' => $readSessionId])
            ->getJson('/api/v1/calendar/events?event_type[]=driving_lesson');
        $list->assertOk()->assertJsonCount(1);
        $this->assertSame($practical['source_id'], $list->json('0.source_id'));
    }

    public function test_instructor_absence_resolution_moves_all_conflicting_lessons_and_saves_absence_atomically(): void
    {
        $fixture = $this->fixture();
        FoundationSchema::grant($fixture['actor']['membership_id'], 'calendar.publish_student_slots', ['organization']);
        $lesson = app(CalendarDrivingLessonService::class)->create(
            $fixture['actor']['session_id'],
            [
                'course_enrollment_id' => $fixture['course']['id'],
                'starts_at' => '2026-09-11T10:00:00+02:00',
                'ends_at' => '2026-09-11T11:00:00+02:00',
                'instructor_id' => $fixture['instructor']['id'],
            ],
            (string) Str::uuid7(),
        );
        $replacement = app(StaffService::class)->create(
            $fixture['actor']['session_id'],
            [
                'email' => 'replacement.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
                'first_name' => 'Ewa',
                'last_name' => 'Zastępcza',
                'staff_type_codes' => ['Instructor'],
                'category_ids' => [],
                'location_ids' => [],
            ],
            (string) Str::uuid7(),
        );
        $sessionId = (string) $lesson['source_id'];
        $key = (string) Str::uuid7();
        $payload = [
            'intervals' => [[
                'starts_at' => '2026-09-11T09:00:00+02:00',
                'ends_at' => '2026-09-11T12:00:00+02:00',
            ]],
            'updates' => [[
                'training_session_id' => $sessionId,
                'version' => 1,
                'starts_at' => '2026-09-11T10:00:00+02:00',
                'ends_at' => '2026-09-11T11:00:00+02:00',
                'instructor_id' => $replacement['id'],
                'vehicle_id' => null,
                'location_id' => null,
            ]],
        ];

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/instructors/'.$fixture['instructor']['id'].'/absences/resolve', $payload);

        $response->assertOk()
            ->assertJsonPath('rescheduled_count', 1)
            ->assertJsonPath('updated.0.id', $sessionId)
            ->assertJsonPath('updated.0.instructor_id', $replacement['id'])
            ->assertJsonPath('updated.0.version', 2);
        $this->assertSame($replacement['id'], DB::table('training_sessions')->where('id', $sessionId)->value('instructor_id'));
        $this->assertSame(1, DB::table('calendar_resource_claims')
            ->where('claim_owner_kind', 'training_session')
            ->where('claim_owner_id', $sessionId)
            ->where('instructor_id', $replacement['id'])
            ->count());
        $this->assertSame(0, DB::table('calendar_resource_claims')
            ->where('claim_owner_kind', 'training_session')
            ->where('claim_owner_id', $sessionId)
            ->where('instructor_id', $fixture['instructor']['id'])
            ->count());

        $absence = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->getJson('/api/v1/instructors/'.$fixture['instructor']['id'].'/absences');
        $absence->assertOk()->assertJsonCount(1, 'intervals');

        $replay = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/instructors/'.$fixture['instructor']['id'].'/absences/resolve', $payload);
        $replay->assertOk()->assertJsonPath('rescheduled_count', 1)->assertJsonPath('updated.0.version', 2);
        $this->assertSame(2, (int) DB::table('training_sessions')->where('id', $sessionId)->value('version'));
    }

    public function test_instructor_absence_resolution_rolls_back_everything_when_a_lesson_version_is_stale(): void
    {
        $fixture = $this->fixture();
        FoundationSchema::grant($fixture['actor']['membership_id'], 'calendar.publish_student_slots', ['organization']);
        $lesson = app(CalendarDrivingLessonService::class)->create(
            $fixture['actor']['session_id'],
            [
                'course_enrollment_id' => $fixture['course']['id'],
                'starts_at' => '2026-09-11T10:00:00+02:00',
                'ends_at' => '2026-09-11T11:00:00+02:00',
                'instructor_id' => $fixture['instructor']['id'],
            ],
            (string) Str::uuid7(),
        );
        $sessionId = (string) $lesson['source_id'];
        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/instructors/'.$fixture['instructor']['id'].'/absences/resolve', [
                'intervals' => [[
                    'starts_at' => '2026-09-11T09:00:00+02:00',
                    'ends_at' => '2026-09-11T12:00:00+02:00',
                ]],
                'updates' => [[
                    'training_session_id' => $sessionId,
                    'version' => 99,
                    'starts_at' => '2026-09-11T10:00:00+02:00',
                    'ends_at' => '2026-09-11T11:00:00+02:00',
                    'instructor_id' => $fixture['instructor']['id'],
                    'vehicle_id' => null,
                    'location_id' => null,
                ]],
            ]);

        $response->assertStatus(409);
        $this->assertSame($fixture['instructor']['id'], DB::table('training_sessions')->where('id', $sessionId)->value('instructor_id'));
        $this->assertSame(1, (int) DB::table('training_sessions')->where('id', $sessionId)->value('version'));
        $absence = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->getJson('/api/v1/instructors/'.$fixture['instructor']['id'].'/absences');
        $absence->assertOk()->assertJsonCount(0, 'intervals');
        $this->assertSame(1, DB::table('calendar_resource_claims')
            ->where('claim_owner_kind', 'training_session')
            ->where('claim_owner_id', $sessionId)
            ->where('instructor_id', $fixture['instructor']['id'])
            ->count());
    }

    /**
     * @return array{
     *   actor:array{organization_id:string,user_id:string,membership_id:string,session_id:string},
     *   instructor:array<string,mixed>,
     *   student:array<string,mixed>,
     *   course:array<string,mixed>
     * }
     */
    public function test_bulk_day_copy_rolls_back_every_new_lesson_when_any_target_conflicts(): void
    {
        $fixture = $this->fixture();
        app(CalendarDrivingLessonService::class)->create(
            $fixture['actor']['session_id'],
            [
                'course_enrollment_id' => $fixture['course']['id'],
                'starts_at' => '2026-09-11T10:00:00+02:00',
                'ends_at' => '2026-09-11T11:00:00+02:00',
                'instructor_id' => $fixture['instructor']['id'],
            ],
            (string) Str::uuid7(),
        );
        $beforeSessions = DB::table('training_sessions')->count();
        $beforeClaims = DB::table('calendar_resource_claims')->count();

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/bulk-copy', [
                'lessons' => [
                    [
                        'course_enrollment_id' => $fixture['course']['id'],
                        'starts_at' => '2026-09-11T12:00:00+02:00',
                        'ends_at' => '2026-09-11T13:00:00+02:00',
                        'instructor_id' => $fixture['instructor']['id'],
                    ],
                    [
                        'course_enrollment_id' => $fixture['course']['id'],
                        'starts_at' => '2026-09-11T10:30:00+02:00',
                        'ends_at' => '2026-09-11T11:30:00+02:00',
                        'instructor_id' => $fixture['instructor']['id'],
                    ],
                ],
            ]);

        $response->assertStatus(409);
        $this->assertSame($beforeSessions, DB::table('training_sessions')->count());
        $this->assertSame($beforeClaims, DB::table('calendar_resource_claims')->count());
        $this->assertSame(1, DB::table('training_sessions')->where('status', 'planned')->count());
    }

    public function test_vehicle_week_copy_persists_lessons_with_the_same_vehicle_atomically(): void
    {
        $fixture = $this->fixture();
        $vehicle = app(VehicleService::class)->create($fixture['actor']['session_id'], [
            'registration_number' => 'KR'.substr(str_replace('-', '', (string) Str::uuid7()), -8), 'make' => 'Toyota', 'model' => 'Yaris', 'category_ids' => [], 'location_ids' => [],
        ], (string) Str::uuid7());
        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/bulk-copy', ['lessons' => [
                ['course_enrollment_id' => $fixture['course']['id'], 'starts_at' => '2026-09-22T10:00:00+02:00', 'ends_at' => '2026-09-22T11:00:00+02:00', 'instructor_id' => $fixture['instructor']['id'], 'vehicle_id' => $vehicle['id']],
                ['course_enrollment_id' => $fixture['course']['id'], 'starts_at' => '2026-09-24T12:00:00+02:00', 'ends_at' => '2026-09-24T13:00:00+02:00', 'instructor_id' => $fixture['instructor']['id'], 'vehicle_id' => $vehicle['id']],
            ]]);
        $response->assertCreated()->assertJsonPath('count', 2);
        foreach ($response->json('created') as $lesson) {
            $this->assertSame($vehicle['id'], $lesson['vehicle_id']);
            $this->assertSame($fixture['instructor']['id'], $lesson['instructor_id']);
            $this->assertSame('planned', $lesson['status']);
            $this->assertSame(1, DB::table('calendar_resource_claims')->where('claim_owner_kind', 'training_session')->where('claim_owner_id', $lesson['id'])->where('vehicle_id', $vehicle['id'])->count());
        }
        $this->assertSame(2, DB::table('training_sessions')->count());
    }

    public function test_instructor_month_copy_persists_selected_lessons_with_same_day_numbers_atomically(): void
    {
        $fixture = $this->fixture();
        $vehicle = app(VehicleService::class)->create($fixture['actor']['session_id'], [
            'registration_number' => 'KR'.substr(str_replace('-', '', (string) Str::uuid7()), -8),
            'make' => 'Toyota',
            'model' => 'Yaris',
            'category_ids' => [],
            'location_ids' => [],
        ], (string) Str::uuid7());
        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/bulk-copy', ['lessons' => [
                ['course_enrollment_id' => $fixture['course']['id'], 'starts_at' => '2026-10-15T10:00:00+02:00', 'ends_at' => '2026-10-15T11:00:00+02:00', 'instructor_id' => $fixture['instructor']['id'], 'vehicle_id' => $vehicle['id']],
                ['course_enrollment_id' => $fixture['course']['id'], 'starts_at' => '2026-10-17T12:00:00+02:00', 'ends_at' => '2026-10-17T13:00:00+02:00', 'instructor_id' => $fixture['instructor']['id'], 'vehicle_id' => $vehicle['id']],
            ]]);
        $response->assertCreated()->assertJsonPath('count', 2);
        foreach ($response->json('created') as $lesson) {
            $this->assertSame($fixture['instructor']['id'], $lesson['instructor_id']);
            $this->assertSame($vehicle['id'], $lesson['vehicle_id']);
            $this->assertSame('planned', $lesson['status']);
            $this->assertSame(1, DB::table('calendar_resource_claims')->where('claim_owner_kind', 'training_session')->where('claim_owner_id', $lesson['id'])->where('vehicle_id', $vehicle['id'])->count());
        }
        $this->assertSame(2, DB::table('training_sessions')->count());
    }

    public function test_vehicle_month_copy_persists_selected_lessons_with_same_day_numbers_atomically(): void
    {
        $fixture = $this->fixture();
        $vehicle = app(VehicleService::class)->create($fixture['actor']['session_id'], [
            'registration_number' => 'KR'.substr(str_replace('-', '', (string) Str::uuid7()), -8),
            'make' => 'Toyota',
            'model' => 'Yaris',
            'category_ids' => [],
            'location_ids' => [],
        ], (string) Str::uuid7());
        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/bulk-copy', ['lessons' => [
                ['course_enrollment_id' => $fixture['course']['id'], 'starts_at' => '2026-10-15T10:00:00+02:00', 'ends_at' => '2026-10-15T11:00:00+02:00', 'instructor_id' => $fixture['instructor']['id'], 'vehicle_id' => $vehicle['id']],
                ['course_enrollment_id' => $fixture['course']['id'], 'starts_at' => '2026-10-17T12:00:00+02:00', 'ends_at' => '2026-10-17T13:00:00+02:00', 'instructor_id' => $fixture['instructor']['id'], 'vehicle_id' => $vehicle['id']],
            ]]);
        $response->assertCreated()->assertJsonPath('count', 2);
        foreach ($response->json('created') as $lesson) {
            $this->assertSame($fixture['instructor']['id'], $lesson['instructor_id']);
            $this->assertSame($vehicle['id'], $lesson['vehicle_id']);
            $this->assertSame('planned', $lesson['status']);
            $this->assertSame(1, DB::table('calendar_resource_claims')->where('claim_owner_kind', 'training_session')->where('claim_owner_id', $lesson['id'])->where('vehicle_id', $vehicle['id'])->count());
        }
        $this->assertSame(2, DB::table('training_sessions')->count());
    }

    public function test_instructor_week_copy_persists_only_the_operator_selected_batch_atomically(): void
    {
        $fixture = $this->fixture();
        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/bulk-copy', [
                'lessons' => [
                    [
                        'course_enrollment_id' => $fixture['course']['id'],
                        'starts_at' => '2026-09-22T10:00:00+02:00',
                        'ends_at' => '2026-09-22T11:00:00+02:00',
                        'instructor_id' => $fixture['instructor']['id'],
                    ],
                    [
                        'course_enrollment_id' => $fixture['course']['id'],
                        'starts_at' => '2026-09-24T12:00:00+02:00',
                        'ends_at' => '2026-09-24T13:00:00+02:00',
                        'instructor_id' => $fixture['instructor']['id'],
                    ],
                ],
            ]);

        $response->assertCreated()->assertJsonPath('count', 2);
        $created = $response->json('created');
        $this->assertCount(2, $created);
        $this->assertSame(
            ['2026-09-22T08:00:00.000000Z', '2026-09-24T10:00:00.000000Z'],
            array_map(static fn (array $lesson): string => CarbonImmutable::parse($lesson['starts_at'])->utc()->format('Y-m-d\\TH:i:s.u\\Z'), $created),
        );
        foreach ($created as $lesson) {
            $this->assertSame($fixture['course']['id'], $lesson['course_enrollment_id']);
            $this->assertSame($fixture['instructor']['id'], $lesson['instructor_id']);
            $this->assertSame('planned', $lesson['status']);
            $this->assertSame(1, (int) $lesson['version']);
            $this->assertSame(1, DB::table('calendar_resource_claims')
                ->where('claim_owner_kind', 'training_session')
                ->where('claim_owner_id', $lesson['id'])
                ->where('instructor_id', $fixture['instructor']['id'])
                ->count());
        }
        $this->assertSame(2, DB::table('training_sessions')->count());
    }

    public function test_bulk_day_copy_requires_explicit_training_session_create_permission(): void
    {
        $fixture = $this->fixture();
        DB::table('membership_permissions')
            ->where('membership_id', $fixture['actor']['membership_id'])
            ->where('permission_code', 'training_sessions.create')
            ->delete();
        DB::table('membership_permission_scopes')
            ->where('membership_id', $fixture['actor']['membership_id'])
            ->where('permission_code', 'training_sessions.create')
            ->delete();

        $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/bulk-copy', [
                'lessons' => [[
                    'course_enrollment_id' => $fixture['course']['id'],
                    'starts_at' => '2026-09-11T12:00:00+02:00',
                    'ends_at' => '2026-09-11T13:00:00+02:00',
                    'instructor_id' => $fixture['instructor']['id'],
                ]],
            ])
            ->assertForbidden();

        $this->assertSame(0, DB::table('training_sessions')->count());
        $this->assertSame(0, DB::table('calendar_resource_claims')->count());
    }

    public function test_reschedule_preflight_excludes_the_current_lesson_and_reports_other_resource_conflicts(): void
    {
        $fixture = $this->fixture();
        $first = app(CalendarDrivingLessonService::class)->create($fixture['actor']['session_id'], [
            'course_enrollment_id' => $fixture['course']['id'],
            'starts_at' => '2026-09-11T10:00:00+02:00',
            'ends_at' => '2026-09-11T11:00:00+02:00',
            'instructor_id' => $fixture['instructor']['id'],
        ], (string) Str::uuid7());
        $second = app(CalendarDrivingLessonService::class)->create($fixture['actor']['session_id'], [
            'course_enrollment_id' => $fixture['course']['id'],
            'starts_at' => '2026-09-11T12:00:00+02:00',
            'ends_at' => '2026-09-11T13:00:00+02:00',
            'instructor_id' => $fixture['instructor']['id'],
        ], (string) Str::uuid7());

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->postJson('/api/v1/calendar/driving-lessons/'.$first['source_id'].'/reschedule-preflight', [
                'starts_at' => '2026-09-11T12:00:00+02:00',
                'ends_at' => '2026-09-11T13:00:00+02:00',
                'instructor_id' => $fixture['instructor']['id'],
            ]);

        $response->assertOk()
            ->assertJsonPath('available', false)
            ->assertJsonCount(2, 'conflicts');
        $this->assertEqualsCanonicalizing(
            ['student', 'instructor'],
            array_column($response->json('conflicts'), 'resource'),
        );
        $this->assertSame($second['source_id'], DB::table('calendar_resource_claims')
            ->where('claim_owner_kind', 'training_session')
            ->where('claim_owner_id', $second['source_id'])
            ->value('claim_owner_id'));
        $this->assertSame(2, DB::table('training_sessions')->count());
        $this->assertSame(2, DB::table('training_sessions')->where('status', 'planned')->count());
    }

    public function test_reschedule_preflight_requires_training_session_edit_permission(): void
    {
        $fixture = $this->fixture();
        $lesson = app(CalendarDrivingLessonService::class)->create($fixture['actor']['session_id'], [
            'course_enrollment_id' => $fixture['course']['id'],
            'starts_at' => '2026-09-11T10:00:00+02:00',
            'ends_at' => '2026-09-11T11:00:00+02:00',
            'instructor_id' => $fixture['instructor']['id'],
        ], (string) Str::uuid7());
        DB::table('membership_permissions')
            ->where('membership_id', $fixture['actor']['membership_id'])
            ->where('permission_code', 'training_sessions.edit')
            ->delete();
        DB::table('membership_permission_scopes')
            ->where('membership_id', $fixture['actor']['membership_id'])
            ->where('permission_code', 'training_sessions.edit')
            ->delete();

        $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->postJson('/api/v1/calendar/driving-lessons/'.$lesson['source_id'].'/reschedule-preflight', [
                'starts_at' => '2026-09-11T12:00:00+02:00',
                'ends_at' => '2026-09-11T13:00:00+02:00',
                'instructor_id' => $fixture['instructor']['id'],
            ])
            ->assertForbidden();
    }

    public function test_bulk_day_copy_can_reassign_the_vehicle_without_changing_the_instructor_or_course(): void
    {
        $fixture = $this->fixture();
        $sourceVehicle = app(VehicleService::class)->create($fixture['actor']['session_id'], [
            'registration_number' => 'KR'.substr(str_replace('-', '', (string) Str::uuid7()), -8),
            'make' => 'Toyota', 'model' => 'Yaris', 'category_ids' => [], 'location_ids' => [],
        ], (string) Str::uuid7());
        $targetVehicle = app(VehicleService::class)->create($fixture['actor']['session_id'], [
            'registration_number' => 'KR'.substr(str_replace('-', '', (string) Str::uuid7()), -8),
            'make' => 'Toyota', 'model' => 'Yaris', 'category_ids' => [], 'location_ids' => [],
        ], (string) Str::uuid7());
        app(CalendarDrivingLessonService::class)->create($fixture['actor']['session_id'], [
            'course_enrollment_id' => $fixture['course']['id'],
            'starts_at' => '2026-09-11T10:00:00+02:00',
            'ends_at' => '2026-09-11T11:00:00+02:00',
            'instructor_id' => $fixture['instructor']['id'],
            'vehicle_id' => $sourceVehicle['id'],
        ], (string) Str::uuid7());

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/bulk-copy', [
                'lessons' => [[
                    'course_enrollment_id' => $fixture['course']['id'],
                    'starts_at' => '2026-09-12T10:00:00+02:00',
                    'ends_at' => '2026-09-12T11:00:00+02:00',
                    'instructor_id' => $fixture['instructor']['id'],
                    'vehicle_id' => $targetVehicle['id'],
                ]],
            ]);

        $response->assertCreated()->assertJsonPath('count', 1);
        $created = $response->json('created.0');
        $this->assertSame($fixture['course']['id'], $created['course_enrollment_id']);
        $this->assertSame($fixture['instructor']['id'], $created['instructor_id']);
        $this->assertSame($targetVehicle['id'], $created['vehicle_id']);
        $this->assertSame(2, DB::table('training_sessions')->count());
        $this->assertSame(1, DB::table('calendar_resource_claims')
            ->where('claim_owner_kind', 'training_session')
            ->where('claim_owner_id', $created['id'])
            ->where('vehicle_id', $targetVehicle['id'])
            ->count());
    }

    private function fixture(): array
    {
        $actor = FoundationSchema::actor();
        foreach ([
            'calendar.view', 'calendar.manage.organization',
            'students.view', 'students.create',
            'courses.view', 'courses.create',
            'training_sessions.view', 'training_sessions.create', 'training_sessions.edit', 'training_sessions.cancel',
        ] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }

        $instructor = app(StaffService::class)->create(
            $actor['session_id'],
            [
                'email' => 'driving.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
                'first_name' => 'Jan',
                'last_name' => 'Instruktor',
                'staff_type_codes' => ['Instructor'],
                'category_ids' => [],
                'location_ids' => [],
            ],
            (string) Str::uuid7(),
        );
        $student = app(StudentService::class)->create(
            $actor['session_id'],
            ['first_name' => 'Anna', 'last_name' => 'Nowak', 'pesel' => '02070803628', 'no_pesel' => false],
            (string) Str::uuid7(),
        );
        $course = app(CourseEnrollmentService::class)->create(
            $actor['session_id'],
            $student['id'],
            $this->coursePayload($instructor['id']),
            (string) Str::uuid7(),
        );

        return compact('actor', 'instructor', 'student', 'course');
    }

    /** @return array<string,mixed> */
    private function coursePayload(string $instructorId): array
    {
        return [
            'training_type' => 'basic',
            'driving_category_code' => 'B',
            'pkk_number' => 'PKK-'.str_replace('-', '', (string) Str::uuid7()),
            'started_at' => '2026-09-11T08:00:00+02:00',
            'declared_theory_minutes' => 0,
            'declared_practical_minutes' => 0,
            'recognized_external_theory_minutes' => 0,
            'recognized_external_practical_minutes' => 0,
            'lead_instructor_id' => $instructorId,
            'location_id' => null,
        ];
    }

    public function test_practical_lesson_duration_is_limited_to_fifteen_through_two_hundred_forty_minutes_on_preflight_and_write(): void
    {
        $fixture = $this->fixture();
        $base = [
            'course_enrollment_id' => $fixture['course']['id'],
            'instructor_id' => $fixture['instructor']['id'],
        ];

        foreach ([
            ['starts_at' => '2026-09-11T10:00:00+02:00', 'ends_at' => '2026-09-11T10:14:00+02:00'],
            ['starts_at' => '2026-09-11T10:00:00+02:00', 'ends_at' => '2026-09-11T14:01:00+02:00'],
        ] as $interval) {
            $payload = [...$base, ...$interval];
            $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
                ->postJson('/api/v1/calendar/driving-lessons/preflight', $payload)
                ->assertStatus(422);

            $before = DB::table('training_sessions')->count();
            $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
                ->withHeader('Idempotency-Key', (string) Str::uuid7())
                ->postJson('/api/v1/calendar/driving-lessons', $payload)
                ->assertStatus(422);
            $this->assertSame($before, DB::table('training_sessions')->count());
        }

        foreach ([15, 240] as $minutes) {
            $startsAt = $minutes === 15
                ? CarbonImmutable::parse('2026-09-11T10:00:00+02:00')
                : CarbonImmutable::parse('2026-09-11T14:00:00+02:00');
            $payload = [
                ...$base,
                'starts_at' => $startsAt->toIso8601String(),
                'ends_at' => $startsAt->addMinutes($minutes)->toIso8601String(),
            ];
            $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
                ->postJson('/api/v1/calendar/driving-lessons/preflight', $payload)
                ->assertOk()->assertJsonPath('duration_minutes', $minutes);
            $created = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
                ->withHeader('Idempotency-Key', (string) Str::uuid7())
                ->postJson('/api/v1/calendar/driving-lessons', $payload)
                ->assertCreated();
            $this->assertSame(
                $minutes,
                (int) DB::table('training_sessions')->where('id', $created->json('source_id'))->value('duration_minutes'),
            );
        }
    }

    public function test_weekly_dispatch_pdf_is_tenant_scoped_read_only_and_uses_organization_local_week_boundaries(): void
    {
        $fixture = $this->fixture();
        app(CalendarDrivingLessonService::class)->create(
            $fixture['actor']['session_id'],
            [
                'course_enrollment_id' => $fixture['course']['id'],
                'starts_at' => '2026-09-11T10:00:00+02:00',
                'ends_at' => '2026-09-11T11:00:00+02:00',
                'instructor_id' => $fixture['instructor']['id'],
            ],
            (string) Str::uuid7(),
        );
        $beforeSessions = DB::table('training_sessions')->count();
        $beforeClaims = DB::table('calendar_resource_claims')->count();

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->get('/api/v1/calendar/day-plan.pdf?week_start=2026-09-07');

        $response->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Calendar-Timezone', 'Europe/Warsaw')
            ->assertHeader('X-Calendar-Row-Count', '1')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringStartsWith('%PDF-1.4', (string) $response->streamedContent());
        $this->assertSame($beforeSessions, DB::table('training_sessions')->count());
        $this->assertSame($beforeClaims, DB::table('calendar_resource_claims')->count());

        $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->get('/api/v1/calendar/day-plan.pdf?week_start=2026-09-08')
            ->assertUnprocessable();
    }
}
