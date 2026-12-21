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

final class CalendarBulkRescheduleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FoundationSchema::reset();
    }

    public function test_bulk_reschedule_moves_selected_lessons_atomically_and_preserves_their_courses(): void
    {
        $fixture = $this->fixture();
        $first = $this->createLesson($fixture, '2027-01-15T10:00:00+01:00', '2027-01-15T11:00:00+01:00');
        $second = $this->createLesson($fixture, '2027-01-15T12:00:00+01:00', '2027-01-15T13:00:00+01:00');

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/bulk-reschedule', [
                'updates' => [
                    $this->updatePayload($first, '2027-01-16T10:00:00+01:00', '2027-01-16T11:00:00+01:00'),
                    $this->updatePayload($second, '2027-01-16T12:00:00+01:00', '2027-01-16T13:00:00+01:00'),
                ],
            ]);

        $response->assertOk()
            ->assertJsonPath('count', 2)
            ->assertJsonCount(2, 'updated');
        /** @var list<array<string,mixed>> $updated */
        $updated = $response->json('updated');
        $this->assertSame(
            ['2027-01-16T09:00:00+00:00', '2027-01-16T11:00:00+00:00'],
            array_map(static fn (array $lesson): string => (string) $lesson['starts_at'], $updated),
        );
        $this->assertSame(2, DB::table('training_sessions')->whereIn('id', [$first['id'], $second['id']])->where('version', 2)->count());
        $claims = DB::table('calendar_resource_claims')
            ->whereIn('claim_owner_id', [$first['id'], $second['id']])
            ->where('claim_owner_kind', 'training_session')
            ->where('starts_at', '>=', '2027-01-16T00:00:00+00:00')
            ->get();
        $this->assertCount(4, $claims);
        $this->assertSame(2, $claims->whereNotNull('student_id')->count());
        $this->assertSame(2, $claims->whereNotNull('instructor_id')->count());
        $this->assertSame(0, $claims->whereNotNull('vehicle_id')->count());
        $this->assertSame(0, $claims->whereNotNull('location_id')->count());
        $this->assertSame(
            ['2027-01-16 09:00:00', '2027-01-16 11:00:00'],
            $claims->pluck('starts_at')->map(static fn ($value): string => substr((string) $value, 0, 19))->unique()->sort()->values()->all(),
        );
        $this->assertSame(2, DB::table('training_sessions')
            ->whereIn('id', [$first['id'], $second['id']])
            ->where('course_enrollment_id', $fixture['course']['id'])
            ->count());
    }

    public function test_bulk_reschedule_rolls_back_every_lesson_when_one_target_conflicts(): void
    {
        $fixture = $this->fixture();
        $first = $this->createLesson($fixture, '2027-01-15T10:00:00+01:00', '2027-01-15T11:00:00+01:00');
        $second = $this->createLesson($fixture, '2027-01-15T12:00:00+01:00', '2027-01-15T13:00:00+01:00');
        $blocker = $this->createLesson($fixture, '2027-01-16T12:00:00+01:00', '2027-01-16T13:00:00+01:00');

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/bulk-reschedule', [
                'updates' => [
                    $this->updatePayload($first, '2027-01-16T10:00:00+01:00', '2027-01-16T11:00:00+01:00'),
                    $this->updatePayload($second, '2027-01-16T12:00:00+01:00', '2027-01-16T13:00:00+01:00'),
                ],
            ]);

        $response->assertStatus(409);
        $this->assertSame(1, (int) DB::table('training_sessions')->where('id', $first['id'])->value('version'));
        $this->assertSame('2027-01-15 09:00:00', substr((string) DB::table('training_sessions')->where('id', $first['id'])->value('starts_at'), 0, 19));
        $this->assertSame(1, (int) DB::table('training_sessions')->where('id', $second['id'])->value('version'));
        $this->assertSame(1, (int) DB::table('training_sessions')->where('id', $blocker['id'])->value('version'));
        $this->assertSame(6, DB::table('calendar_resource_claims')->count());
        $this->assertSame(3, DB::table('training_sessions')->count());
    }

    public function test_bulk_reschedule_replay_is_idempotent_and_does_not_increment_versions_twice(): void
    {
        $fixture = $this->fixture();
        $first = $this->createLesson($fixture, '2027-01-15T10:00:00+01:00', '2027-01-15T11:00:00+01:00');
        $second = $this->createLesson($fixture, '2027-01-15T12:00:00+01:00', '2027-01-15T13:00:00+01:00');
        $key = (string) Str::uuid7();
        $payload = [
            'updates' => [
                $this->updatePayload($first, '2027-01-16T10:00:00+01:00', '2027-01-16T11:00:00+01:00'),
                $this->updatePayload($second, '2027-01-16T12:00:00+01:00', '2027-01-16T13:00:00+01:00'),
            ],
        ];

        $firstResponse = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/calendar/driving-lessons/bulk-reschedule', $payload);
        $firstResponse->assertOk();

        $replay = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/calendar/driving-lessons/bulk-reschedule', $payload);
        $replay->assertOk()->assertExactJson($firstResponse->json());

        $this->assertSame(2, DB::table('training_sessions')->whereIn('id', [$first['id'], $second['id']])->where('version', 2)->count());
        $claims = DB::table('calendar_resource_claims')
            ->whereIn('claim_owner_id', [$first['id'], $second['id']])
            ->where('claim_owner_kind', 'training_session')
            ->where('starts_at', '>=', '2027-01-16T00:00:00+00:00')
            ->get();
        $this->assertCount(4, $claims);
        $this->assertSame(2, $claims->whereNotNull('student_id')->count());
        $this->assertSame(2, $claims->whereNotNull('instructor_id')->count());
        $this->assertSame(0, $claims->whereNotNull('vehicle_id')->count());
        $this->assertSame(0, $claims->whereNotNull('location_id')->count());
        $this->assertSame(
            ['2027-01-16 09:00:00', '2027-01-16 11:00:00'],
            $claims->pluck('starts_at')->map(static fn ($value): string => substr((string) $value, 0, 19))->unique()->sort()->values()->all(),
        );
    }

    public function test_bulk_assignment_fills_missing_vehicle_atomically_and_replay_does_not_increment_versions(): void
    {
        $fixture = $this->fixture();
        $vehicle = app(VehicleService::class)->create($fixture['actor']['session_id'], [
            'registration_number' => 'KR'.substr(str_replace('-', '', (string) Str::uuid7()), -6),
            'make' => 'Toyota',
            'model' => 'Yaris',
            'category_ids' => [],
            'location_ids' => [],
        ], (string) Str::uuid7());
        $first = $this->createLesson($fixture, '2027-01-15T10:00:00+01:00', '2027-01-15T11:00:00+01:00');
        $second = $this->createLesson($fixture, '2027-01-15T12:00:00+01:00', '2027-01-15T13:00:00+01:00');
        $key = (string) Str::uuid7();
        $payload = ['assignments' => [
            $this->assignmentPayload($first, $vehicle['id']),
            $this->assignmentPayload($second, $vehicle['id']),
        ]];

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/calendar/driving-lessons/bulk-assign', $payload);
        $response->assertOk()->assertJsonPath('count', 2)->assertJsonCount(2, 'updated');

        $replay = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/calendar/driving-lessons/bulk-assign', $payload);
        $replay->assertOk()->assertExactJson($response->json());

        $this->assertSame(2, DB::table('training_sessions')->whereIn('id', [$first['id'], $second['id']])->where('version', 2)->count());
        $this->assertSame(2, DB::table('training_sessions')->whereIn('id', [$first['id'], $second['id']])->where('vehicle_id', $vehicle['id'])->count());
        $claims = DB::table('calendar_resource_claims')
            ->whereIn('claim_owner_id', [$first['id'], $second['id']])
            ->where('claim_owner_kind', 'training_session')
            ->get();
        $this->assertCount(6, $claims);
        $this->assertSame(2, $claims->whereNotNull('student_id')->count());
        $this->assertSame(2, $claims->whereNotNull('instructor_id')->count());
        $this->assertSame(2, $claims->where('vehicle_id', $vehicle['id'])->count());
        $this->assertSame(2, DB::table('training_sessions')->whereIn('id', [$first['id'], $second['id']])
            ->where('course_enrollment_id', $fixture['course']['id'])->count());
    }

    public function test_bulk_assignment_supports_distinct_instructors_and_vehicles_per_lesson_atomically(): void
    {
        $fixture = $this->fixture();
        $secondInstructor = app(StaffService::class)->create($fixture['actor']['session_id'], [
            'email' => 'bulk.second.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
            'first_name' => 'Jan',
            'last_name' => 'Instruktor',
            'staff_type_codes' => ['Instructor'],
            'category_ids' => [],
            'location_ids' => [],
        ], (string) Str::uuid7());
        $firstVehicle = app(VehicleService::class)->create($fixture['actor']['session_id'], [
            'registration_number' => 'KR'.substr(str_replace('-', '', (string) Str::uuid7()), -6),
            'make' => 'Toyota',
            'model' => 'Yaris',
            'category_ids' => [],
            'location_ids' => [],
        ], (string) Str::uuid7());
        $secondVehicle = app(VehicleService::class)->create($fixture['actor']['session_id'], [
            'registration_number' => 'KR'.substr(str_replace('-', '', (string) Str::uuid7()), -6),
            'make' => 'Hyundai',
            'model' => 'i20',
            'category_ids' => [],
            'location_ids' => [],
        ], (string) Str::uuid7());
        $first = $this->createLesson($fixture, '2027-01-15T10:00:00+01:00', '2027-01-15T11:00:00+01:00');
        $second = $this->createLesson($fixture, '2027-01-15T12:00:00+01:00', '2027-01-15T13:00:00+01:00');
        $assignments = [
            [
                'training_session_id' => $first['id'], 'version' => 1,
                'instructor_id' => $fixture['instructor']['id'], 'vehicle_id' => $firstVehicle['id'], 'location_id' => null,
            ],
            [
                'training_session_id' => $second['id'], 'version' => 1,
                'instructor_id' => $secondInstructor['id'], 'vehicle_id' => $secondVehicle['id'], 'location_id' => null,
            ],
        ];

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/bulk-assign', ['assignments' => $assignments]);

        $response->assertOk()->assertJsonPath('count', 2);
        $this->assertSame($fixture['instructor']['id'], DB::table('training_sessions')->where('id', $first['id'])->value('instructor_id'));
        $this->assertSame($secondInstructor['id'], DB::table('training_sessions')->where('id', $second['id'])->value('instructor_id'));
        $this->assertSame($firstVehicle['id'], DB::table('training_sessions')->where('id', $first['id'])->value('vehicle_id'));
        $this->assertSame($secondVehicle['id'], DB::table('training_sessions')->where('id', $second['id'])->value('vehicle_id'));
        $this->assertSame(2, DB::table('training_sessions')->whereIn('id', [$first['id'], $second['id']])->where('version', 2)->count());
        $claims = DB::table('calendar_resource_claims')
            ->whereIn('claim_owner_id', [$first['id'], $second['id']])
            ->where('claim_owner_kind', 'training_session')
            ->get();
        $this->assertSame(2, $claims->whereNotNull('instructor_id')->count());
        $this->assertSame(2, $claims->whereNotNull('vehicle_id')->count());
    }

    public function test_bulk_assignment_rolls_back_all_selected_lessons_when_one_version_is_stale(): void
    {
        $fixture = $this->fixture();
        $vehicle = app(VehicleService::class)->create($fixture['actor']['session_id'], [
            'registration_number' => 'KR'.substr(str_replace('-', '', (string) Str::uuid7()), -6),
            'make' => 'Toyota',
            'model' => 'Yaris',
            'category_ids' => [],
            'location_ids' => [],
        ], (string) Str::uuid7());
        $first = $this->createLesson($fixture, '2027-01-15T10:00:00+01:00', '2027-01-15T11:00:00+01:00');
        $second = $this->createLesson($fixture, '2027-01-15T12:00:00+01:00', '2027-01-15T13:00:00+01:00');
        $stale = $this->assignmentPayload($second, $vehicle['id']);
        $stale['version'] = 99;

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/bulk-assign', [
                'assignments' => [$this->assignmentPayload($first, $vehicle['id']), $stale],
            ]);

        $response->assertStatus(409);
        $this->assertSame(1, (int) DB::table('training_sessions')->where('id', $first['id'])->value('version'));
        $this->assertSame(1, (int) DB::table('training_sessions')->where('id', $second['id'])->value('version'));
        $this->assertSame(0, DB::table('training_sessions')->whereIn('id', [$first['id'], $second['id']])->whereNotNull('vehicle_id')->count());
        $this->assertSame(4, DB::table('calendar_resource_claims')->count());
    }

    public function test_bulk_reschedule_reassigns_location_for_selected_lessons_and_rebuilds_location_claims(): void
    {
        $fixture = $this->fixture();
        $location = app(LocationService::class)->create($fixture['actor']['session_id'], [
            'type_code' => 'branch',
            'name' => 'Nowa lokalizacja zbiorcza',
            'street_and_number' => 'Testowa 10',
            'postal_code' => '00-001',
            'city_reference' => 'Warszawa',
        ], (string) Str::uuid7());
        $first = $this->createLesson($fixture, '2027-01-15T10:00:00+01:00', '2027-01-15T11:00:00+01:00');
        $second = $this->createLesson($fixture, '2027-01-15T12:00:00+01:00', '2027-01-15T13:00:00+01:00');

        foreach ([$first, $second] as $lesson) {
            $preview = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
                ->postJson('/api/v1/calendar/driving-lessons/'.$lesson['id'].'/reschedule-preflight', [
                    'starts_at' => $lesson['starts_at'],
                    'ends_at' => $lesson['ends_at'],
                    'instructor_id' => $lesson['instructor_id'],
                    'vehicle_id' => null,
                    'location_id' => $location['id'],
                ]);
            $preview->assertOk()->assertJsonPath('available', true);
        }

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/bulk-reschedule', ['updates' => [
                ['training_session_id' => $first['id'], 'version' => $first['version'], 'starts_at' => $first['starts_at'], 'ends_at' => $first['ends_at'], 'instructor_id' => $first['instructor_id'], 'vehicle_id' => null, 'location_id' => $location['id']],
                ['training_session_id' => $second['id'], 'version' => $second['version'], 'starts_at' => $second['starts_at'], 'ends_at' => $second['ends_at'], 'instructor_id' => $second['instructor_id'], 'vehicle_id' => null, 'location_id' => $location['id']],
            ]]);

        $response->assertOk()->assertJsonPath('count', 2);
        $this->assertSame(2, DB::table('training_sessions')->whereIn('id', [$first['id'], $second['id']])->where('location_id', $location['id'])->count());
        $claims = DB::table('calendar_resource_claims')
            ->whereIn('claim_owner_id', [$first['id'], $second['id']])
            ->where('claim_owner_kind', 'training_session')
            ->where('location_id', $location['id'])
            ->get();
        $this->assertCount(2, $claims);
        $this->assertSame(2, DB::table('training_sessions')->whereIn('id', [$first['id'], $second['id']])->where('version', 2)->count());
    }

    public function test_bulk_reschedule_requires_at_least_two_distinct_lessons_and_an_idempotency_key(): void
    {
        $fixture = $this->fixture();
        $lesson = $this->createLesson($fixture, '2027-01-15T10:00:00+01:00', '2027-01-15T11:00:00+01:00');
        $second = $this->createLesson($fixture, '2027-01-15T12:00:00+01:00', '2027-01-15T13:00:00+01:00');
        $payload = ['updates' => [$this->updatePayload($lesson, '2027-01-16T10:00:00+01:00', '2027-01-16T11:00:00+01:00')]];

        $tooSmall = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->postJson('/api/v1/calendar/driving-lessons/bulk-reschedule', $payload);
        $tooSmall->assertUnprocessable();

        $missingKey = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->postJson('/api/v1/calendar/driving-lessons/bulk-reschedule', [
                'updates' => [
                    $this->updatePayload($lesson, '2027-01-16T10:00:00+01:00', '2027-01-16T11:00:00+01:00'),
                    $this->updatePayload($second, '2027-01-17T12:00:00+01:00', '2027-01-17T13:00:00+01:00'),
                ],
            ]);
        $missingKey->assertUnprocessable();
        $this->assertSame(2, DB::table('training_sessions')->count());
        $this->assertSame(1, (int) DB::table('training_sessions')->where('id', $lesson['id'])->value('version'));
        $this->assertSame(1, (int) DB::table('training_sessions')->where('id', $second['id'])->value('version'));
    }

    public function test_bulk_resource_reassignment_preflight_allows_operator_to_skip_conflict_and_save_clear_lesson(): void
    {
        $fixture = $this->fixture();
        $replacement = app(StaffService::class)->create($fixture['actor']['session_id'], [
            'email' => 'reassign.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
            'first_name' => 'Nowy',
            'last_name' => 'Instruktor',
            'staff_type_codes' => ['Instructor'],
            'category_ids' => [],
            'location_ids' => [],
        ], (string) Str::uuid7());
        $clear = $this->createLesson($fixture, '2027-01-15T10:00:00+01:00', '2027-01-15T11:00:00+01:00');
        $conflicted = $this->createLesson($fixture, '2027-01-15T12:00:00+01:00', '2027-01-15T13:00:00+01:00');
        $clearSecond = $this->createLesson($fixture, '2027-01-15T14:00:00+01:00', '2027-01-15T15:00:00+01:00');
        $blockerStudent = app(StudentService::class)->create($fixture['actor']['session_id'], [
            'first_name' => 'Inny',
            'last_name' => 'Kursant',
            'pesel' => '03012112347',
            'no_pesel' => false,
        ], (string) Str::uuid7());
        $blockerCourse = app(CourseEnrollmentService::class)->create($fixture['actor']['session_id'], $blockerStudent['id'], [
            'training_type' => 'basic',
            'driving_category_code' => 'B',
            'pkk_number' => 'PKK-'.str_replace('-', '', (string) Str::uuid7()),
            'started_at' => '2026-09-11T08:00:00+02:00',
            'declared_theory_minutes' => 0,
            'declared_practical_minutes' => 0,
            'recognized_external_theory_minutes' => 0,
            'recognized_external_practical_minutes' => 0,
            'lead_instructor_id' => $fixture['instructor']['id'],
            'location_id' => null,
        ], (string) Str::uuid7());
        app(CalendarDrivingLessonService::class)->create($fixture['actor']['session_id'], [
            'course_enrollment_id' => $blockerCourse['id'],
            'starts_at' => '2027-01-15T12:00:00+01:00',
            'ends_at' => '2027-01-15T13:00:00+01:00',
            'instructor_id' => $replacement['id'],
        ], (string) Str::uuid7());

        $preview = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->postJson('/api/v1/calendar/driving-lessons/'.$clear['id'].'/reschedule-preflight', [
                'starts_at' => $clear['starts_at'],
                'ends_at' => $clear['ends_at'],
                'instructor_id' => $replacement['id'],
                'vehicle_id' => null,
                'location_id' => null,
            ]);
        $preview->assertOk()->assertJsonPath('available', true);

        $conflictPreview = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->postJson('/api/v1/calendar/driving-lessons/'.$conflicted['id'].'/reschedule-preflight', [
                'starts_at' => $conflicted['starts_at'],
                'ends_at' => $conflicted['ends_at'],
                'instructor_id' => $replacement['id'],
                'vehicle_id' => null,
                'location_id' => null,
            ]);
        $conflictPreview->assertOk()->assertJsonPath('available', false)
            ->assertJsonFragment(['resource' => 'instructor']);

        $saved = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/bulk-reschedule', ['updates' => [
                ['training_session_id' => $clear['id'], 'version' => $clear['version'], 'starts_at' => $clear['starts_at'], 'ends_at' => $clear['ends_at'], 'instructor_id' => $replacement['id'], 'vehicle_id' => null, 'location_id' => null],
                ['training_session_id' => $clearSecond['id'], 'version' => $clearSecond['version'], 'starts_at' => $clearSecond['starts_at'], 'ends_at' => $clearSecond['ends_at'], 'instructor_id' => $replacement['id'], 'vehicle_id' => null, 'location_id' => null],
            ]]);
        $saved->assertOk()->assertJsonPath('count', 2);
        $this->assertSame($replacement['id'], DB::table('training_sessions')->where('id', $clear['id'])->value('instructor_id'));
        $this->assertSame($replacement['id'], DB::table('training_sessions')->where('id', $clearSecond['id'])->value('instructor_id'));
        $this->assertSame($fixture['instructor']['id'], DB::table('training_sessions')->where('id', $conflicted['id'])->value('instructor_id'));
    }

    /** @return array<string,mixed> */
    private function fixture(): array
    {
        $actor = FoundationSchema::actor();
        foreach ([
            'calendar.view', 'calendar.manage.organization',
            'students.view', 'students.create', 'courses.view', 'courses.create',
            'training_sessions.view', 'training_sessions.create', 'training_sessions.edit', 'vehicles.create', 'locations.create',
        ] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $instructor = app(StaffService::class)->create($actor['session_id'], [
            'email' => 'bulk.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
            'first_name' => 'Anna',
            'last_name' => 'Instruktorka',
            'staff_type_codes' => ['Instructor'],
            'category_ids' => [],
            'location_ids' => [],
        ], (string) Str::uuid7());
        $student = app(StudentService::class)->create($actor['session_id'], [
            'first_name' => 'Marek',
            'last_name' => 'Kursant',
            'pesel' => '02070803628',
            'no_pesel' => false,
        ], (string) Str::uuid7());
        $course = app(CourseEnrollmentService::class)->create($actor['session_id'], $student['id'], [
            'training_type' => 'basic',
            'driving_category_code' => 'B',
            'pkk_number' => 'PKK-'.str_replace('-', '', (string) Str::uuid7()),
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

    /**
     * @param  array<string,mixed>  $fixture
     * @return array<string,mixed>
     */
    private function createLesson(array $fixture, string $startsAt, string $endsAt): array
    {
        return app(CalendarDrivingLessonService::class)->create($fixture['actor']['session_id'], [
            'course_enrollment_id' => $fixture['course']['id'],
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'instructor_id' => $fixture['instructor']['id'],
            'name' => 'Jazda do przeplanowania',
        ], (string) Str::uuid7());
    }

    /** @param array<string,mixed> $lesson @return array<string,mixed> */
    private function assignmentPayload(array $lesson, string $vehicleId): array
    {
        return [
            'training_session_id' => $lesson['id'],
            'version' => $lesson['version'],
            'instructor_id' => $lesson['instructor_id'],
            'vehicle_id' => $vehicleId,
            'location_id' => $lesson['location_id'],
        ];
    }

    /**
     * @param  array<string,mixed>  $lesson
     * @return array<string,mixed>
     */
    private function updatePayload(array $lesson, string $startsAt, string $endsAt): array
    {
        return [
            'training_session_id' => $lesson['id'],
            'version' => $lesson['version'],
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'instructor_id' => $lesson['instructor_id'],
            'vehicle_id' => $lesson['vehicle_id'],
            'location_id' => $lesson['location_id'],
        ];
    }
}
