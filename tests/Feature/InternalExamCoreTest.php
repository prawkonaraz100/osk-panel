<?php

namespace Tests\Feature;

use App\Mail\InternalExamAccessLinkMail;
use App\Modules\CalendarTraining\TrainingSessionService;
use App\Modules\FormalDocuments\FormalTrainingDocumentService;
use App\Modules\InternalExams\ExamStationCredentialService;
use App\Modules\InternalExams\InternalExamAnswerSheetService;
use App\Modules\InternalExams\InternalExamService;
use App\Modules\InternalExams\InternalExamTokenService;
use App\Modules\LearningAccess\LearningAccountService;
use App\Modules\OwnerCockpit\OwnerCockpitService;
use App\Modules\ResourcesCore\ResourceDomainException;
use App\Modules\ResourcesCore\ResourceIdempotency;
use App\Modules\ResourcesCore\StaffService;
use App\Modules\StudentFinance\StudentFinanceService;
use App\Modules\StudentsCourses\CourseEnrollmentService;
use App\Modules\StudentsCourses\StudentService;
use App\Modules\StudentsCourses\TrainingRequirementService;
use Carbon\CarbonImmutable;
use Database\Seeders\FormalTrainingDocumentTemplateSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class InternalExamCoreTest extends TestCase
{
    /** @var array<string,string> */
    private array $stationCredentialSecrets = [];

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('internal_exams.station_heartbeat_fresh_seconds', 120);
        config()->set('internal_exams.execution_token_ttl_minutes', 60);
        config()->set('internal_exams.result_token_ttl_minutes', 1440);
        config()->set('internal_exams.remote_access_ttl_minutes', 120);
        config()->set('internal_exams.remote_public_base_url', 'https://learn.example.test/internal-exam');
        config()->set('internal_exams.token_verifier_key_v1', str_repeat('t', 32));
        config()->set('internal_exams.station_verifier_key_v1', str_repeat('s', 32));
        $this->stationCredentialSecrets = [];
        FoundationSchema::reset();
    }

    public function test_inventory_and_capability_reads_use_ledger_and_current_capability_authority(): void
    {
        $actor = $this->examActor();
        $course = $this->course($actor);
        $fixtures = $this->examFixtures($actor, $course);
        $service = app(InternalExamService::class);

        $attempt = $service->createAttempt(
            $actor['session_id'],
            $course['id'],
            'theory',
            'pl',
            (string) Str::uuid7(),
        );
        $this->assertSame(
            'reserved',
            DB::table('internal_exam_inventory_entries')->where('id', $fixtures['inventory_id'])->value('current_state'),
        );

        $adjustmentId = (string) Str::uuid7();
        $adjustmentInventoryId = (string) Str::uuid7();
        $now = now();
        DB::table('internal_exam_inventory_adjustments')->insert([
            'id' => $adjustmentId,
            'organization_id' => $actor['organization_id'],
            'delta' => 1,
            'reason' => 'synthetic technical compensation',
            'related_attempt_id' => null,
            'created_by_user_id' => $actor['user_id'],
            'created_at' => $now,
        ]);
        DB::table('internal_exam_inventory_entries')->insert([
            'id' => $adjustmentInventoryId,
            'organization_id' => $actor['organization_id'],
            'source_type' => 'adjustment',
            'source_order_item_id' => null,
            'source_adjustment_id' => $adjustmentId,
            'current_state' => 'available',
            'created_at' => $now,
        ]);
        DB::table('internal_exam_inventory_ledger_entries')->insert([
            'id' => (string) Str::uuid7(),
            'organization_id' => $actor['organization_id'],
            'internal_exam_inventory_entry_id' => $adjustmentInventoryId,
            'internal_exam_reservation_id' => null,
            'internal_exam_attempt_id' => null,
            'internal_exam_inventory_adjustment_id' => $adjustmentId,
            'event_sequence' => 1,
            'event_type' => 'unit_adjustment_granted',
            'available_delta' => 1,
            'actor_user_id' => $actor['user_id'],
            'reason' => 'synthetic technical compensation',
            'occurred_at' => $now,
            'created_at' => $now,
        ]);

        $inventory = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/internal-exam/inventory');
        $inventory->assertOk()
            ->assertJsonPath('summary.available_total', 1)
            ->assertJsonPath('summary.available_by_source_type.free', 0)
            ->assertJsonPath('summary.available_by_source_type.paid', 0)
            ->assertJsonPath('summary.available_by_source_type.adjustment', 1)
            ->assertJsonPath('summary.reserved_total', 1)
            ->assertJsonPath('summary.consumed_total', 0)
            ->assertJsonPath('summary.adjusted_out_total', 0)
            ->assertJsonCount(2, 'entries');

        $entryById = collect($inventory->json('entries'))->keyBy('id');
        $this->assertSame('free', $entryById[$fixtures['inventory_id']]['source_type']);
        $this->assertSame('reserved', $entryById[$fixtures['inventory_id']]['status']);
        $this->assertSame('adjustment', $entryById[$adjustmentInventoryId]['source_type']);
        $this->assertSame('available', $entryById[$adjustmentInventoryId]['status']);

        $capability = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/internal-exam/capabilities?category=B&part=theory');
        $capability->assertOk()
            ->assertJsonPath('category_code', 'B')
            ->assertJsonPath('exam_part', 'theory')
            ->assertJsonPath('languages.0', 'pl')
            ->assertJsonCount(1, 'languages');

        $categoryId = (string) DB::table('driving_categories')->where('code', 'B')->value('id');
        DB::table('internal_exam_capabilities')->insert([
            'id' => (string) Str::uuid7(),
            'driving_category_id' => $categoryId,
            'exam_part' => 'practical',
            'language_code' => 'pl',
            'enabled_at' => $now->copy()->subMinute(),
            'disabled_at' => $now,
            'source_reference' => 'disabled-test-history',
            'created_at' => $now->copy()->subMinute(),
        ]);

        $practical = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/internal-exam/capabilities?category=B&part=practical');
        $practical->assertOk()
            ->assertJsonPath('category_code', 'B')
            ->assertJsonPath('exam_part', 'practical')
            ->assertJsonCount(0, 'languages');

        DB::table('internal_exam_inventory_entries')
            ->where('id', $adjustmentInventoryId)
            ->update(['current_state' => 'consumed']);

        $drift = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/internal-exam/inventory');
        $drift->assertStatus(409)
            ->assertJsonPath('error.code', 'RESOURCE_VERSION_CONFLICT');

        DB::table('internal_exam_inventory_entries')
            ->where('id', $adjustmentInventoryId)
            ->update(['current_state' => 'available']);

        $unknownCategory = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/internal-exam/capabilities?category=ZZ&part=theory');
        $unknownCategory->assertNotFound()
            ->assertJsonPath('error.code', 'RESOURCE_NOT_FOUND');

        $this->assertSame(
            1,
            DB::table('internal_exam_reservations')
                ->where('internal_exam_attempt_id', $attempt['id'])
                ->where('status', 'reserved')
                ->count(),
        );
    }

    public function test_management_projection_uses_course_sequence_filters_statistics_and_history_order(): void
    {
        $actor = $this->examActor();
        $course = $this->course($actor);
        $this->examFixtures($actor, $course);
        $station = $this->station($actor);
        $service = app(InternalExamService::class);

        FoundationSchema::grant($actor['membership_id'], 'student_access.create', ['organization']);
        app(LearningAccountService::class)->create(
            $actor['session_id'],
            (string) $course['student_id'],
            [
                'login_identifier' => 'anna.exam.login',
                'language_code' => 'pl',
                'initial_password' => null,
            ],
            (string) Str::uuid7(),
        );

        DB::table('training_requirement_profiles')
            ->where('organization_id', $actor['organization_id'])
            ->where('course_enrollment_id', $course['id'])
            ->whereNull('superseded_at')
            ->update([
                'internal_theory_exam_required' => true,
                'internal_practical_exam_required' => true,
            ]);

        $unassigned = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/internal-exam/subjects?q=anna.exam.login&category%5B0%5D=B&status%5B0%5D=not_assigned');
        $unassigned->assertOk();
        $this->assertSame(2, $unassigned->json('meta.total'));
        $this->assertSame(2, $unassigned->json('meta.statistics.subject_count'));
        $this->assertSame(0, $unassigned->json('meta.statistics.exam_count'));
        $this->assertNull($unassigned->json('meta.statistics.pass_rate'));

        $exactStudent = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/internal-exam/subjects?student_id='.$course['student_id'].'&sort=latest_exam_at&direction=desc');
        $exactStudent->assertOk()->assertJsonPath('meta.total', 2);
        $this->assertSame(
            [$course['student_id']],
            array_values(array_unique(array_column($exactStudent->json('data'), 'student_id'))),
        );

        $unknownStudent = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/internal-exam/subjects?student_id='.(string) Str::uuid7());
        $unknownStudent->assertOk()->assertJsonPath('meta.total', 0);

        $invalidStudent = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/internal-exam/subjects?student_id=not-a-uuid');
        $invalidStudent->assertStatus(422);

        $peselSearch = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/internal-exam/subjects?q=02070803628');
        $peselSearch->assertOk()->assertJsonPath('meta.total', 0);

        $first = $service->createAttempt(
            $actor['session_id'],
            $course['id'],
            'theory',
            'pl',
            (string) Str::uuid7(),
        );
        $firstAccess = $service->createAccess(
            $actor['session_id'],
            $first['id'],
            'assigned_exam_station',
            $station,
            null,
            null,
            (string) Str::uuid7(),
        );
        $service->startLocal(
            $actor['session_id'],
            $firstAccess['id'],
            $this->stationCredential($station),
            (string) Str::uuid7(),
        );
        $firstResult = $service->submitAsStaff(
            $actor['session_id'],
            $first['id'],
            [
                ['ordinal' => 1, 'answer' => 'B'],
                ['ordinal' => 2, 'answer' => false],
            ],
            (string) Str::uuid7(),
        );
        $this->assertFalse($firstResult['passed']);

        $this->grantInventory($actor);
        $second = $service->createAttempt(
            $actor['session_id'],
            $course['id'],
            'theory',
            'pl',
            (string) Str::uuid7(),
        );
        $secondAccess = $service->createAccess(
            $actor['session_id'],
            $second['id'],
            'assigned_exam_station',
            $station,
            null,
            null,
            (string) Str::uuid7(),
        );
        $service->startLocal(
            $actor['session_id'],
            $secondAccess['id'],
            $this->stationCredential($station),
            (string) Str::uuid7(),
        );
        $secondResult = $service->submitAsStaff(
            $actor['session_id'],
            $second['id'],
            [
                ['ordinal' => 1, 'answer' => 'A'],
                ['ordinal' => 2, 'answer' => true],
            ],
            (string) Str::uuid7(),
        );
        $this->assertTrue($secondResult['passed']);

        $this->examFixtures($actor, $course, 'practical');
        $practicalFirst = $service->createAttempt($actor['session_id'], $course['id'], 'practical', 'pl', (string) Str::uuid7());
        $practicalAccess = $service->createAccess($actor['session_id'], $practicalFirst['id'], 'assigned_exam_station', $station, null, null, (string) Str::uuid7());
        $service->startLocal($actor['session_id'], $practicalAccess['id'], $this->stationCredential($station), (string) Str::uuid7());
        $practicalFail = $service->submitAsStaff($actor['session_id'], $practicalFirst['id'], [
            ['ordinal' => 1, 'answer' => 'B'], ['ordinal' => 2, 'answer' => false],
        ], (string) Str::uuid7());
        $this->assertFalse($practicalFail['passed']);
        $this->assertSame('failed', DB::table('internal_exam_attempts')->where('id', $practicalFirst['id'])->value('status'));

        $updatedProfiles = DB::table('training_requirement_profiles')
            ->where('organization_id', $actor['organization_id'])
            ->where('course_enrollment_id', $course['id'])
            ->where('requirements_revision', DB::table('course_enrollments')->where('id', $course['id'])->value('requirements_revision'))
            ->whereNull('superseded_at')
            ->update([
                'theory_training_required' => false,
                'minimum_theory_minutes' => 0,
                'internal_theory_exam_required' => true,
                'practical_training_required' => false,
                'minimum_practical_minutes' => 0,
                'internal_practical_exam_required' => true,
            ]);
        $this->assertSame(1, $updatedProfiles);
        $currentProfile = app(TrainingRequirementService::class)->current($actor['organization_id'], $course['id']);
        $this->assertFalse($currentProfile['theory_training_required']);
        $this->assertSame(0, $currentProfile['minimum_theory_minutes']);
        $this->assertTrue($currentProfile['internal_theory_exam_required']);
        $this->assertFalse($currentProfile['practical_training_required']);
        $this->assertSame(0, $currentProfile['minimum_practical_minutes']);
        $this->assertTrue($currentProfile['internal_practical_exam_required']);

        $courseState = DB::table('course_enrollments')->where('id', $course['id'])->first();
        try {
            app(CourseEnrollmentService::class)->changeStage(
                $actor['session_id'], $course['id'], 'training_completed', 'egzaminy wymagane', (string) Str::uuid7(),
                '"v'.(int) $courseState->version.'"',
            );
            $this->fail('Course completion must remain blocked while the practical internal exam is not passed.');
        } catch (ResourceDomainException $exception) {
            $this->assertSame(409, $exception->httpStatus);
            $this->assertStringContainsString('passed practical internal exam', $exception->getMessage());
        }

        $this->grantInventory($actor);
        $practicalRetry = $service->createAttempt($actor['session_id'], $course['id'], 'practical', 'pl', (string) Str::uuid7());
        $practicalRetryAccess = $service->createAccess($actor['session_id'], $practicalRetry['id'], 'assigned_exam_station', $station, null, null, (string) Str::uuid7());
        $service->startLocal($actor['session_id'], $practicalRetryAccess['id'], $this->stationCredential($station), (string) Str::uuid7());
        $practicalPass = $service->submitAsStaff($actor['session_id'], $practicalRetry['id'], [
            ['ordinal' => 1, 'answer' => 'A'], ['ordinal' => 2, 'answer' => true],
        ], (string) Str::uuid7());
        $this->assertTrue($practicalPass['passed']);
        $this->assertSame('passed', DB::table('internal_exam_attempts')->where('id', $practicalRetry['id'])->value('status'));

        $persistedHistory = app(InternalExamService::class)->attemptsForCourse($actor['session_id'], $course['id']);
        $this->assertSame(
            [$practicalRetry['id'], $practicalFirst['id'], $second['id'], $first['id']],
            array_column($persistedHistory, 'id'),
        );
        $this->assertSame(['passed', 'failed', 'passed', 'failed'], array_column($persistedHistory, 'status'));
        $this->assertSame(['practical', 'practical', 'theory', 'theory'], array_column($persistedHistory, 'exam_part'));

        $refreshedHistory = app(InternalExamService::class)->attemptsForCourse($actor['session_id'], $course['id']);
        $this->assertSame(array_column($persistedHistory, 'id'), array_column($refreshedHistory, 'id'));

        $sameCreatedAt = CarbonImmutable::parse('2026-09-11T10:00:00+02:00');
        DB::table('internal_exam_attempts')
            ->whereIn('id', [$first['id'], $second['id']])
            ->update(['created_at' => $sameCreatedAt]);

        $management = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/internal-exam/subjects?q=anna.exam.login&sort=latest_exam_at&direction=asc');
        $management->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.statistics.exam_count', 4)
            ->assertJsonPath('meta.statistics.passed_count', 2)
            ->assertJsonPath('meta.statistics.failed_count', 2)
            ->assertJsonPath('meta.statistics.valid_conducted_count', 4)
            ->assertJsonPath('meta.statistics.pass_rate', 0.5);

        $theory = collect($management->json('data'))->firstWhere('exam_part', 'theory');
        $this->assertIsArray($theory);
        $this->assertSame($second['id'], $theory['latest_attempt_id']);
        $this->assertSame(2, $theory['latest_attempt_sequence']);
        $this->assertSame('passed', $theory['latest_attempt_status']);
        $this->assertSame('passed', $theory['status']);
        $this->assertSame(2, $theory['exam_count']);
        $this->assertSame(1, $theory['passed_count']);
        $this->assertSame(1, $theory['failed_count']);
        $this->assertSame(0.5, $theory['pass_rate']);

        $passedOnly = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/internal-exam/subjects?q=anna.exam.login&status%5B0%5D=passed');
        $passedOnly->assertOk()->assertJsonPath('meta.total', 2);
        $this->assertEqualsCanonicalizing(['theory', 'practical'], array_column($passedOnly->json('data'), 'exam_part'));

        $hideFinished = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/internal-exam/subjects?q=anna.exam.login&hide_finished=true');
        $hideFinished->assertOk()->assertJsonPath('meta.total', 0);
        $this->assertSame([], $hideFinished->json('data'));

        $history = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson("/api/v1/course-enrollments/{$course['id']}/internal-exam-attempts");
        $history->assertOk();
        $this->assertSame([4, 3, 2, 1], array_column($history->json(), 'course_attempt_sequence'));
        $this->assertSame([$practicalRetry['id'], $practicalFirst['id'], $second['id'], $first['id']], array_column($history->json(), 'id'));
    }

    public function test_attempt_creation_reserves_exactly_one_consistent_inventory_unit_atomically(): void
    {
        $actor = $this->examActor();
        $course = $this->course($actor);
        $fixtures = $this->examFixtures($actor, $course);

        $attempt = app(InternalExamService::class)->createAttempt(
            $actor['session_id'], $course['id'], 'theory', 'pl', (string) Str::uuid7(),
        );

        $this->assertSame('created', $attempt['status']);
        $this->assertSame(1, $attempt['version']);
        $reservation = DB::table('internal_exam_reservations')->where('internal_exam_attempt_id', $attempt['id'])->firstOrFail();
        $this->assertSame('reserved', $reservation->status);
        $this->assertSame('reserved', DB::table('internal_exam_inventory_entries')->where('id', $fixtures['inventory_id'])->value('current_state'));
        $this->assertSame(
            ['unit_granted', 'unit_reserved'],
            DB::table('internal_exam_inventory_ledger_entries')
                ->where('internal_exam_inventory_entry_id', $fixtures['inventory_id'])
                ->orderBy('event_sequence')
                ->pluck('event_type')
                ->all(),
        );
        $this->assertSame(1, DB::table('internal_exam_attempt_lifecycle_events')->where('internal_exam_attempt_id', $attempt['id'])->count());
        $this->assertNull(DB::table('internal_exam_attempts')->where('id', $attempt['id'])->value('internal_exam_definition_id'));
    }

    public function test_candidate_snapshot_patch_is_prestart_versioned_and_optimistically_concurrent(): void
    {
        $actor = $this->examActor();
        $course = $this->course($actor);
        $this->examFixtures($actor, $course);
        $service = app(InternalExamService::class);

        $attempt = $service->createAttempt(
            $actor['session_id'],
            $course['id'],
            'theory',
            'pl',
            (string) Str::uuid7(),
        );
        $attemptId = (string) $attempt['id'];

        $loaded = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson("/api/v1/internal-exam-attempts/{$attemptId}");
        $loaded->assertOk()
            ->assertHeader('ETag', '"v1"')
            ->assertJsonPath('version', 1)
            ->assertJsonPath('candidate_snapshot.first_name', 'Anna')
            ->assertJsonPath('course_enrollment_id', $course['id'])
            ->assertJsonPath('driving_category_code', 'B')
            ->assertJsonPath('language_code', 'pl');

        $missingVersion = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->patchJson("/api/v1/internal-exam-attempts/{$attemptId}", [
                'candidate_snapshot' => ['first_name' => 'Anna Maria'],
            ]);
        $missingVersion
            ->assertStatus(428)
            ->assertJsonPath('error.code', 'PRECONDITION_REQUIRED');

        $updated = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('If-Match', '"v1"')
            ->patchJson("/api/v1/internal-exam-attempts/{$attemptId}", [
                'candidate_snapshot' => [
                    'first_name' => 'Anna Maria',
                    'contact_email' => 'Anna.Edit@example.com',
                ],
            ]);
        $updated->assertOk()
            ->assertHeader('ETag', '"v2"')
            ->assertJsonPath('version', 2)
            ->assertJsonPath('candidate_snapshot.first_name', 'Anna Maria')
            ->assertJsonPath('candidate_snapshot.contact_email', 'anna.edit@example.com')
            ->assertJsonPath('course_enrollment_id', $course['id'])
            ->assertJsonPath('driving_category_code', 'B')
            ->assertJsonPath('language_code', 'pl');

        $event = DB::table('internal_exam_attempt_lifecycle_events')
            ->where('internal_exam_attempt_id', $attemptId)
            ->where('event_type', 'candidate_snapshot_updated')
            ->firstOrFail();
        $this->assertSame('created', $event->from_status);
        $this->assertSame('created', $event->to_status);
        $this->assertSame(1, (int) $event->version_before);
        $this->assertSame(2, (int) $event->version_after);
        $this->assertSame($actor['user_id'], (string) $event->actor_user_id);
        $this->assertNull($event->reason);
        $eventColumns = array_keys((array) $event);
        $this->assertNotContains('candidate_snapshot', $eventColumns);
        $this->assertNotContains('pesel', $eventColumns);
        $this->assertNotContains('pkk_number', $eventColumns);

        $stale = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('If-Match', '"v1"')
            ->patchJson("/api/v1/internal-exam-attempts/{$attemptId}", [
                'candidate_snapshot' => ['last_name' => 'Stale'],
            ]);
        $stale
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'RESOURCE_VERSION_CONFLICT');

        $immutableField = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('If-Match', '"v2"')
            ->patchJson("/api/v1/internal-exam-attempts/{$attemptId}", [
                'candidate_snapshot' => ['language_code' => 'de'],
            ]);
        $immutableField->assertStatus(422);

        $noOp = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('If-Match', '"v2"')
            ->patchJson("/api/v1/internal-exam-attempts/{$attemptId}", [
                'candidate_snapshot' => ['first_name' => 'Anna Maria'],
            ]);
        $noOp->assertOk()
            ->assertHeader('ETag', '"v2"')
            ->assertJsonPath('version', 2);
        $this->assertSame(
            1,
            DB::table('internal_exam_attempt_lifecycle_events')
                ->where('internal_exam_attempt_id', $attemptId)
                ->where('event_type', 'candidate_snapshot_updated')
                ->count(),
        );

        $stationId = $this->station($actor);
        $access = $service->createAccess(
            $actor['session_id'],
            $attemptId,
            'assigned_exam_station',
            $stationId,
            null,
            null,
            (string) Str::uuid7(),
        );
        $service->startLocal(
            $actor['session_id'],
            (string) $access['id'],
            $this->stationCredential($stationId),
            (string) Str::uuid7(),
        );

        $started = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson("/api/v1/internal-exam-attempts/{$attemptId}");
        $started->assertOk();
        $currentTag = $started->headers->get('ETag');
        $this->assertIsString($currentTag);
        $this->assertSame('in_progress', $started->json('status'));

        $afterStart = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('If-Match', $currentTag)
            ->patchJson("/api/v1/internal-exam-attempts/{$attemptId}", [
                'candidate_snapshot' => ['first_name' => 'Too Late'],
            ]);
        $afterStart
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'RESOURCE_VERSION_CONFLICT');

        $final = $service->attemptGet($actor['session_id'], $attemptId);
        $this->assertSame('Anna Maria', $final['candidate_snapshot']['first_name']);
        $this->assertSame($course['id'], $final['course_enrollment_id']);
        $this->assertSame('B', $final['driving_category_code']);
        $this->assertSame('pl', $final['language_code']);
        $this->assertSame(
            1,
            DB::table('internal_exam_attempt_lifecycle_events')
                ->where('internal_exam_attempt_id', $attemptId)
                ->where('event_type', 'candidate_snapshot_updated')
                ->count(),
        );
    }

    public function test_attempt_creation_without_available_inventory_rolls_back_without_orphan_attempt(): void
    {
        $actor = $this->examActor();
        $course = $this->course($actor);
        $this->capabilityAndDefinition($course);

        $exception = $this->captureDomainException(fn () => app(InternalExamService::class)->createAttempt(
            $actor['session_id'], $course['id'], 'theory', 'pl', (string) Str::uuid7(),
        ));

        $this->assertSame('RESOURCE_VERSION_CONFLICT', $exception->machineCode);
        $this->assertDatabaseCount('internal_exam_attempts', 0);
        $this->assertDatabaseCount('internal_exam_reservations', 0);
    }

    public function test_prestart_revoke_releases_same_unit_and_next_attempt_can_reserve_it_again(): void
    {
        $actor = $this->examActor();
        $course = $this->course($actor);
        $fixtures = $this->examFixtures($actor, $course);
        $station = $this->station($actor);
        $service = app(InternalExamService::class);

        $attempt = $service->createAttempt($actor['session_id'], $course['id'], 'theory', 'pl', (string) Str::uuid7());
        $access = $service->createAccess(
            $actor['session_id'], $attempt['id'], 'assigned_exam_station', $station, null, null, (string) Str::uuid7(),
        );
        $revoked = $service->revokePrestart(
            $actor['session_id'], $access['id'], 'candidate unavailable', (string) Str::uuid7(),
        );

        $this->assertSame('revoked', $revoked['status']);
        $this->assertSame('created', DB::table('internal_exam_attempts')->where('id', $attempt['id'])->value('status'));
        $this->assertSame('released', DB::table('internal_exam_reservations')->where('internal_exam_attempt_id', $attempt['id'])->value('status'));
        $this->assertSame('available', DB::table('internal_exam_inventory_entries')->where('id', $fixtures['inventory_id'])->value('current_state'));

        $second = $service->createAttempt($actor['session_id'], $course['id'], 'theory', 'pl', (string) Str::uuid7());
        $this->assertNotSame($attempt['id'], $second['id']);
        $this->assertSame(
            $fixtures['inventory_id'],
            DB::table('internal_exam_reservations')->where('internal_exam_attempt_id', $second['id'])->value('internal_exam_inventory_entry_id'),
        );
        $this->assertSame(
            ['unit_granted', 'unit_reserved', 'unit_released', 'unit_reserved'],
            DB::table('internal_exam_inventory_ledger_entries')
                ->where('internal_exam_inventory_entry_id', $fixtures['inventory_id'])
                ->orderBy('event_sequence')
                ->pluck('event_type')
                ->all(),
        );
    }

    public function test_local_start_consumes_once_and_freezes_definition_and_question_evidence(): void
    {
        $actor = $this->examActor();
        $course = $this->course($actor);
        $fixtures = $this->examFixtures($actor, $course);
        $station = $this->station($actor);
        $service = app(InternalExamService::class);

        $attempt = $service->createAttempt($actor['session_id'], $course['id'], 'theory', 'pl', (string) Str::uuid7());
        $access = $service->createAccess(
            $actor['session_id'], $attempt['id'], 'assigned_exam_station', $station, null, null, (string) Str::uuid7(),
        );
        $started = $service->startLocal($actor['session_id'], $access['id'], $this->stationCredential($station), (string) Str::uuid7());

        $this->assertSame('in_progress', $started['status']);
        $this->assertSame(2, $started['version']);
        $this->assertSame('consumed', DB::table('internal_exam_inventory_entries')->where('id', $fixtures['inventory_id'])->value('current_state'));
        $this->assertSame('consumed', DB::table('internal_exam_reservations')->where('internal_exam_attempt_id', $attempt['id'])->value('status'));
        $this->assertSame(2, DB::table('internal_exam_attempt_questions')->where('internal_exam_attempt_id', $attempt['id'])->count());
        $this->assertNotNull(DB::table('internal_exam_attempts')->where('id', $attempt['id'])->value('question_set_hash'));
        $this->assertSame(1, DB::table('internal_exam_station_sessions')->where('internal_exam_attempt_id', $attempt['id'])->whereNull('ended_at')->count());
        $this->assertSame(
            1,
            DB::table('internal_exam_inventory_ledger_entries')
                ->where('internal_exam_attempt_id', $attempt['id'])
                ->where('event_type', 'unit_consumed')
                ->count(),
        );

        $retry = $this->captureDomainException(fn () => $service->startLocal(
            $actor['session_id'], $access['id'], $this->stationCredential($station), (string) Str::uuid7(),
        ));
        $this->assertSame('RESOURCE_VERSION_CONFLICT', $retry->machineCode);
        $this->assertSame(
            1,
            DB::table('internal_exam_inventory_ledger_entries')
                ->where('internal_exam_attempt_id', $attempt['id'])
                ->where('event_type', 'unit_consumed')
                ->count(),
        );
    }

    public function test_station_failover_preserves_access_binding_and_does_not_consume_inventory_again(): void
    {
        $actor = $this->examActor();
        $course = $this->course($actor);
        $this->examFixtures($actor, $course);
        $stationA = $this->station($actor);
        $stationB = $this->station($actor);
        $service = app(InternalExamService::class);

        $attempt = $service->createAttempt($actor['session_id'], $course['id'], 'theory', 'pl', (string) Str::uuid7());
        $access = $service->createAccess(
            $actor['session_id'], $attempt['id'], 'assigned_exam_station', $stationA, null, null, (string) Str::uuid7(),
        );
        $service->startLocal($actor['session_id'], $access['id'], $this->stationCredential($stationA), (string) Str::uuid7());
        $beforeConsumed = DB::table('internal_exam_inventory_ledger_entries')
            ->where('internal_exam_attempt_id', $attempt['id'])
            ->where('event_type', 'unit_consumed')
            ->count();

        $transfer = $service->transferStation(
            $actor['session_id'],
            $attempt['id'],
            $this->stationCredential($stationB),
            'workstation failure',
            (string) Str::uuid7(),
        );

        $this->assertSame(2, $transfer['session_sequence']);
        $this->assertSame($stationB, $transfer['exam_station_id']);
        $this->assertSame($stationA, DB::table('internal_exam_accesses')->where('id', $access['id'])->value('station_id'));
        $this->assertSame('transferred', DB::table('internal_exam_station_sessions')->where('session_sequence', 1)->value('end_reason'));
        $this->assertSame($stationB, DB::table('internal_exam_station_sessions')->where('session_sequence', 2)->whereNull('ended_at')->value('exam_station_id'));
        $this->assertSame(
            $beforeConsumed,
            DB::table('internal_exam_inventory_ledger_entries')
                ->where('internal_exam_attempt_id', $attempt['id'])
                ->where('event_type', 'unit_consumed')
                ->count(),
        );
    }

    public function test_http_station_transfer_requires_current_target_credential_and_replays_without_second_consume(): void
    {
        $actor = $this->examActor();
        $course = $this->course($actor);
        $this->examFixtures($actor, $course);
        $stationA = $this->station($actor);
        $stationB = $this->station($actor);
        $service = app(InternalExamService::class);
        $credentials = app(ExamStationCredentialService::class);

        $attempt = $service->createAttempt(
            $actor['session_id'],
            $course['id'],
            'theory',
            'pl',
            (string) Str::uuid7(),
        );
        $access = $service->createAccess(
            $actor['session_id'],
            $attempt['id'],
            'assigned_exam_station',
            $stationA,
            null,
            null,
            (string) Str::uuid7(),
        );
        $service->startLocal(
            $actor['session_id'],
            $access['id'],
            $this->stationCredential($stationA),
            (string) Str::uuid7(),
        );

        $consumedBefore = DB::table('internal_exam_inventory_ledger_entries')
            ->where('internal_exam_attempt_id', $attempt['id'])
            ->where('event_type', 'unit_consumed')
            ->count();
        $oldTargetCredential = $this->stationCredential($stationB);
        $rotated = $credentials->rotate(
            $actor['organization_id'],
            $stationB,
            $actor['user_id'],
            'failover_target_rotation',
        );
        $newTargetCredential = (string) $rotated['raw_credential'];
        $this->stationCredentialSecrets[$stationB] = $newTargetCredential;

        $revokedTarget = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('X-Exam-Station-Credential', $oldTargetCredential)
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson("/api/v1/internal-exam-attempts/{$attempt['id']}/station-transfer", [
                'reason' => 'workstation failure',
            ]);
        $revokedTarget->assertStatus(401)
            ->assertJsonPath('error.code', 'INVALID_EXAM_STATION_CREDENTIAL');
        $this->assertSame(
            1,
            DB::table('internal_exam_station_sessions')
                ->where('internal_exam_attempt_id', $attempt['id'])
                ->whereNull('ended_at')
                ->count(),
        );

        $key = (string) Str::uuid7();
        $transferred = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('X-Exam-Station-Credential', $newTargetCredential)
            ->withHeader('Idempotency-Key', $key)
            ->postJson("/api/v1/internal-exam-attempts/{$attempt['id']}/station-transfer", [
                'reason' => 'workstation failure',
            ]);
        $transferred->assertOk()
            ->assertJsonPath('exam_station_id', $stationB)
            ->assertJsonPath('session_sequence', 2);
        $newSessionId = (string) $transferred->json('station_session_id');

        $replay = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('X-Exam-Station-Credential', $newTargetCredential)
            ->withHeader('Idempotency-Key', $key)
            ->postJson("/api/v1/internal-exam-attempts/{$attempt['id']}/station-transfer", [
                'reason' => 'workstation failure',
            ]);
        $replay->assertOk()
            ->assertJsonPath('station_session_id', $newSessionId)
            ->assertJsonPath('session_sequence', 2);

        $this->assertSame(
            2,
            DB::table('internal_exam_station_sessions')
                ->where('internal_exam_attempt_id', $attempt['id'])
                ->count(),
        );
        $this->assertSame(
            1,
            DB::table('internal_exam_station_sessions')
                ->where('internal_exam_attempt_id', $attempt['id'])
                ->whereNull('ended_at')
                ->count(),
        );
        $this->assertSame(
            $stationA,
            DB::table('internal_exam_accesses')->where('id', $access['id'])->value('station_id'),
        );
        $this->assertSame(
            $consumedBefore,
            DB::table('internal_exam_inventory_ledger_entries')
                ->where('internal_exam_attempt_id', $attempt['id'])
                ->where('event_type', 'unit_consumed')
                ->count(),
        );
        $this->assertSame(
            'transferred',
            DB::table('internal_exam_station_sessions')
                ->where('internal_exam_attempt_id', $attempt['id'])
                ->where('session_sequence', 1)
                ->value('end_reason'),
        );
        $this->assertSame(
            $stationB,
            DB::table('internal_exam_station_sessions')
                ->where('id', $newSessionId)
                ->whereNull('ended_at')
                ->value('exam_station_id'),
        );

        $service->technicalAbort(
            $actor['session_id'],
            $attempt['id'],
            'recovery failed after transfer',
            (string) Str::uuid7(),
        );
        $this->assertSame(
            0,
            DB::table('internal_exam_station_sessions')
                ->where('internal_exam_attempt_id', $attempt['id'])
                ->whereNull('ended_at')
                ->count(),
        );
        $this->assertSame(
            'transferred',
            DB::table('internal_exam_station_sessions')
                ->where('internal_exam_attempt_id', $attempt['id'])
                ->where('session_sequence', 1)
                ->value('end_reason'),
        );
        $this->assertSame(
            'technical_abort',
            DB::table('internal_exam_station_sessions')
                ->where('id', $newSessionId)
                ->value('end_reason'),
        );
        $this->assertSame(
            $consumedBefore,
            DB::table('internal_exam_inventory_ledger_entries')
                ->where('internal_exam_attempt_id', $attempt['id'])
                ->where('event_type', 'unit_consumed')
                ->count(),
        );
    }

    public function test_http_station_provisioning_rotation_and_projection_are_one_time_and_audited(): void
    {
        $actor = $this->examActor();

        $registerKey = (string) Str::uuid7();
        $registered = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $registerKey)
            ->postJson('/api/v1/exam-stations');
        $registered->assertCreated()
            ->assertJsonPath('administrative_status', 'enabled')
            ->assertJsonPath('connectivity', 'offline')
            ->assertJsonPath('occupancy', 'free')
            ->assertJsonPath('has_current_credential', true)
            ->assertJsonPath('available_for_new_execution', false)
            ->assertJsonPath('credential_sequence', 1);
        $stationId = (string) $registered->json('id');
        $firstCredential = (string) $registered->json('one_time_station_credential');
        $this->assertNotSame('', $firstCredential);

        $registerReplay = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $registerKey)
            ->postJson('/api/v1/exam-stations');
        $registerReplay->assertCreated()
            ->assertJsonPath('id', $stationId)
            ->assertJsonPath('one_time_station_credential', null);
        $this->assertSame(
            1,
            DB::table('exam_stations')
                ->where('organization_id', $actor['organization_id'])
                ->where('id', $stationId)
                ->count(),
        );
        $this->assertSame(
            1,
            DB::table('exam_station_credentials')
                ->where('organization_id', $actor['organization_id'])
                ->where('exam_station_id', $stationId)
                ->count(),
        );

        $beforeHeartbeat = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/exam-stations');
        $beforeHeartbeat->assertOk()
            ->assertJsonPath('0.id', $stationId)
            ->assertJsonPath('0.connectivity', 'offline')
            ->assertJsonPath('0.occupancy', 'free')
            ->assertJsonPath('0.available_for_new_execution', false);

        $this->withHeader('X-Exam-Station-Credential', $firstCredential)
            ->postJson('/api/v1/exam-stations/heartbeat')
            ->assertOk()
            ->assertJsonPath('station_id', $stationId);

        $afterHeartbeat = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/exam-stations');
        $afterHeartbeat->assertOk()
            ->assertJsonPath('0.id', $stationId)
            ->assertJsonPath('0.connectivity', 'online')
            ->assertJsonPath('0.occupancy', 'free')
            ->assertJsonPath('0.available_for_new_execution', true);

        $rotateKey = (string) Str::uuid7();
        $rotated = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $rotateKey)
            ->postJson("/api/v1/exam-stations/{$stationId}/credential/rotate", [
                'reason' => 'planned workstation credential rotation',
            ]);
        $rotated->assertOk()
            ->assertJsonPath('id', $stationId)
            ->assertJsonPath('credential_sequence', 2)
            ->assertJsonPath('connectivity', 'offline')
            ->assertJsonPath('available_for_new_execution', false);
        $secondCredential = (string) $rotated->json('one_time_station_credential');
        $this->assertNotSame('', $secondCredential);
        $this->assertNotSame($firstCredential, $secondCredential);

        $rotateReplay = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $rotateKey)
            ->postJson("/api/v1/exam-stations/{$stationId}/credential/rotate", [
                'reason' => 'planned workstation credential rotation',
            ]);
        $rotateReplay->assertOk()
            ->assertJsonPath('credential_sequence', 2)
            ->assertJsonPath('one_time_station_credential', null);
        $this->assertSame(
            2,
            DB::table('exam_station_credentials')
                ->where('organization_id', $actor['organization_id'])
                ->where('exam_station_id', $stationId)
                ->count(),
        );

        $this->withHeader('X-Exam-Station-Credential', $firstCredential)
            ->postJson('/api/v1/exam-stations/heartbeat')
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'INVALID_EXAM_STATION_CREDENTIAL');
        $this->withHeader('X-Exam-Station-Credential', $secondCredential)
            ->postJson('/api/v1/exam-stations/heartbeat')
            ->assertOk()
            ->assertJsonPath('station_id', $stationId);

        $legacyStationId = (string) Str::uuid7();
        $now = now();
        DB::table('exam_stations')->insert([
            'id' => $legacyStationId,
            'organization_id' => $actor['organization_id'],
            'administrative_status' => 'enabled',
            'last_authenticated_heartbeat_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $provisionKey = (string) Str::uuid7();
        $provisioned = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $provisionKey)
            ->postJson("/api/v1/exam-stations/{$legacyStationId}/credential");
        $provisioned->assertOk()
            ->assertJsonPath('id', $legacyStationId)
            ->assertJsonPath('credential_sequence', 1)
            ->assertJsonPath('has_current_credential', true);
        $legacyCredential = (string) $provisioned->json('one_time_station_credential');
        $this->assertNotSame('', $legacyCredential);

        $provisionReplay = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $provisionKey)
            ->postJson("/api/v1/exam-stations/{$legacyStationId}/credential");
        $provisionReplay->assertOk()
            ->assertJsonPath('one_time_station_credential', null);
        $this->assertSame(
            1,
            DB::table('exam_station_credentials')
                ->where('exam_station_id', $legacyStationId)
                ->whereNull('revoked_at')
                ->count(),
        );

        $this->assertSame(
            1,
            DB::table('audit_logs')
                ->where('organization_id', $actor['organization_id'])
                ->where('action', 'internal_exam.station.registered')
                ->where('entity_id', $stationId)
                ->count(),
        );
        $this->assertSame(
            1,
            DB::table('audit_logs')
                ->where('organization_id', $actor['organization_id'])
                ->where('action', 'internal_exam.station_credential.rotated')
                ->where('entity_id', $stationId)
                ->count(),
        );
        $this->assertSame(
            1,
            DB::table('audit_logs')
                ->where('organization_id', $actor['organization_id'])
                ->where('action', 'internal_exam.station_credential.provisioned')
                ->where('entity_id', $legacyStationId)
                ->count(),
        );
    }

    public function test_station_credential_rotation_revokes_old_secret_and_clears_authenticated_heartbeat(): void
    {
        $actor = $this->examActor();
        $station = $this->station($actor);
        $credentials = app(ExamStationCredentialService::class);
        $oldCredential = $this->stationCredential($station);

        $firstHeartbeat = $credentials->heartbeat($oldCredential, $actor['organization_id']);
        $this->assertSame($station, $firstHeartbeat['station_id']);
        $this->assertNotNull(DB::table('exam_stations')->where('id', $station)->value('last_authenticated_heartbeat_at'));

        $storedVerifier = (string) DB::table('exam_station_credentials')
            ->where('exam_station_id', $station)
            ->whereNull('revoked_at')
            ->value('secret_verifier');
        $this->assertNotSame($oldCredential, $storedVerifier);

        $rotated = $credentials->rotate(
            $actor['organization_id'],
            $station,
            $actor['user_id'],
            'operator_rotation',
        );
        $this->assertSame(2, $rotated['credential_sequence']);
        $this->assertNull(DB::table('exam_stations')->where('id', $station)->value('last_authenticated_heartbeat_at'));

        $oldRejected = $this->captureDomainException(
            fn () => $credentials->heartbeat($oldCredential, $actor['organization_id']),
        );
        $this->assertSame('INVALID_EXAM_STATION_CREDENTIAL', $oldRejected->machineCode);

        $newCredential = (string) $rotated['raw_credential'];
        $this->stationCredentialSecrets[$station] = $newCredential;
        $secondHeartbeat = $credentials->heartbeat($newCredential, $actor['organization_id']);
        $this->assertSame($station, $secondHeartbeat['station_id']);
        $this->assertNotNull(DB::table('exam_stations')->where('id', $station)->value('last_authenticated_heartbeat_at'));
    }

    public function test_http_station_credential_exact_binding_rotation_and_local_assigned_start_consume_once(): void
    {
        $actor = $this->examActor();
        $course = $this->course($actor);
        $fixtures = $this->examFixtures($actor, $course);
        $stationA = $this->station($actor);
        $stationB = $this->station($actor);
        $credentialA = $this->stationCredential($stationA);
        $credentialB = $this->stationCredential($stationB);
        $service = app(InternalExamService::class);
        $credentials = app(ExamStationCredentialService::class);

        $attempt = $service->createAttempt(
            $actor['session_id'],
            $course['id'],
            'theory',
            'pl',
            (string) Str::uuid7(),
        );

        $accessResponse = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('X-Exam-Station-Credential', $credentialA)
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson("/api/v1/internal-exam-attempts/{$attempt['id']}/accesses", [
                'mode' => 'local_current_workstation',
            ]);
        $accessResponse->assertCreated();
        $accessId = (string) $accessResponse->json('id');
        $this->assertSame($stationA, $accessResponse->json('station_id'));

        $wrongStationStart = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('X-Exam-Station-Credential', $credentialB)
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson("/api/v1/internal-exam-accesses/{$accessId}/start");
        $wrongStationStart->assertStatus(401)
            ->assertJsonPath('error.code', 'INVALID_EXAM_STATION_CREDENTIAL');
        $this->assertSame('reserved', DB::table('internal_exam_inventory_entries')->where('id', $fixtures['inventory_id'])->value('current_state'));

        $rotated = $credentials->rotate(
            $actor['organization_id'],
            $stationA,
            $actor['user_id'],
            'prestart_rotation',
        );
        $newCredentialA = (string) $rotated['raw_credential'];
        $this->stationCredentialSecrets[$stationA] = $newCredentialA;

        $revokedStart = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('X-Exam-Station-Credential', $credentialA)
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson("/api/v1/internal-exam-accesses/{$accessId}/start");
        $revokedStart->assertStatus(401)
            ->assertJsonPath('error.code', 'INVALID_EXAM_STATION_CREDENTIAL');

        $startKey = (string) Str::uuid7();
        $started = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('X-Exam-Station-Credential', $newCredentialA)
            ->withHeader('Idempotency-Key', $startKey)
            ->postJson("/api/v1/internal-exam-accesses/{$accessId}/start");
        $started->assertOk()->assertJsonPath('status', 'in_progress');

        $replay = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('X-Exam-Station-Credential', $newCredentialA)
            ->withHeader('Idempotency-Key', $startKey)
            ->postJson("/api/v1/internal-exam-accesses/{$accessId}/start");
        $replay->assertOk()->assertJsonPath('status', 'in_progress');
        $this->assertSame(
            1,
            DB::table('internal_exam_inventory_ledger_entries')
                ->where('internal_exam_attempt_id', $attempt['id'])
                ->where('event_type', 'unit_consumed')
                ->count(),
        );

        $heartbeat = $this->withHeader('X-Exam-Station-Credential', $newCredentialA)
            ->postJson('/api/v1/internal-exam-stations/heartbeat');
        $heartbeat->assertOk()->assertJsonPath('station_id', $stationA);

        $secondInventoryId = $this->grantInventory($actor);
        $secondAttempt = $service->createAttempt(
            $actor['session_id'],
            $course['id'],
            'theory',
            'pl',
            (string) Str::uuid7(),
        );
        $assigned = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson("/api/v1/internal-exam-attempts/{$secondAttempt['id']}/accesses", [
                'mode' => 'assigned_exam_station',
                'station_id' => $stationB,
            ]);
        $assigned->assertCreated();
        $assignedAccessId = (string) $assigned->json('id');

        $assignedStart = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('X-Exam-Station-Credential', $credentialB)
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson("/api/v1/internal-exam-accesses/{$assignedAccessId}/start");
        $assignedStart->assertOk()->assertJsonPath('status', 'in_progress');
        $this->assertSame(
            1,
            DB::table('internal_exam_inventory_ledger_entries')
                ->where('internal_exam_attempt_id', $secondAttempt['id'])
                ->where('event_type', 'unit_consumed')
                ->count(),
        );
        $this->assertSame('consumed', DB::table('internal_exam_inventory_entries')->where('id', $secondInventoryId)->value('current_state'));
    }

    public function test_submit_scores_only_from_frozen_evidence_and_finishes_without_second_consumption(): void
    {
        $actor = $this->examActor();
        $course = $this->course($actor);
        $this->examFixtures($actor, $course);
        $station = $this->station($actor);
        $service = app(InternalExamService::class);

        $attempt = $service->createAttempt($actor['session_id'], $course['id'], 'theory', 'pl', (string) Str::uuid7());
        $access = $service->createAccess(
            $actor['session_id'], $attempt['id'], 'assigned_exam_station', $station, null, null, (string) Str::uuid7(),
        );
        $service->startLocal($actor['session_id'], $access['id'], $this->stationCredential($station), (string) Str::uuid7());

        $result = $service->submitAsStaff(
            $actor['session_id'],
            $attempt['id'],
            [
                ['ordinal' => 1, 'answer' => 'A'],
                ['ordinal' => 2, 'answer' => true],
            ],
            (string) Str::uuid7(),
        );

        $this->assertTrue($result['passed']);
        $this->assertSame(5, $result['score']);
        $this->assertSame(5, $result['max_score']);
        $this->assertSame(4, $result['pass_threshold']);
        $this->assertSame('passed', DB::table('internal_exam_attempts')->where('id', $attempt['id'])->value('status'));
        $this->assertSame('completed', DB::table('internal_exam_accesses')->where('id', $access['id'])->value('status'));
        $this->assertSame(1, DB::table('internal_exam_results')->where('internal_exam_attempt_id', $attempt['id'])->count());
        $this->assertSame(0, DB::table('internal_exam_attempt_questions')->where('internal_exam_attempt_id', $attempt['id'])->whereNull('points_awarded')->count());
        $this->assertSame(
            1,
            DB::table('internal_exam_inventory_ledger_entries')
                ->where('internal_exam_attempt_id', $attempt['id'])
                ->where('event_type', 'unit_consumed')
                ->count(),
        );

        $retry = $this->captureDomainException(fn () => $service->submitAsStaff(
            $actor['session_id'], $attempt['id'], [
                ['ordinal' => 1, 'answer' => 'A'],
                ['ordinal' => 2, 'answer' => true],
            ], (string) Str::uuid7(),
        ));
        $this->assertSame('RESOURCE_VERSION_CONFLICT', $retry->machineCode);
        $this->assertSame(1, DB::table('internal_exam_results')->where('internal_exam_attempt_id', $attempt['id'])->count());
    }

    public function test_technical_abort_preserves_consumed_inventory_and_frozen_question_evidence(): void
    {
        $actor = $this->examActor();
        $course = $this->course($actor);
        $fixtures = $this->examFixtures($actor, $course);
        $station = $this->station($actor);
        $service = app(InternalExamService::class);

        $attempt = $service->createAttempt($actor['session_id'], $course['id'], 'theory', 'pl', (string) Str::uuid7());
        $access = $service->createAccess(
            $actor['session_id'], $attempt['id'], 'assigned_exam_station', $station, null, null, (string) Str::uuid7(),
        );
        $service->startLocal($actor['session_id'], $access['id'], $this->stationCredential($station), (string) Str::uuid7());

        $aborted = $service->technicalAbort(
            $actor['session_id'], $attempt['id'], 'station failure', (string) Str::uuid7(),
        );

        $this->assertSame('technical_abort', $aborted['status']);
        $this->assertSame('consumed', DB::table('internal_exam_inventory_entries')->where('id', $fixtures['inventory_id'])->value('current_state'));
        $this->assertSame('consumed', DB::table('internal_exam_reservations')->where('internal_exam_attempt_id', $attempt['id'])->value('status'));
        $this->assertSame(2, DB::table('internal_exam_attempt_questions')->where('internal_exam_attempt_id', $attempt['id'])->count());
        $this->assertDatabaseCount('internal_exam_results', 0);
        $this->assertSame('technical_abort', DB::table('internal_exam_station_sessions')->where('internal_exam_attempt_id', $attempt['id'])->value('end_reason'));
        $this->assertSame(
            1,
            DB::table('internal_exam_inventory_ledger_entries')
                ->where('internal_exam_attempt_id', $attempt['id'])
                ->where('event_type', 'unit_consumed')
                ->count(),
        );
    }

    public function test_remote_access_token_is_nonrecoverable_purpose_scoped_and_exact_expiry_fails_closed(): void
    {
        $actor = $this->examActor();
        $course = $this->course($actor);
        $this->examFixtures($actor, $course);
        $service = app(InternalExamService::class);
        $tokens = app(InternalExamTokenService::class);

        $attempt = $service->createAttempt($actor['session_id'], $course['id'], 'theory', 'pl', (string) Str::uuid7());
        $access = $service->createAccess(
            $actor['session_id'],
            $attempt['id'],
            'remote_link',
            null,
            null,
            CarbonImmutable::now()->addMinutes(90),
            (string) Str::uuid7(),
        );

        $raw = $access['one_time_remote_token'];
        $this->assertIsString($raw);
        $this->assertNotSame('', $raw);
        $tokenRow = DB::table('internal_exam_access_tokens')->where('internal_exam_access_id', $access['id'])->firstOrFail();
        $this->assertSame(64, strlen((string) $tokenRow->secret_verifier));
        $this->assertStringNotContainsString($raw, (string) $tokenRow->secret_verifier);

        $context = $tokens->verify($raw, 'exam_execution');
        $this->assertSame($attempt['id'], $context['attempt_id']);
        $this->assertSame($access['id'], $context['access_id']);
        $this->assertSame($actor['organization_id'], $context['organization_id']);

        $wrongPurpose = $this->captureDomainException(fn () => $tokens->verify($raw, 'finished_result_read'));
        $this->assertSame('INVALID_EXAM_ACCESS_TOKEN', $wrongPurpose->machineCode);

        [$locator, $secret] = explode('.', $raw, 2);
        $last = substr($secret, -1);
        $tampered = $locator.'.'.substr($secret, 0, -1).($last === 'A' ? 'B' : 'A');
        $wrongSecret = $this->captureDomainException(fn () => $tokens->verify($tampered, 'exam_execution'));
        $this->assertSame('INVALID_EXAM_ACCESS_TOKEN', $wrongSecret->machineCode);

        $atBoundary = $this->captureDomainException(fn () => $tokens->verify(
            $raw,
            'exam_execution',
            CarbonImmutable::parse((string) $tokenRow->expires_at),
        ));
        $this->assertSame('INVALID_EXAM_ACCESS_TOKEN', $atBoundary->machineCode);

        $auditText = DB::table('audit_logs')->get()->map(
            static fn (object $row): string => (string) ($row->before_redacted_json ?? '').(string) ($row->after_redacted_json ?? ''),
        )->implode('|');
        $outboxText = DB::table('outbox_messages')->pluck('payload')->implode('|');
        $this->assertStringNotContainsString($raw, $auditText);
        $this->assertStringNotContainsString($raw, $outboxText);
    }

    public function test_remote_send_rotates_secret_on_same_access_and_reservation_without_new_inventory_effect(): void
    {
        $actor = $this->examActor();
        $course = $this->course($actor);
        $fixtures = $this->examFixtures($actor, $course);
        $service = app(InternalExamService::class);
        $tokens = app(InternalExamTokenService::class);

        $attempt = $service->createAttempt($actor['session_id'], $course['id'], 'theory', 'pl', (string) Str::uuid7());
        $access = $service->createAccess(
            $actor['session_id'],
            $attempt['id'],
            'remote_link',
            null,
            null,
            CarbonImmutable::now()->addMinutes(90),
            (string) Str::uuid7(),
        );
        $first = (string) $access['one_time_remote_token'];

        $sent = $service->sendRemoteAccess($actor['session_id'], $access['id'], (string) Str::uuid7());
        $second = (string) $sent['one_time_remote_token'];

        $this->assertNotSame($first, $second);
        $this->assertSame('delivered_or_assigned', $sent['status']);
        $this->assertSame(2, $sent['version']);
        $this->assertSame(2, DB::table('internal_exam_access_tokens')->where('internal_exam_access_id', $access['id'])->count());
        $this->assertSame(1, DB::table('internal_exam_access_tokens')->where('internal_exam_access_id', $access['id'])->whereNull('revoked_at')->count());
        $this->assertSame(1, DB::table('internal_exam_reservations')->where('internal_exam_attempt_id', $attempt['id'])->count());
        $this->assertSame('reserved', DB::table('internal_exam_inventory_entries')->where('id', $fixtures['inventory_id'])->value('current_state'));
        $this->assertSame(
            0,
            DB::table('internal_exam_inventory_ledger_entries')
                ->where('internal_exam_attempt_id', $attempt['id'])
                ->where('event_type', 'unit_consumed')
                ->count(),
        );

        $old = $this->captureDomainException(fn () => $tokens->verify($first, 'exam_execution'));
        $this->assertSame('INVALID_EXAM_ACCESS_TOKEN', $old->machineCode);
        $this->assertSame($access['id'], $tokens->verify($second, 'exam_execution')['access_id']);

        $resent = $service->sendRemoteAccess($actor['session_id'], $access['id'], (string) Str::uuid7());
        $third = (string) $resent['one_time_remote_token'];
        $this->assertNotSame($second, $third);
        $this->assertSame(2, $resent['version']);
        $this->assertSame(3, DB::table('internal_exam_access_tokens')->where('internal_exam_access_id', $access['id'])->count());
        $this->assertSame(1, DB::table('internal_exam_access_tokens')->where('internal_exam_access_id', $access['id'])->whereNull('revoked_at')->count());
        $this->assertSame(1, DB::table('internal_exam_reservations')->where('internal_exam_attempt_id', $attempt['id'])->count());
    }

    public function test_remote_prestart_revoke_revokes_current_secret_and_releases_reserved_unit(): void
    {
        $actor = $this->examActor();
        $course = $this->course($actor);
        $fixtures = $this->examFixtures($actor, $course);
        $service = app(InternalExamService::class);
        $tokens = app(InternalExamTokenService::class);

        $attempt = $service->createAttempt($actor['session_id'], $course['id'], 'theory', 'pl', (string) Str::uuid7());
        $access = $service->createAccess(
            $actor['session_id'],
            $attempt['id'],
            'remote_link',
            null,
            null,
            CarbonImmutable::now()->addMinutes(90),
            (string) Str::uuid7(),
        );
        $raw = (string) $access['one_time_remote_token'];

        $service->revokePrestart($actor['session_id'], $access['id'], 'candidate cancelled', (string) Str::uuid7());

        $invalid = $this->captureDomainException(fn () => $tokens->verify($raw, 'exam_execution'));
        $this->assertSame('INVALID_EXAM_ACCESS_TOKEN', $invalid->machineCode);
        $this->assertNotNull(DB::table('internal_exam_access_tokens')->where('internal_exam_access_id', $access['id'])->value('revoked_at'));
        $this->assertSame('prestart_revoked', DB::table('internal_exam_access_tokens')->where('internal_exam_access_id', $access['id'])->value('revoke_reason_code'));
        $this->assertSame('released', DB::table('internal_exam_reservations')->where('internal_exam_attempt_id', $attempt['id'])->value('status'));
        $this->assertSame('available', DB::table('internal_exam_inventory_entries')->where('id', $fixtures['inventory_id'])->value('current_state'));
    }

    public function test_answer_sheet_pdf_freezes_template_and_reuses_hash_verified_immutable_artifact(): void
    {
        Storage::fake('local');
        config()->set('internal_exams.document_storage_disk', 'local');

        $actor = $this->examActor();
        $course = $this->course($actor);
        $this->examFixtures($actor, $course);
        $station = $this->station($actor);
        $service = app(InternalExamService::class);
        $unsupportedPart = $this->captureDomainException(
            fn () => app(InternalExamAnswerSheetService::class)->resolveTemplateBinding('practical', CarbonImmutable::now()),
        );
        $this->assertSame('RESOURCE_VERSION_CONFLICT', $unsupportedPart->machineCode);

        $attempt = $service->createAttempt(
            $actor['session_id'],
            $course['id'],
            'theory',
            'pl',
            (string) Str::uuid7(),
        );

        $beforeFinish = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->get("/api/v1/internal-exam-attempts/{$attempt['id']}/documents/answer-sheet.pdf");
        $beforeFinish
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'RESOURCE_VERSION_CONFLICT');

        $access = $service->createAccess(
            $actor['session_id'],
            $attempt['id'],
            'assigned_exam_station',
            $station,
            null,
            null,
            (string) Str::uuid7(),
        );
        $service->startLocal(
            $actor['session_id'],
            $access['id'],
            $this->stationCredential($station),
            (string) Str::uuid7(),
        );
        $service->submitAsStaff(
            $actor['session_id'],
            $attempt['id'],
            [
                ['ordinal' => 1, 'answer' => 'A'],
                ['ordinal' => 2, 'answer' => true],
            ],
            (string) Str::uuid7(),
        );

        $resultRow = DB::table('internal_exam_results')
            ->where('internal_exam_attempt_id', $attempt['id'])
            ->firstOrFail();
        $binding = json_decode((string) $resultRow->answer_sheet_template_binding_snapshot, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($binding);
        $this->assertSame('internal_exam_answer_sheet', $binding['document_type']);
        $this->assertSame('theory', $binding['exam_part']);
        $this->assertSame('v1', $binding['template_version']);
        $this->assertSame('answer-sheet-v1', $binding['renderer_version']);
        $resultSnapshot = json_decode((string) $resultRow->result_snapshot, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($resultSnapshot);
        $this->assertSame($binding, $resultSnapshot['answer_sheet_template_binding']);

        $first = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->get("/api/v1/internal-exam-attempts/{$attempt['id']}/documents/answer-sheet.pdf");
        $first->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Cache-Control', 'no-store, private');
        $firstBytes = (string) $first->getContent();
        $this->assertStringStartsWith('%PDF-1.4', $firstBytes);
        $firstHash = hash('sha256', $firstBytes);
        $firstEtag = $first->headers->get('ETag');
        $this->assertSame('"sha256-'.$firstHash.'"', $firstEtag);

        $document = DB::table('internal_exam_documents')
            ->where('internal_exam_attempt_id', $attempt['id'])
            ->where('document_type', 'internal_exam_answer_sheet')
            ->firstOrFail();
        $asset = DB::table('file_assets')->where('id', $document->asset_id)->firstOrFail();
        $this->assertSame((string) $resultRow->evidence_bundle_hash, (string) $document->evidence_bundle_hash);
        $this->assertSame($binding['id'], (string) $document->internal_exam_document_template_id);
        $this->assertSame($binding['template_version'], (string) $document->template_version_snapshot);
        $this->assertSame($binding['renderer_version'], (string) $document->renderer_version_snapshot);
        $this->assertSame($binding['template_content_hash'], (string) $document->template_hash_snapshot);
        $this->assertSame($firstHash, (string) $document->content_hash);
        $this->assertSame($firstHash, (string) $asset->sha256);
        $this->assertSame('internal_exam_answer_sheet', (string) $asset->purpose);
        $this->assertSame('ready', (string) $asset->status);
        $this->assertSame(strlen($firstBytes), (int) $asset->size_bytes);
        $this->assertTrue(Storage::disk((string) $asset->storage_disk)->exists((string) $asset->storage_key));

        $studentId = (string) DB::table('internal_exam_attempts')
            ->where('id', $attempt['id'])
            ->value('student_id');
        DB::table('students')->where('id', $studentId)->update([
            'first_name' => 'Bieżące',
            'last_name' => 'Dane',
            'updated_at' => now(),
        ]);
        $categoryId = (string) DB::table('internal_exam_attempts')
            ->where('id', $attempt['id'])
            ->value('driving_category_id');
        DB::table('driving_categories')->where('id', $categoryId)->update(['code' => 'ZZ']);
        Storage::disk((string) $asset->storage_disk)->delete((string) $asset->storage_key);

        $second = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->get("/api/v1/internal-exam-attempts/{$attempt['id']}/documents/answer-sheet.pdf");
        $second->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('ETag', (string) $firstEtag);
        $secondBytes = (string) $second->getContent();

        $this->assertSame($firstBytes, $secondBytes);
        $this->assertSame($firstHash, hash('sha256', $secondBytes));
        $this->assertSame(
            1,
            DB::table('internal_exam_documents')
                ->where('internal_exam_attempt_id', $attempt['id'])
                ->where('document_type', 'internal_exam_answer_sheet')
                ->count(),
        );
        $this->assertSame(1, DB::table('file_assets')->where('id', $asset->id)->count());
        $this->assertTrue(Storage::disk((string) $asset->storage_disk)->exists((string) $asset->storage_key));
        $this->assertSame(
            2,
            DB::table('audit_logs')
                ->where('action', 'internal_exam.answer_sheet.downloaded')
                ->where('entity_id', $document->id)
                ->count(),
        );
    }

    public function test_inventory_adjustment_is_idempotent_unit_backed_audited_and_refunds_by_compensation(): void
    {
        $actor = $this->examActor();
        $course = $this->course($actor);
        $fixtures = $this->examFixtures($actor, $course);

        $unknownField = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/internal-exam/inventory-adjustments', [
                'delta' => 1,
                'reason' => 'capacity correction',
                'unexpected' => true,
            ]);
        $unknownField->assertStatus(422);

        $zeroDelta = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/internal-exam/inventory-adjustments', [
                'delta' => 0,
                'reason' => 'invalid no-op',
            ]);
        $zeroDelta->assertStatus(422);

        $positiveKey = (string) Str::uuid7();
        $positivePayload = [
            'delta' => 2,
            'reason' => 'capacity correction',
        ];
        $positive = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $positiveKey)
            ->postJson('/api/v1/internal-exam/inventory-adjustments', $positivePayload);
        $positive->assertCreated()
            ->assertJsonPath('delta', 2)
            ->assertJsonPath('reason', 'capacity correction')
            ->assertJsonPath('related_attempt_id', null)
            ->assertJsonPath('applied_units', 2)
            ->assertJsonStructure(['id', 'delta', 'reason', 'related_attempt_id', 'applied_units', 'created_at']);
        $positiveId = (string) $positive->json('id');

        $this->assertSame(
            2,
            DB::table('internal_exam_inventory_entries')
                ->where('organization_id', $actor['organization_id'])
                ->where('source_type', 'adjustment')
                ->where('source_adjustment_id', $positiveId)
                ->where('current_state', 'available')
                ->count(),
        );
        $this->assertSame(
            2,
            DB::table('internal_exam_inventory_ledger_entries')
                ->where('organization_id', $actor['organization_id'])
                ->where('internal_exam_inventory_adjustment_id', $positiveId)
                ->where('event_type', 'unit_adjustment_granted')
                ->where('available_delta', 1)
                ->count(),
        );

        $positiveReplay = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $positiveKey)
            ->postJson('/api/v1/internal-exam/inventory-adjustments', $positivePayload);
        $positiveReplay->assertCreated();
        $this->assertEquals($positive->json(), $positiveReplay->json());
        $this->assertSame(
            1,
            DB::table('internal_exam_inventory_adjustments')->where('id', $positiveId)->count(),
        );

        $reusedKey = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $positiveKey)
            ->postJson('/api/v1/internal-exam/inventory-adjustments', [
                'delta' => 3,
                'reason' => 'capacity correction',
            ]);
        $reusedKey
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSED_WITH_DIFFERENT_PAYLOAD');

        $negativeKey = (string) Str::uuid7();
        $negative = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $negativeKey)
            ->postJson('/api/v1/internal-exam/inventory-adjustments', [
                'delta' => -2,
                'reason' => 'remove excess units',
            ]);
        $negative->assertCreated()
            ->assertJsonPath('delta', -2)
            ->assertJsonPath('applied_units', 2);
        $negativeId = (string) $negative->json('id');

        $adjustedOutIds = DB::table('internal_exam_inventory_ledger_entries')
            ->where('organization_id', $actor['organization_id'])
            ->where('internal_exam_inventory_adjustment_id', $negativeId)
            ->where('event_type', 'unit_adjusted_out')
            ->orderBy('internal_exam_inventory_entry_id')
            ->pluck('internal_exam_inventory_entry_id')
            ->all();
        $this->assertCount(2, $adjustedOutIds);
        $this->assertSame(
            2,
            DB::table('internal_exam_inventory_entries')
                ->whereIn('id', $adjustedOutIds)
                ->where('current_state', 'adjusted_out')
                ->count(),
        );
        $this->assertSame(
            1,
            DB::table('internal_exam_inventory_entries')
                ->where('organization_id', $actor['organization_id'])
                ->where('current_state', 'available')
                ->count(),
        );
        $this->assertSame(
            1,
            (int) DB::table('internal_exam_inventory_ledger_entries')
                ->where('organization_id', $actor['organization_id'])
                ->sum('available_delta'),
        );

        $adjustmentCountBeforeFailedWithdrawal = DB::table('internal_exam_inventory_adjustments')
            ->where('organization_id', $actor['organization_id'])
            ->count();
        $tooLarge = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/internal-exam/inventory-adjustments', [
                'delta' => -2,
                'reason' => 'must remain atomic',
            ]);
        $tooLarge
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'RESOURCE_VERSION_CONFLICT');
        $this->assertSame(
            $adjustmentCountBeforeFailedWithdrawal,
            DB::table('internal_exam_inventory_adjustments')
                ->where('organization_id', $actor['organization_id'])
                ->count(),
        );
        $this->assertSame(
            1,
            DB::table('internal_exam_inventory_entries')
                ->where('organization_id', $actor['organization_id'])
                ->where('current_state', 'available')
                ->count(),
        );

        $service = app(InternalExamService::class);
        $attempt = $service->createAttempt(
            $actor['session_id'],
            $course['id'],
            'theory',
            'pl',
            (string) Str::uuid7(),
        );
        $attemptId = (string) $attempt['id'];
        $reservation = DB::table('internal_exam_reservations')
            ->where('internal_exam_attempt_id', $attemptId)
            ->firstOrFail();
        $reservedInventoryId = (string) $reservation->internal_exam_inventory_entry_id;
        $this->assertSame('reserved', $reservation->status);
        $this->assertSame(
            'reserved',
            DB::table('internal_exam_inventory_entries')->where('id', $reservedInventoryId)->value('current_state'),
        );

        $prematureRefund = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/internal-exam/inventory-adjustments', [
                'delta' => 1,
                'reason' => 'premature refund',
                'related_attempt_id' => $attemptId,
            ]);
        $prematureRefund
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'RESOURCE_VERSION_CONFLICT');

        $reservedWithdrawal = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/internal-exam/inventory-adjustments', [
                'delta' => -1,
                'reason' => 'reserved unit must not be withdrawn',
            ]);
        $reservedWithdrawal
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'RESOURCE_VERSION_CONFLICT');
        $this->assertSame(
            'reserved',
            DB::table('internal_exam_inventory_entries')->where('id', $reservedInventoryId)->value('current_state'),
        );

        $stationId = $this->station($actor);
        $access = $service->createAccess(
            $actor['session_id'],
            $attemptId,
            'assigned_exam_station',
            $stationId,
            null,
            null,
            (string) Str::uuid7(),
        );
        $service->startLocal(
            $actor['session_id'],
            (string) $access['id'],
            $this->stationCredential($stationId),
            (string) Str::uuid7(),
        );
        $this->assertSame(
            'consumed',
            DB::table('internal_exam_inventory_entries')->where('id', $reservedInventoryId)->value('current_state'),
        );

        $refundKey = (string) Str::uuid7();
        $refundPayload = [
            'delta' => 1,
            'reason' => 'technical abort compensation',
            'related_attempt_id' => $attemptId,
        ];
        $refund = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $refundKey)
            ->postJson('/api/v1/internal-exam/inventory-adjustments', $refundPayload);
        $refund->assertCreated()
            ->assertJsonPath('delta', 1)
            ->assertJsonPath('related_attempt_id', $attemptId)
            ->assertJsonPath('applied_units', 1);
        $refundId = (string) $refund->json('id');

        $compensatingInventoryId = (string) DB::table('internal_exam_inventory_entries')
            ->where('organization_id', $actor['organization_id'])
            ->where('source_type', 'adjustment')
            ->where('source_adjustment_id', $refundId)
            ->where('current_state', 'available')
            ->value('id');
        $this->assertNotSame('', $compensatingInventoryId);
        $this->assertNotSame($reservedInventoryId, $compensatingInventoryId);
        $this->assertSame(
            'consumed',
            DB::table('internal_exam_inventory_entries')->where('id', $reservedInventoryId)->value('current_state'),
        );
        $this->assertSame(
            'unit_consumed',
            DB::table('internal_exam_inventory_ledger_entries')
                ->where('internal_exam_inventory_entry_id', $reservedInventoryId)
                ->orderByDesc('event_sequence')
                ->value('event_type'),
        );
        $this->assertSame(
            'unit_adjustment_granted',
            DB::table('internal_exam_inventory_ledger_entries')
                ->where('internal_exam_inventory_entry_id', $compensatingInventoryId)
                ->orderByDesc('event_sequence')
                ->value('event_type'),
        );

        $refundReplay = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $refundKey)
            ->postJson('/api/v1/internal-exam/inventory-adjustments', $refundPayload);
        $refundReplay->assertCreated();
        $this->assertEquals($refund->json(), $refundReplay->json());
        $this->assertSame(
            1,
            DB::table('internal_exam_inventory_entries')
                ->where('source_adjustment_id', $refundId)
                ->count(),
        );

        $consumedWithdrawal = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/internal-exam/inventory-adjustments', [
                'delta' => -2,
                'reason' => 'consumed unit must not count as available',
            ]);
        $consumedWithdrawal
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'RESOURCE_VERSION_CONFLICT');
        $this->assertSame(
            'consumed',
            DB::table('internal_exam_inventory_entries')->where('id', $reservedInventoryId)->value('current_state'),
        );
        $this->assertSame(
            'available',
            DB::table('internal_exam_inventory_entries')->where('id', $compensatingInventoryId)->value('current_state'),
        );

        $this->assertSame(
            3,
            DB::table('internal_exam_inventory_adjustments')
                ->where('organization_id', $actor['organization_id'])
                ->count(),
        );
        foreach (['audit_logs' => 'action', 'domain_events' => 'event_type', 'outbox_messages' => 'event_type'] as $table => $column) {
            $this->assertSame(
                3,
                DB::table($table)
                    ->where('organization_id', $actor['organization_id'])
                    ->where($column, 'internal_exam.inventory.adjusted')
                    ->count(),
            );
        }

        $this->assertSame(
            (int) DB::table('internal_exam_inventory_entries')
                ->where('organization_id', $actor['organization_id'])
                ->where('current_state', 'available')
                ->count(),
            (int) DB::table('internal_exam_inventory_ledger_entries')
                ->where('organization_id', $actor['organization_id'])
                ->sum('available_delta'),
        );
        $this->assertSame(
            'adjusted_out',
            DB::table('internal_exam_inventory_entries')->where('id', $fixtures['inventory_id'])->value('current_state'),
        );
    }

    public function test_remote_execution_token_starts_exact_access_once_and_remains_submit_capable_until_finish(): void
    {
        $actor = $this->examActor();
        $course = $this->course($actor);
        $fixtures = $this->examFixtures($actor, $course);
        $service = app(InternalExamService::class);
        $tokens = app(InternalExamTokenService::class);

        $attempt = $service->createAttempt($actor['session_id'], $course['id'], 'theory', 'pl', (string) Str::uuid7());
        $access = $service->createAccess(
            $actor['session_id'],
            $attempt['id'],
            'remote_link',
            null,
            null,
            CarbonImmutable::now()->addMinutes(90),
            (string) Str::uuid7(),
        );
        $execution = (string) $access['one_time_remote_token'];

        $started = $service->startRemote($execution, $access['id'], (string) Str::uuid7());

        $this->assertSame('in_progress', $started['status']);
        $this->assertSame('started', DB::table('internal_exam_accesses')->where('id', $access['id'])->value('status'));
        $this->assertSame('consumed', DB::table('internal_exam_inventory_entries')->where('id', $fixtures['inventory_id'])->value('current_state'));
        $this->assertSame($attempt['id'], $tokens->verify($execution, 'exam_execution')['attempt_id']);
        $this->assertSame(
            1,
            DB::table('internal_exam_inventory_ledger_entries')
                ->where('internal_exam_attempt_id', $attempt['id'])
                ->where('event_type', 'unit_consumed')
                ->count(),
        );

        $retry = $this->captureDomainException(fn () => $service->startRemote(
            $execution,
            $access['id'],
            (string) Str::uuid7(),
        ));
        $this->assertSame('RESOURCE_VERSION_CONFLICT', $retry->machineCode);
        $this->assertSame(
            1,
            DB::table('internal_exam_inventory_ledger_entries')
                ->where('internal_exam_attempt_id', $attempt['id'])
                ->where('event_type', 'unit_consumed')
                ->count(),
        );

        $crossAccess = $this->captureDomainException(fn () => $service->startRemote(
            $execution,
            (string) Str::uuid7(),
            (string) Str::uuid7(),
        ));
        $this->assertSame('INVALID_EXAM_ACCESS_TOKEN', $crossAccess->machineCode);
    }

    public function test_remote_submit_retires_execution_token_mints_result_token_and_scopes_review_to_frozen_evidence(): void
    {
        $actor = $this->examActor();
        $course = $this->course($actor);
        $this->examFixtures($actor, $course);
        $service = app(InternalExamService::class);
        $tokens = app(InternalExamTokenService::class);

        $attempt = $service->createAttempt($actor['session_id'], $course['id'], 'theory', 'pl', (string) Str::uuid7());
        $access = $service->createAccess(
            $actor['session_id'],
            $attempt['id'],
            'remote_link',
            null,
            null,
            CarbonImmutable::now()->addMinutes(90),
            (string) Str::uuid7(),
        );
        $execution = (string) $access['one_time_remote_token'];
        $service->startRemote($execution, $access['id'], (string) Str::uuid7());

        $result = $service->submitRemote(
            $execution,
            $attempt['id'],
            [
                ['ordinal' => 1, 'answer' => 'A'],
                ['ordinal' => 2, 'answer' => true],
            ],
            (string) Str::uuid7(),
        );

        $this->assertTrue($result['passed']);
        $this->assertSame(5, $result['score']);
        $resultToken = $result['one_time_result_token'];
        $this->assertIsString($resultToken);
        $this->assertNotSame('', $resultToken);

        $oldExecution = $this->captureDomainException(fn () => $tokens->verify($execution, 'exam_execution'));
        $this->assertSame('INVALID_EXAM_ACCESS_TOKEN', $oldExecution->machineCode);
        $this->assertSame($attempt['id'], $tokens->verify($resultToken, 'finished_result_read')['attempt_id']);

        $this->assertSame(
            0,
            DB::table('internal_exam_access_tokens')
                ->where('internal_exam_access_id', $access['id'])
                ->where('purpose', 'exam_execution')
                ->whereNull('revoked_at')
                ->count(),
        );
        $this->assertSame(
            1,
            DB::table('internal_exam_access_tokens')
                ->where('internal_exam_access_id', $access['id'])
                ->where('purpose', 'finished_result_read')
                ->whereNull('revoked_at')
                ->count(),
        );

        $review = $service->resultWithToken($resultToken, $attempt['id']);
        $questions = $service->questionsWithToken($resultToken, $attempt['id']);
        $this->assertTrue($review['passed']);
        $this->assertCount(2, $questions);
        $this->assertSame('A', $questions[0]['candidate_answer']);
        $this->assertTrue($questions[0]['is_correct']);
        $this->assertSame(true, $questions[1]['candidate_answer']);

        $resultCannotStart = $this->captureDomainException(fn () => $service->startRemote(
            $resultToken,
            $access['id'],
            (string) Str::uuid7(),
        ));
        $this->assertSame('INVALID_EXAM_ACCESS_TOKEN', $resultCannotStart->machineCode);

        $resultCannotSubmit = $this->captureDomainException(fn () => $service->submitRemote(
            $resultToken,
            $attempt['id'],
            [
                ['ordinal' => 1, 'answer' => 'A'],
                ['ordinal' => 2, 'answer' => true],
            ],
            (string) Str::uuid7(),
        ));
        $this->assertSame('INVALID_EXAM_ACCESS_TOKEN', $resultCannotSubmit->machineCode);

        $wrongAttempt = $this->captureDomainException(fn () => $service->resultWithToken(
            $resultToken,
            (string) Str::uuid7(),
        ));
        $this->assertSame('INVALID_EXAM_ACCESS_TOKEN', $wrongAttempt->machineCode);

        $auditText = DB::table('audit_logs')->get()->map(
            static fn (object $row): string => (string) ($row->before_redacted_json ?? '').(string) ($row->after_redacted_json ?? ''),
        )->implode('|');
        $outboxText = DB::table('outbox_messages')->pluck('payload')->implode('|');
        $this->assertStringNotContainsString($resultToken, $auditText);
        $this->assertStringNotContainsString($resultToken, $outboxText);
        $this->assertSame(
            'system',
            DB::table('audit_logs')
                ->where('action', 'internal_exam.submitted')
                ->where('entity_id', $attempt['id'])
                ->latest('created_at')
                ->value('actor_kind'),
        );
    }

    public function test_authorized_staff_submit_of_remote_attempt_preserves_remote_final_token_equivalence(): void
    {
        $actor = $this->examActor();
        $course = $this->course($actor);
        $this->examFixtures($actor, $course);
        $service = app(InternalExamService::class);
        $tokens = app(InternalExamTokenService::class);

        $attempt = $service->createAttempt($actor['session_id'], $course['id'], 'theory', 'pl', (string) Str::uuid7());
        $access = $service->createAccess(
            $actor['session_id'],
            $attempt['id'],
            'remote_link',
            null,
            null,
            CarbonImmutable::now()->addMinutes(90),
            (string) Str::uuid7(),
        );
        $execution = (string) $access['one_time_remote_token'];
        $service->startRemote($execution, $access['id'], (string) Str::uuid7());

        $result = $service->submitAsStaff(
            $actor['session_id'],
            $attempt['id'],
            [
                ['ordinal' => 1, 'answer' => 'A'],
                ['ordinal' => 2, 'answer' => true],
            ],
            (string) Str::uuid7(),
        );

        $resultToken = $result['one_time_result_token'];
        $this->assertIsString($resultToken);
        $this->assertSame($attempt['id'], $tokens->verify($resultToken, 'finished_result_read')['attempt_id']);
        $this->assertSame(
            0,
            DB::table('internal_exam_access_tokens')
                ->where('internal_exam_access_id', $access['id'])
                ->where('purpose', 'exam_execution')
                ->whereNull('revoked_at')
                ->count(),
        );
        $this->assertSame(
            1,
            DB::table('internal_exam_access_tokens')
                ->where('internal_exam_access_id', $access['id'])
                ->where('purpose', 'finished_result_read')
                ->whereNull('revoked_at')
                ->count(),
        );
    }

    public function test_remote_technical_abort_revokes_execution_without_result_token_or_inventory_refund(): void
    {
        $actor = $this->examActor();
        $course = $this->course($actor);
        $fixtures = $this->examFixtures($actor, $course);
        $service = app(InternalExamService::class);
        $tokens = app(InternalExamTokenService::class);

        $attempt = $service->createAttempt($actor['session_id'], $course['id'], 'theory', 'pl', (string) Str::uuid7());
        $access = $service->createAccess(
            $actor['session_id'],
            $attempt['id'],
            'remote_link',
            null,
            null,
            CarbonImmutable::now()->addMinutes(90),
            (string) Str::uuid7(),
        );
        $execution = (string) $access['one_time_remote_token'];
        $service->startRemote($execution, $access['id'], (string) Str::uuid7());

        $aborted = $service->technicalAbort(
            $actor['session_id'],
            $attempt['id'],
            'remote client failure',
            (string) Str::uuid7(),
        );

        $this->assertSame('technical_abort', $aborted['status']);
        $invalid = $this->captureDomainException(fn () => $tokens->verify($execution, 'exam_execution'));
        $this->assertSame('INVALID_EXAM_ACCESS_TOKEN', $invalid->machineCode);
        $this->assertSame(
            0,
            DB::table('internal_exam_access_tokens')
                ->where('internal_exam_access_id', $access['id'])
                ->where('purpose', 'finished_result_read')
                ->whereNull('revoked_at')
                ->count(),
        );
        $this->assertSame('consumed', DB::table('internal_exam_inventory_entries')->where('id', $fixtures['inventory_id'])->value('current_state'));
        $this->assertSame('consumed', DB::table('internal_exam_reservations')->where('internal_exam_attempt_id', $attempt['id'])->value('status'));
        $this->assertDatabaseCount('internal_exam_results', 0);
    }

    public function test_http_remote_exam_secret_responses_are_nonreplayable_and_bearer_lifecycle_is_scoped(): void
    {
        Mail::fake();

        $actor = $this->examActor();
        $course = $this->course($actor);
        $fixtures = $this->examFixtures($actor, $course);

        $attemptKey = (string) Str::uuid7();
        $attemptResponse = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $attemptKey)
            ->postJson("/api/v1/course-enrollments/{$course['id']}/internal-exam-attempts", [
                'exam_part' => 'theory',
                'language_code' => 'pl',
            ]);
        $attemptResponse->assertCreated();
        $attemptId = (string) $attemptResponse->json('id');
        $this->assertSame('created', $attemptResponse->json('status'));

        $accessKey = (string) Str::uuid7();
        $accessResponse = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $accessKey)
            ->postJson("/api/v1/internal-exam-attempts/{$attemptId}/accesses", [
                'mode' => 'remote_link',
            ]);
        $accessResponse->assertCreated()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $accessId = (string) $accessResponse->json('id');
        $firstUrl = (string) $accessResponse->json('one_time_remote_url');
        $this->assertStringStartsWith('https://learn.example.test/internal-exam#exam_access_token=', $firstUrl);
        $firstToken = $this->tokenFromOneTimeUrl($firstUrl);

        $accessReplay = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $accessKey)
            ->postJson("/api/v1/internal-exam-attempts/{$attemptId}/accesses", [
                'mode' => 'remote_link',
            ]);
        $accessReplay->assertCreated();
        $this->assertSame($accessId, $accessReplay->json('id'));
        $this->assertNull($accessReplay->json('one_time_remote_url'));
        $this->assertSame(1, DB::table('internal_exam_access_tokens')->where('internal_exam_access_id', $accessId)->count());

        $sendKey = (string) Str::uuid7();
        $sendResponse = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $sendKey)
            ->postJson("/api/v1/internal-exam-accesses/{$accessId}/send");
        $sendResponse->assertStatus(202)
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $secondUrl = (string) $sendResponse->json('one_time_remote_url');
        $secondToken = $this->tokenFromOneTimeUrl($secondUrl);
        $this->assertNotSame($firstToken, $secondToken);
        Mail::assertSent(InternalExamAccessLinkMail::class, function (InternalExamAccessLinkMail $mail) use ($secondUrl): bool {
            return $mail->hasTo('anna.exam@example.test')
                && $mail->candidateName === 'Anna Egzamin'
                && $mail->examUrl === $secondUrl;
        });
        Mail::assertSentCount(1);

        $sendReplay = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $sendKey)
            ->postJson("/api/v1/internal-exam-accesses/{$accessId}/send");
        $sendReplay->assertStatus(202);
        $this->assertNull($sendReplay->json('one_time_remote_url'));
        $this->assertSame(2, DB::table('internal_exam_access_tokens')->where('internal_exam_access_id', $accessId)->count());
        Mail::assertSentCount(1);

        $oldToken = $this->captureDomainException(
            fn () => app(InternalExamTokenService::class)->verify($firstToken, 'exam_execution'),
        );
        $this->assertSame('INVALID_EXAM_ACCESS_TOKEN', $oldToken->machineCode);

        $staffStart = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson("/api/v1/internal-exam-accesses/{$accessId}/start");
        $staffStart->assertStatus(409)->assertJsonPath('error.code', 'STATION_AUTH_REQUIRED');
        $this->assertSame('reserved', DB::table('internal_exam_inventory_entries')->where('id', $fixtures['inventory_id'])->value('current_state'));

        $startKey = (string) Str::uuid7();
        $startResponse = $this->withHeader('Authorization', 'Bearer '.$secondToken)
            ->withHeader('Idempotency-Key', $startKey)
            ->postJson("/api/v1/internal-exam-accesses/{$accessId}/start");
        $startResponse->assertOk();
        $this->assertSame('in_progress', $startResponse->json('status'));
        $this->assertSame('consumed', DB::table('internal_exam_inventory_entries')->where('id', $fixtures['inventory_id'])->value('current_state'));

        $startReplay = $this->withHeader('Authorization', 'Bearer '.$secondToken)
            ->withHeader('Idempotency-Key', $startKey)
            ->postJson("/api/v1/internal-exam-accesses/{$accessId}/start");
        $startReplay->assertOk();
        $this->assertSame('in_progress', $startReplay->json('status'));
        $this->assertSame(
            1,
            DB::table('internal_exam_inventory_ledger_entries')
                ->where('internal_exam_attempt_id', $attemptId)
                ->where('event_type', 'unit_consumed')
                ->count(),
        );

        $submitKey = (string) Str::uuid7();
        $answers = [
            ['ordinal' => 1, 'answer' => 'A'],
            ['ordinal' => 2, 'answer' => true],
        ];
        $submitResponse = $this->withHeader('Authorization', 'Bearer '.$secondToken)
            ->withHeader('Idempotency-Key', $submitKey)
            ->postJson("/api/v1/internal-exam-attempts/{$attemptId}/submit", ['answers' => $answers]);
        $submitResponse->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertTrue($submitResponse->json('passed'));
        $resultUrl = (string) $submitResponse->json('one_time_result_url');
        $resultToken = $this->tokenFromOneTimeUrl($resultUrl);

        $submitReplay = $this->withHeader('Authorization', 'Bearer '.$secondToken)
            ->withHeader('Idempotency-Key', $submitKey)
            ->postJson("/api/v1/internal-exam-attempts/{$attemptId}/submit", ['answers' => $answers]);
        $submitReplay->assertOk();
        $this->assertTrue($submitReplay->json('passed'));
        $this->assertNull($submitReplay->json('one_time_result_url'));
        $this->assertSame(
            1,
            DB::table('internal_exam_access_tokens')
                ->where('internal_exam_access_id', $accessId)
                ->where('purpose', 'finished_result_read')
                ->count(),
        );

        $resultResponse = $this->withHeader('Authorization', 'Bearer '.$resultToken)
            ->getJson("/api/v1/internal-exam-attempts/{$attemptId}/result");
        $resultResponse->assertOk();
        $this->assertTrue($resultResponse->json('passed'));

        $questionsResponse = $this->withHeader('Authorization', 'Bearer '.$resultToken)
            ->getJson("/api/v1/internal-exam-attempts/{$attemptId}/questions");
        $questionsResponse->assertOk()->assertJsonCount(2);
        $this->assertSame('A', $questionsResponse->json('0.candidate_answer'));

        $resultCannotStart = $this->withHeader('Authorization', 'Bearer '.$resultToken)
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson("/api/v1/internal-exam-accesses/{$accessId}/start");
        $resultCannotStart->assertStatus(401)->assertJsonPath('error.code', 'INVALID_EXAM_ACCESS_TOKEN');

        $invalidAuthorizationDoesNotFallBackToSession = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Authorization', 'Basic not-an-exam-token')
            ->getJson("/api/v1/internal-exam-attempts/{$attemptId}/result");
        $invalidAuthorizationDoesNotFallBackToSession
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'INVALID_EXAM_ACCESS_TOKEN');

        $safeSnapshots = DB::table('idempotency_records')
            ->where('organization_id', $actor['organization_id'])
            ->pluck('safe_response_snapshot')
            ->implode('|');
        $this->assertStringNotContainsString($firstToken, $safeSnapshots);
        $this->assertStringNotContainsString($secondToken, $safeSnapshots);
        $this->assertStringNotContainsString($resultToken, $safeSnapshots);
    }

    public function test_remote_email_delivery_requires_snapshot_email_before_rotating_token(): void
    {
        Mail::fake();

        $actor = $this->examActor();
        $course = $this->course($actor);
        $this->examFixtures($actor, $course);
        $service = app(InternalExamService::class);

        $attempt = $service->createAttempt(
            $actor['session_id'],
            $course['id'],
            'theory',
            'pl',
            (string) Str::uuid7(),
        );
        $access = $service->createAccess(
            $actor['session_id'],
            $attempt['id'],
            'remote_link',
            null,
            null,
            CarbonImmutable::now()->addMinutes(90),
            (string) Str::uuid7(),
        );

        $service->editCandidateSnapshot(
            $actor['session_id'],
            $attempt['id'],
            ['contact_email' => null],
            '"v1"',
        );

        $beforeTokenCount = DB::table('internal_exam_access_tokens')
            ->where('internal_exam_access_id', $access['id'])
            ->count();

        $response = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson("/api/v1/internal-exam-accesses/{$access['id']}/send");

        $response
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');
        $this->assertSame(
            $beforeTokenCount,
            DB::table('internal_exam_access_tokens')
                ->where('internal_exam_access_id', $access['id'])
                ->count(),
        );
        $this->assertSame(
            'ready',
            DB::table('internal_exam_accesses')->where('id', $access['id'])->value('status'),
        );
        Mail::assertNothingSent();
    }

    public function test_remote_email_transport_failure_revokes_secret_and_same_key_retries_safely(): void
    {
        $actor = $this->examActor();
        $course = $this->course($actor);
        $this->examFixtures($actor, $course);
        $service = app(InternalExamService::class);

        $attempt = $service->createAttempt(
            $actor['session_id'],
            $course['id'],
            'theory',
            'pl',
            (string) Str::uuid7(),
        );
        $access = $service->createAccess(
            $actor['session_id'],
            $attempt['id'],
            'remote_link',
            null,
            null,
            CarbonImmutable::now()->addMinutes(90),
            (string) Str::uuid7(),
        );

        $sendKey = (string) Str::uuid7();

        $mailSendCalls = 0;
        $deliveredMail = null;
        Mail::shouldReceive('to')
            ->twice()
            ->with('anna.exam@example.test')
            ->andReturnSelf();
        Mail::shouldReceive('send')
            ->twice()
            ->andReturnUsing(function (InternalExamAccessLinkMail $mail) use (&$mailSendCalls, &$deliveredMail): void {
                $mailSendCalls++;
                if ($mailSendCalls === 1) {
                    throw new \RuntimeException('smtp unavailable');
                }

                $deliveredMail = $mail;
            });

        $failed = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $sendKey)
            ->postJson("/api/v1/internal-exam-accesses/{$access['id']}/send");

        $failed->assertStatus(500);

        $record = DB::table('idempotency_records')
            ->where('organization_id', $actor['organization_id'])
            ->where('operation_key', 'internal_exams.access.send')
            ->where('idempotency_key', $sendKey)
            ->firstOrFail();
        $this->assertSame('delivery_failed', $record->status);
        $this->assertNull($record->completed_at);
        $this->assertSame(
            0,
            DB::table('internal_exam_access_tokens')
                ->where('internal_exam_access_id', $access['id'])
                ->where('purpose', 'exam_execution')
                ->whereNull('revoked_at')
                ->count(),
        );
        $this->assertSame(
            'ready',
            DB::table('internal_exam_accesses')->where('id', $access['id'])->value('status'),
        );
        $this->assertSame(
            1,
            DB::table('audit_logs')
                ->where('action', 'internal_exam.access.delivery_failed')
                ->where('entity_id', $access['id'])
                ->count(),
        );
        $this->assertSame(
            0,
            DB::table('audit_logs')
                ->where('action', 'internal_exam.access.sent')
                ->where('entity_id', $access['id'])
                ->count(),
        );

        $retried = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $sendKey)
            ->postJson("/api/v1/internal-exam-accesses/{$access['id']}/send");

        $retried->assertStatus(202);
        $retryUrl = (string) $retried->json('one_time_remote_url');
        $retryToken = $this->tokenFromOneTimeUrl($retryUrl);
        $this->assertSame(2, $mailSendCalls);
        $this->assertInstanceOf(InternalExamAccessLinkMail::class, $deliveredMail);
        $this->assertSame('Anna Egzamin', $deliveredMail->candidateName);
        $this->assertSame($retryUrl, $deliveredMail->examUrl);

        $record = DB::table('idempotency_records')->where('id', $record->id)->firstOrFail();
        $this->assertSame('completed', $record->status);
        $this->assertNotNull($record->completed_at);
        $this->assertSame(
            1,
            DB::table('internal_exam_access_tokens')
                ->where('internal_exam_access_id', $access['id'])
                ->where('purpose', 'exam_execution')
                ->whereNull('revoked_at')
                ->count(),
        );
        $this->assertSame(
            'delivered_or_assigned',
            DB::table('internal_exam_accesses')->where('id', $access['id'])->value('status'),
        );
        $this->assertSame(
            1,
            DB::table('audit_logs')
                ->where('action', 'internal_exam.access.sent')
                ->where('entity_id', $access['id'])
                ->count(),
        );

        $safeSnapshot = (string) DB::table('idempotency_records')->where('id', $record->id)->value('safe_response_snapshot');
        $this->assertStringNotContainsString($retryToken, $safeSnapshot);

        $replay = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $sendKey)
            ->postJson("/api/v1/internal-exam-accesses/{$access['id']}/send");

        $replay->assertStatus(202);
        $this->assertNull($replay->json('one_time_remote_url'));
        $this->assertSame(2, $mailSendCalls);
        $this->assertSame(
            3,
            DB::table('internal_exam_access_tokens')
                ->where('internal_exam_access_id', $access['id'])
                ->where('purpose', 'exam_execution')
                ->count(),
        );
    }

    public function test_stale_prepared_remote_email_delivery_recovers_same_key_with_fresh_secret(): void
    {
        Mail::fake();
        config()->set('internal_exams.remote_delivery_prepare_lease_seconds', 300);

        $actor = $this->examActor();
        $course = $this->course($actor);
        $this->examFixtures($actor, $course);
        $service = app(InternalExamService::class);
        $idempotency = app(ResourceIdempotency::class);

        $attempt = $service->createAttempt(
            $actor['session_id'],
            $course['id'],
            'theory',
            'pl',
            (string) Str::uuid7(),
        );
        $access = $service->createAccess(
            $actor['session_id'],
            $attempt['id'],
            'remote_link',
            null,
            null,
            CarbonImmutable::now()->addMinutes(90),
            (string) Str::uuid7(),
        );

        $key = (string) Str::uuid7();
        $oldRawToken = null;
        $preparedTokenId = null;
        $idempotency->prepareRetryableSecretDelivery(
            $actor['organization_id'],
            'internal_exams.access.send',
            $key,
            ['access_id' => $access['id']],
            function () use ($service, $actor, $access, &$oldRawToken, &$preparedTokenId): array {
                $prepared = $service->prepareRemoteEmailDelivery($actor['session_id'], $access['id']);
                $oldRawToken = (string) $prepared['one_time_remote_token'];
                $preparedTokenId = (string) $prepared['delivery_token_id'];

                return [
                    'status' => 202,
                    'resource_type' => 'internal_exam_access',
                    'resource_id' => (string) $access['id'],
                    'body' => ['id' => (string) $access['id']],
                    'replay_body' => ['id' => (string) $access['id'], 'one_time_remote_url' => null],
                    'delivery_reference' => $preparedTokenId,
                ];
            },
            fn (string $deliveryReference): bool => $service->recoverStaleRemoteEmailDelivery(
                $actor['session_id'],
                (string) $access['id'],
                $deliveryReference,
                (string) Str::uuid7(),
            ),
            300,
        );

        $this->assertIsString($oldRawToken);
        $this->assertIsString($preparedTokenId);

        $inFlight = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $key)
            ->postJson("/api/v1/internal-exam-accesses/{$access['id']}/send");
        $inFlight
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'RESOURCE_VERSION_CONFLICT');
        Mail::assertNothingSent();

        $record = DB::table('idempotency_records')
            ->where('organization_id', $actor['organization_id'])
            ->where('operation_key', 'internal_exams.access.send')
            ->where('idempotency_key', $key)
            ->firstOrFail();
        $snapshot = json_decode((string) $record->safe_response_snapshot, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($preparedTokenId, $snapshot['_delivery']['reference'] ?? null);
        $snapshot['_delivery']['prepared_at'] = CarbonImmutable::now()->subMinutes(10)->toIso8601String();
        DB::table('idempotency_records')->where('id', $record->id)->update([
            'safe_response_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
        ]);

        $recovered = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $key)
            ->postJson("/api/v1/internal-exam-accesses/{$access['id']}/send");
        $recovered->assertStatus(202);
        $freshUrl = (string) $recovered->json('one_time_remote_url');
        $freshToken = $this->tokenFromOneTimeUrl($freshUrl);
        $this->assertNotSame($oldRawToken, $freshToken);

        Mail::assertSent(InternalExamAccessLinkMail::class, function (InternalExamAccessLinkMail $mail) use ($freshUrl): bool {
            return $mail->hasTo('anna.exam@example.test') && $mail->examUrl === $freshUrl;
        });
        Mail::assertSentCount(1);

        $old = $this->captureDomainException(
            fn () => app(InternalExamTokenService::class)->verify((string) $oldRawToken, 'exam_execution'),
        );
        $this->assertSame('INVALID_EXAM_ACCESS_TOKEN', $old->machineCode);
        $this->assertSame(
            (string) $access['id'],
            app(InternalExamTokenService::class)->verify($freshToken, 'exam_execution')['access_id'],
        );

        $record = DB::table('idempotency_records')->where('id', $record->id)->firstOrFail();
        $this->assertSame('completed', $record->status);
        $safe = (string) $record->safe_response_snapshot;
        $this->assertStringNotContainsString((string) $oldRawToken, $safe);
        $this->assertStringNotContainsString($freshToken, $safe);
        $this->assertSame(
            1,
            DB::table('audit_logs')
                ->where('action', 'internal_exam.access.delivery_failed')
                ->where('entity_id', $access['id'])
                ->where('reason', 'delivery_prepare_lease_expired')
                ->count(),
        );
        $this->assertSame(
            1,
            DB::table('audit_logs')
                ->where('action', 'internal_exam.access.sent')
                ->where('entity_id', $access['id'])
                ->count(),
        );
    }

    public function test_stale_prepared_delivery_does_not_revoke_newer_successful_resend(): void
    {
        Mail::fake();
        config()->set('internal_exams.remote_delivery_prepare_lease_seconds', 300);

        $actor = $this->examActor();
        $course = $this->course($actor);
        $this->examFixtures($actor, $course);
        $service = app(InternalExamService::class);
        $idempotency = app(ResourceIdempotency::class);

        $attempt = $service->createAttempt(
            $actor['session_id'],
            $course['id'],
            'theory',
            'pl',
            (string) Str::uuid7(),
        );
        $access = $service->createAccess(
            $actor['session_id'],
            $attempt['id'],
            'remote_link',
            null,
            null,
            CarbonImmutable::now()->addMinutes(90),
            (string) Str::uuid7(),
        );

        $staleKey = (string) Str::uuid7();
        $staleTokenId = null;
        $idempotency->prepareRetryableSecretDelivery(
            $actor['organization_id'],
            'internal_exams.access.send',
            $staleKey,
            ['access_id' => $access['id']],
            function () use ($service, $actor, $access, &$staleTokenId): array {
                $prepared = $service->prepareRemoteEmailDelivery($actor['session_id'], $access['id']);
                $staleTokenId = (string) $prepared['delivery_token_id'];

                return [
                    'status' => 202,
                    'resource_type' => 'internal_exam_access',
                    'resource_id' => (string) $access['id'],
                    'body' => ['id' => (string) $access['id']],
                    'replay_body' => ['id' => (string) $access['id'], 'one_time_remote_url' => null],
                    'delivery_reference' => $staleTokenId,
                ];
            },
            fn (string $deliveryReference): bool => $service->recoverStaleRemoteEmailDelivery(
                $actor['session_id'],
                (string) $access['id'],
                $deliveryReference,
                (string) Str::uuid7(),
            ),
            300,
        );
        $this->assertIsString($staleTokenId);

        $newKey = (string) Str::uuid7();
        $newer = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $newKey)
            ->postJson("/api/v1/internal-exam-accesses/{$access['id']}/send");
        $newer->assertStatus(202);
        $newerUrl = (string) $newer->json('one_time_remote_url');
        $newerToken = $this->tokenFromOneTimeUrl($newerUrl);
        Mail::assertSentCount(1);

        $staleRecord = DB::table('idempotency_records')
            ->where('organization_id', $actor['organization_id'])
            ->where('operation_key', 'internal_exams.access.send')
            ->where('idempotency_key', $staleKey)
            ->firstOrFail();
        $snapshot = json_decode((string) $staleRecord->safe_response_snapshot, true, 512, JSON_THROW_ON_ERROR);
        $snapshot['_delivery']['prepared_at'] = CarbonImmutable::now()->subMinutes(10)->toIso8601String();
        DB::table('idempotency_records')->where('id', $staleRecord->id)->update([
            'safe_response_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
        ]);

        $staleRetry = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $staleKey)
            ->postJson("/api/v1/internal-exam-accesses/{$access['id']}/send");
        $staleRetry
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'RESOURCE_VERSION_CONFLICT');

        $staleRecord = DB::table('idempotency_records')->where('id', $staleRecord->id)->firstOrFail();
        $this->assertSame('delivery_superseded', $staleRecord->status);
        Mail::assertSentCount(1);
        $this->assertSame(
            (string) $access['id'],
            app(InternalExamTokenService::class)->verify($newerToken, 'exam_execution')['access_id'],
        );
        $this->assertSame(
            1,
            DB::table('internal_exam_access_tokens')
                ->where('internal_exam_access_id', $access['id'])
                ->where('purpose', 'exam_execution')
                ->whereNull('revoked_at')
                ->count(),
        );
        $this->assertSame(
            0,
            DB::table('audit_logs')
                ->where('action', 'internal_exam.access.delivery_failed')
                ->where('entity_id', $access['id'])
                ->where('reason', 'delivery_prepare_lease_expired')
                ->count(),
        );
    }

    public function test_student_exam_filter_keeps_missing_practical_after_theory_pass_and_enforces_scope(): void
    {
        $actor = $this->examActor();
        $course = $this->completionCourse($actor, 60, 60);
        $session = ['auth_session_id' => $actor['session_id']];
        $url = '/api/v1/students?internal_exam_not_passed=true';
        $this->examFixtures($actor, $course);
        $station = $this->station($actor);
        $passed = $this->completeTheoryAttempt($actor, $course, $station, true);
        $this->assertTrue($passed['passed']);
        $this->withSession($session)->getJson($url.'&category=B&training_stage=unassigned')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $course['student_id']);
        $this->withSession($session)->getJson($url.'&category=C')->assertOk()->assertJsonPath('meta.total', 0);
        $this->withSession($session)->getJson($url.'&training_stage=training_completed')->assertOk()->assertJsonPath('meta.total', 0);
        $other = $this->examActor();
        $this->withSession(['auth_session_id' => $other['session_id']])->getJson($url)->assertOk()->assertJsonPath('meta.total', 0);
        foreach (['exams.view', 'courses.view'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, []);
            $this->withSession($session)->getJson($url)->assertForbidden();
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
    }

    public function test_case_timeline_keeps_instructor_changes_and_rechecks_directory_access(): void
    {
        $actor = $this->examActor();
        $session = ['auth_session_id' => $actor['session_id']];
        $course = $this->completionCourse($actor, 60, 60);
        $replacement = app(StaffService::class)->create($actor['session_id'], [
            'email' => 'replacement.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
            'first_name' => 'Anna',
            'last_name' => 'Zastępstwo',
            'staff_type_codes' => ['Instructor'],
            'category_ids' => [],
            'location_ids' => [],
        ], (string) Str::uuid7());
        $courses = app(CourseEnrollmentService::class);
        $courses->update($actor['session_id'], $course['id'], ['lead_instructor_id' => $replacement['id']], (string) Str::uuid7(), '"v1"');
        $url = "/api/v1/students/{$course['student_id']}?include_case_timeline=true&course_id={$course['id']}";
        FoundationSchema::grant($actor['membership_id'], 'staff.view', ['organization']);
        $this->withSession($session)->getJson($url)->assertOk()
            ->assertJsonPath('case_timeline.instructor_id', $replacement['id'])
            ->assertJsonFragment(['department' => 'courses', 'assignment_from' => null, 'assignment_to' => 'Jan Instruktor'])
            ->assertJsonFragment(['department' => 'courses', 'assignment_from' => 'Jan Instruktor', 'assignment_to' => 'Anna Zastępstwo', 'is_self' => true]);
        $courses->update($actor['session_id'], $course['id'], ['lead_instructor_id' => $course['lead_instructor_id']], (string) Str::uuid7(), '"v2"');
        $this->withSession($session)->getJson($url)->assertOk()
            ->assertJsonFragment(['assignment_from' => 'Anna Zastępstwo', 'assignment_to' => 'Jan Instruktor'])
            ->assertJsonFragment(['assignment_from' => 'Jan Instruktor', 'assignment_to' => 'Anna Zastępstwo']);
        FoundationSchema::grant($actor['membership_id'], 'staff.view', []);
        FoundationSchema::grant($actor['membership_id'], 'formal_documents.view', []);
        $hidden = $this->withSession($session)->getJson($url)->assertOk()
            ->assertJsonPath('case_timeline.documents_visible', false)
            ->assertJsonFragment(['assignment_from' => 'restricted', 'assignment_to' => 'restricted']);
        $this->assertStringNotContainsString('Jan Instruktor', (string) $hidden->getContent());
        $this->assertStringNotContainsString('Zastępstwo', (string) $hidden->getContent());
    }

    public function test_saved_balance_segment_tracks_payments_reversal_cancellation_and_access(): void
    {
        $actor = $this->examActor();
        $course = $this->completionCourse($actor, 60, 60);
        foreach (['student_finance.create_charge', 'student_finance.view', 'student_finance.record_payment', 'student_finance.reverse_payment', 'student_finance.cancel_charge', 'training_sessions.view'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $session = $actor['session_id'];
        $auth = ['auth_session_id' => $session];
        $student = $course['student_id'];
        $finance = app(StudentFinanceService::class);
        $amount = ['amount_minor' => 10000, 'currency' => 'PLN'];
        $charge = $finance->createCharge($session, $student, [
            'course_enrollment_id' => $course['id'], 'title' => 'Course', 'amount' => $amount,
        ], (string) Str::uuid7());
        $report = '/api/v1/students?course_progress=true&course_balance=';
        $views = '/api/v1/private-views/progress';
        $snapshot = $this->withSession($auth)->getJson($views)->assertOk()->json();
        $filters = [
            'location_id' => '', 'lead_instructor_id' => '', 'category' => '', 'training_stage' => '',
            'progress_condition' => '', 'without_next_lesson' => false, 'no_attendance_since' => '', 'next_lesson_by' => '',
        ];
        $snapshot['items'] = [
            ['name' => 'Legacy', 'filters' => $filters],
            ['name' => 'Debt', 'filters' => $filters + ['course_balance' => 'outstanding']],
        ];
        $this->withSession($auth)->putJson($views, $snapshot)->assertOk()->assertJsonCount(2, 'items');
        $payment = $finance->recordPayment($session, $student, [
            'charge_id' => $charge['id'], 'amount' => $amount, 'paid_at' => now()->toIso8601String(),
        ], (string) Str::uuid7());
        $this->withSession($auth)->getJson($report.'settled')->assertOk()->assertJsonPath('meta.total', 1);
        $this->withSession($auth)->getJson($report.'outstanding')->assertOk()->assertJsonPath('meta.total', 0);
        $finance->reversePayment($session, $student, $payment['id'], 'Correction', (string) Str::uuid7());
        $this->withSession($auth)->getJson($report.'outstanding')->assertOk()->assertJsonPath('meta.total', 1);
        $finance->cancelCharge($session, $student, $charge['id'], 'Correction', (string) Str::uuid7());
        $this->withSession($auth)->getJson($report.'uncharged')->assertOk()->assertJsonPath('meta.total', 1);
        FoundationSchema::grant($actor['membership_id'], 'student_finance.view', []);
        $this->withSession($auth)->getJson($views)->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.name', 'Legacy');
    }

    public function test_case_timeline_is_scoped_by_student_course_department_and_current_permissions(): void
    {
        $actor = $this->examActor();
        $session = ['auth_session_id' => $actor['session_id']];
        $course = $this->completionCourse($actor, 60, 60);
        $courses = app(CourseEnrollmentService::class);
        $second = $courses->create($actor['session_id'], $course['student_id'], [
            'training_type' => 'supplementary',
            'driving_category_code' => 'C',
            'pkk_number' => 'PKK-'.str_replace('-', '', (string) Str::uuid7()),
            'started_at' => '2026-09-15T08:00:00+02:00',
            'declared_theory_minutes' => 60,
            'declared_practical_minutes' => 0,
            'lead_instructor_id' => $course['lead_instructor_id'],
        ], (string) Str::uuid7());
        foreach (['student_finance.create_charge', 'student_finance.view', 'training_sessions.view'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        app(StudentFinanceService::class)->createCharge($actor['session_id'], $course['student_id'], [
            'course_enrollment_id' => $course['id'],
            'title' => 'Private charge title',
            'amount' => ['amount_minor' => 10000, 'currency' => 'PLN'],
        ], (string) Str::uuid7());
        $courses->changeStage($actor['session_id'], $course['id'], 'theory', 'Start theory', (string) Str::uuid7(), '"v1"');
        $report = '/api/v1/students?course_progress=true&per_page=1';
        $debt = $report.'&course_balance=outstanding';
        $this->withSession($session)->getJson($debt.'&training_stage=theory&progress_condition=no_attendance')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.course_id', $course['id']);
        $this->withSession($session)->getJson($debt.'&category=C')->assertOk()->assertJsonPath('meta.total', 0);
        $this->withSession($session)->getJson($report.'&course_balance=uncharged')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.course_id', $second['id']);
        $this->withSession($session)->getJson($report.'&course_balance=settled')->assertOk()->assertJsonPath('meta.total', 0);
        $this->withSession($session)->getJson($report.'&course_balance=unknown')->assertStatus(422);
        $this->withSession($session)->getJson($report.'&contact_on=2026-09-10')->assertForbidden();
        $this->withSession($session)->getJson($report.'&exam_result=theory_failed')->assertOk()->assertJsonPath('meta.total', 0);
        $base = "/api/v1/students/{$course['student_id']}";
        $this->withSession($session)->getJson($base)->assertOk()->assertJsonMissingPath('case_timeline');
        $url = $base.'?include_case_timeline=true&course_id=';
        $first = $url.$course['id'];
        $response = $this->withSession($session)->getJson($first)->assertOk()
            ->assertJsonPath('case_timeline.stage', 'theory')
            ->assertJsonPath('case_timeline.sales_visible', false)
            ->assertJsonPath('case_timeline.open_charges', 1)
            ->assertJsonCount(4, 'case_timeline.blockers')
            ->assertJsonCount(3, 'case_timeline.events')
            ->assertJsonFragment(['from' => 'unassigned', 'to' => 'theory', 'reason' => 'Start theory'])
            ->assertJsonFragment(['department' => 'finance', 'type' => 'charged']);
        $this->assertStringNotContainsString('Private charge title', (string) $response->getContent());
        $this->withSession($session)->getJson($url.$second['id'])->assertOk()
            ->assertJsonPath('case_timeline.open_charges', 0)
            ->assertJsonPath('case_timeline.stage', 'unassigned')
            ->assertJsonCount(1, 'case_timeline.events');
        $other = $this->examActor();
        $foreign = $this->completionCourse($other, 60, 0);
        $this->withSession($session)->getJson($url.$foreign['id'])->assertNotFound();
        $this->withSession(['auth_session_id' => $other['session_id']])->getJson($first)->assertNotFound();
        FoundationSchema::grant($actor['membership_id'], 'student_finance.view', []);
        $this->withSession($session)->getJson($debt)->assertForbidden();
        FoundationSchema::grant($actor['membership_id'], 'exams.results.view', []);
        $this->withSession($session)->getJson($report.'&exam_result=theory_passed')->assertForbidden();
        FoundationSchema::grant($actor['membership_id'], 'exams.view', []);
        $this->withSession($session)->getJson($first)->assertOk()
            ->assertJsonPath('case_timeline.open_charges', null)
            ->assertJsonPath('case_timeline.blockers', null)
            ->assertJsonCount(2, 'case_timeline.events');
        FoundationSchema::grant($actor['membership_id'], 'courses.view', []);
        $this->withSession($session)->getJson($first)->assertForbidden();
    }

    public function test_case_timeline_includes_training_and_exam_events_only_with_independent_grants(): void
    {
        $actor = $this->examActor();
        $course = $this->completionCourse($actor, 60, 60);
        foreach (['training_sessions.view', 'training_sessions.create', 'training_sessions.edit'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }

        $training = app(TrainingSessionService::class);
        $session = $training->create($actor['session_id'], $course['id'], [
            'session_type' => 'practical',
            'starts_at' => '2026-09-16T08:00:00+02:00',
            'ends_at' => '2026-09-16T09:00:00+02:00',
            'instructor_id' => $course['lead_instructor_id'],
        ], (string) Str::uuid7());
        $attendance = $training->recordAttendance(
            $actor['session_id'], $session['id'], 'present', (string) Str::uuid7(), '"v1"',
        );
        $training->complete(
            $actor['session_id'], $session['id'], (string) Str::uuid7(), '"v'.(int) $attendance['session_version'].'"',
        );

        $this->examFixtures($actor, $course, 'theory');
        $examService = app(InternalExamService::class);
        $attempt = $examService->createAttempt(
            $actor['session_id'], $course['id'], 'theory', 'pl', (string) Str::uuid7(),
        );
        $station = $this->station($actor);
        $access = $examService->createAccess(
            $actor['session_id'], $attempt['id'], 'assigned_exam_station', $station, null, null, (string) Str::uuid7(),
        );
        $examService->startLocal(
            $actor['session_id'], $access['id'], $this->stationCredential($station), (string) Str::uuid7(),
        );
        $result = $examService->submitAsStaff($actor['session_id'], $attempt['id'], [
            ['ordinal' => 1, 'answer' => 'A'],
            ['ordinal' => 2, 'answer' => true],
        ], (string) Str::uuid7());
        $this->assertTrue($result['passed']);
        $resultId = (string) DB::table('internal_exam_results')
            ->where('organization_id', $actor['organization_id'])
            ->where('internal_exam_attempt_id', $attempt['id'])
            ->value('id');

        $url = "/api/v1/students/{$course['student_id']}?include_case_timeline=true&course_id={$course['id']}";
        $visible = $this->withSession(['auth_session_id' => $actor['session_id']])->getJson($url)->assertOk()
            ->assertJsonPath('case_timeline.training_visible', true)
            ->assertJsonPath('case_timeline.exams_visible', true)
            ->assertJsonPath('case_timeline.exam_results_visible', true)
            ->assertJsonFragment(['department' => 'training', 'type' => 'session_scheduled', 'session_type' => 'practical', 'duration_minutes' => 60])
            ->assertJsonFragment(['department' => 'training', 'type' => 'attendance_confirmed', 'to' => 'present'])
            ->assertJsonFragment(['department' => 'training', 'type' => 'session_completed'])
            ->assertJsonFragment(['id' => 'exams:exam_attempt_created:'.$attempt['id'], 'department' => 'exams', 'type' => 'exam_attempt_created', 'exam_part' => 'theory', 'attempt_sequence' => 1])
            ->assertJsonFragment(['id' => 'exams:exam_result:'.$resultId, 'department' => 'exams', 'type' => 'exam_result', 'exam_passed' => true]);

        FoundationSchema::grant($actor['membership_id'], 'training_sessions.view', []);
        $this->withSession(['auth_session_id' => $actor['session_id']])->getJson($url)->assertOk()
            ->assertJsonPath('case_timeline.training_visible', false)
            ->assertJsonMissing(['department' => 'training'])
            ->assertJsonFragment(['department' => 'courses'])
            ->assertJsonPath('case_timeline.exams_visible', true);

        FoundationSchema::grant($actor['membership_id'], 'exams.results.view', []);
        $this->withSession(['auth_session_id' => $actor['session_id']])->getJson($url)->assertOk()
            ->assertJsonPath('case_timeline.exams_visible', true)
            ->assertJsonPath('case_timeline.exam_results_visible', false)
            ->assertJsonFragment(['department' => 'exams', 'type' => 'exam_attempt_created'])
            ->assertJsonMissing(['type' => 'exam_result']);

        FoundationSchema::grant($actor['membership_id'], 'exams.view', []);
        $this->withSession(['auth_session_id' => $actor['session_id']])->getJson($url)->assertOk()
            ->assertJsonPath('case_timeline.training_visible', false)
            ->assertJsonPath('case_timeline.exams_visible', false)
            ->assertJsonMissing(['department' => 'exams', 'type' => 'exam_attempt_created']);
    }

    public function test_course_completion_zero_requirement_is_atomic_and_http_idempotent(): void
    {
        $actor = $this->examActor();
        $course = $this->completionCourse($actor, 0, 0);
        $this->withSession(['auth_session_id' => $actor['session_id']])->getJson('/api/v1/students?internal_exam_not_passed=true')->assertOk()->assertJsonPath('meta.total', 0);
        $idempotencyKey = (string) Str::uuid7();

        $response = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeaders([
                'Idempotency-Key' => $idempotencyKey,
                'If-Match' => '"v1"',
            ])
            ->postJson("/api/v1/course-enrollments/{$course['id']}/stage-transitions", [
                'target_stage' => 'training_completed',
            ]);

        $response->assertOk()
            ->assertHeader('ETag', '"v2"')
            ->assertJsonPath('training_stage', 'training_completed')
            ->assertJsonPath('version', 2);

        $stored = DB::table('course_enrollments')->where('id', $course['id'])->firstOrFail();
        $this->assertNotNull($stored->completed_at);
        $this->assertSame('training_completed', $stored->training_stage);

        $replay = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeaders([
                'Idempotency-Key' => $idempotencyKey,
                'If-Match' => '"v1"',
            ])
            ->postJson("/api/v1/course-enrollments/{$course['id']}/stage-transitions", [
                'target_stage' => 'training_completed',
            ]);

        $replay->assertOk()
            ->assertHeader('ETag', '"v2"')
            ->assertJsonPath('training_stage', 'training_completed')
            ->assertJsonPath('version', 2);

        $this->assertSame(1, DB::table('course_enrollment_lifecycle_events')
            ->where('course_enrollment_id', $course['id'])
            ->where('event_type', 'completed')
            ->count());
        $this->assertSame(1, DB::table('audit_logs')
            ->where('entity_type', 'course_enrollment')
            ->where('entity_id', $course['id'])
            ->where('action', 'course.completed')
            ->count());
        $this->assertSame(1, DB::table('domain_events')
            ->where('aggregate_type', 'course_enrollment')
            ->where('aggregate_id', $course['id'])
            ->where('event_type', 'course.completed')
            ->count());
        $this->assertSame(1, DB::table('outbox_messages')
            ->where('aggregate_type', 'course_enrollment')
            ->where('aggregate_id', $course['id'])
            ->where('event_type', 'course.completed')
            ->count());
    }

    public function test_course_completion_requires_current_minutes_and_exam_evidence(): void
    {
        $actor = $this->examActor();
        $course = $this->completionCourse($actor, 60, 0);

        app(TrainingSessionService::class)->correctHours(
            $actor['session_id'],
            $course['id'],
            'theory',
            30,
            'partial current OSK theory',
            null,
            (string) Str::uuid7(),
            '"v1"',
        );

        $insufficient = $this->captureDomainException(fn () => app(CourseEnrollmentService::class)->changeStage(
            $actor['session_id'],
            $course['id'],
            'training_completed',
            null,
            (string) Str::uuid7(),
            '"v2"',
        ));
        $this->assertSame('RESOURCE_VERSION_CONFLICT', $insufficient->machineCode);
        $this->assertCompletionStillOpen($course['id'], 2);

        app(CourseEnrollmentService::class)->recognizeExternalTraining(
            $actor['session_id'],
            $course['id'],
            'theory',
            30,
            'OSK-OLD',
            'completion-theory-transfer',
            'recognized external theory',
            (string) Str::uuid7(),
            '"v2"',
        );

        $missingExam = $this->captureDomainException(fn () => app(CourseEnrollmentService::class)->changeStage(
            $actor['session_id'],
            $course['id'],
            'training_completed',
            null,
            (string) Str::uuid7(),
            '"v3"',
        ));
        $this->assertSame('RESOURCE_VERSION_CONFLICT', $missingExam->machineCode);
        $this->assertCompletionStillOpen($course['id'], 3);
    }

    public function test_passed_status_with_negative_result_does_not_count_as_course_credit(): void
    {
        $actor = $this->examActor();
        $course = $this->completionCourse($actor, 60, 0);
        $courses = app(CourseEnrollmentService::class);
        $courses->recognizeExternalTraining(
            $actor['session_id'],
            $course['id'],
            'theory',
            60,
            'OSK-OLD',
            'retry-theory-transfer',
            'recognized external theory',
            (string) Str::uuid7(),
            '"v1"',
        );

        $this->examFixtures($actor, $course);
        $station = $this->station($actor);
        $session = ['auth_session_id' => $actor['session_id']];
        $filter = '/api/v1/students?internal_exam_not_passed=true';
        $history = "/api/v1/course-enrollments/{$course['id']}/internal-exam-attempts";
        $failed = $this->completeTheoryAttempt($actor, $course, $station, false);
        $this->assertFalse($failed['passed']);
        // Simulate inconsistent legacy data without changing the recorded result.
        DB::table('internal_exam_attempts')->where('id', $failed['attempt_id'])->update(['status' => 'passed']);
        $this->withSession($session)->getJson($history)->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.id', $failed['attempt_id'])->assertJsonPath('0.status', 'passed')
            ->assertJsonPath('0.has_passing_evidence', false);
        $this->withSession($session)->getJson($filter)->assertOk()->assertJsonPath('data.0.id', $course['student_id']);
        $blocked = $this->captureDomainException(fn () => $courses->changeStage(
            $actor['session_id'],
            $course['id'],
            'training_completed',
            null,
            (string) Str::uuid7(),
            '"v2"',
        ));
        $this->assertSame('RESOURCE_VERSION_CONFLICT', $blocked->machineCode);
        $this->assertCompletionStillOpen($course['id'], 2);
    }

    public function test_progress_facts_are_unique_per_course_and_clear_after_completion_or_cancellation(): void
    {
        $actor = $this->examActor();
        $course = $this->completionCourse($actor, 60, 120);
        foreach (['training_sessions.view', 'training_sessions.create', 'training_sessions.edit', 'training_sessions.cancel'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $session = ['auth_session_id' => $actor['session_id']];
        $report = '/api/v1/students?course_progress=true';
        $unfinished = $report.'&progress_condition=unfinished';
        $missing = $report.'&progress_condition=no_attendance';
        $service = app(TrainingSessionService::class);
        $first = CarbonImmutable::now('Europe/Warsaw')->subWeek()->startOfDay()->addMinutes(15);
        $ids = [];
        foreach ([$first, $first->addDay()] as $start) {
            $lesson = $service->create($actor['session_id'], $course['id'], [
                'session_type' => 'practical',
                'starts_at' => $start->toIso8601String(),
                'ends_at' => $start->addHour()->toIso8601String(),
                'instructor_id' => $course['lead_instructor_id'],
                'display_name' => 'Office follow-up',
            ], (string) Str::uuid7());
            $ids[] = $lesson['id'];
        }

        $row = $this->withSession($session)->getJson($unfinished)->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.unfinished_count', 2)
            ->assertJsonPath('data.0.unfinished_instructor_id', $course['lead_instructor_id']);
        $this->assertSame($first->addHour()->getTimestamp(), CarbonImmutable::parse($row->json('data.0.oldest_unfinished_end'))->getTimestamp());
        $this->withSession($session)->getJson($unfinished)->assertOk()->assertJsonPath('data.0.unfinished_count', 2);
        $service->recordAttendance($actor['session_id'], $ids[0], 'present', (string) Str::uuid7(), '"v1"');
        $this->withSession($session)->getJson($missing)->assertOk()->assertJsonPath('meta.total', 1);
        $service->complete($actor['session_id'], $ids[0], (string) Str::uuid7(), '"v2"');
        $this->withSession($session)->getJson($missing)->assertOk()->assertJsonPath('meta.total', 0);
        $this->withSession($session)->getJson($report.'&no_attendance_since='.$first->toDateString())->assertOk()->assertJsonPath('meta.total', 0);
        $this->withSession($session)->getJson($report.'&no_attendance_since='.$first->addDay()->toDateString())->assertOk()->assertJsonPath('meta.total', 1);
        $this->withSession($session)->getJson($unfinished)->assertOk()->assertJsonPath('data.0.unfinished_count', 1);
        $service->cancel($actor['session_id'], $ids[1], 'Duplicate booking', (string) Str::uuid7());
        $this->withSession($session)->getJson($unfinished)->assertOk()->assertJsonPath('meta.total', 0);
        $this->withSession($session)->getJson($report)->assertOk()
            ->assertJsonPath('data.0.unfinished_count', 0)->assertJsonPath('data.0.oldest_unfinished_end', null)
            ->assertJsonPath('data.0.unfinished_instructor_id', null);
        FoundationSchema::grant($actor['membership_id'], 'training_sessions.view', []);
        $this->withSession($session)->getJson($unfinished)->assertForbidden();
    }

    public function test_progress_report_separates_interruption_and_stale_requirements_from_absence(): void
    {
        $actor = $this->examActor();
        $course = $this->completionCourse($actor, 60, 120);
        FoundationSchema::grant($actor['membership_id'], 'training_sessions.view', ['organization']);
        $session = ['auth_session_id' => $actor['session_id']];
        $report = '/api/v1/students?course_progress=true';
        $requirements = $report.'&progress_condition=requirements';
        $interrupted = $report.'&progress_condition=interrupted';
        $this->withSession($session)->getJson($requirements)->assertOk()->assertJsonPath('meta.total', 0);
        $this->withSession($session)->getJson($interrupted)->assertOk()->assertJsonPath('meta.total', 0);
        DB::table('course_enrollments')->where('id', $course['id'])->increment('requirements_revision');
        $this->withSession($session)->getJson($requirements)->assertOk()
            ->assertJsonPath('data.0.course_id', $course['id'])->assertJsonPath('data.0.hours', null);
        DB::table('course_enrollments')->where('id', $course['id'])->update(['interrupted_at' => now()]);
        $this->withSession($session)->getJson($report)->assertOk()->assertJsonPath('meta.total', 0);
        $this->withSession($session)->getJson($report.'&progress_condition=no_attendance')->assertOk()->assertJsonPath('meta.total', 0);
        $this->withSession($session)->getJson($interrupted)->assertOk()
            ->assertJsonPath('data.0.course_id', $course['id'])->assertJsonPath('data.0.hours', null);
        $this->withSession($session)->getJson($report.'&progress_condition=unknown')->assertUnprocessable();
        $this->withSession($session)->getJson($report.'&no_attendance_since=2099-02-31')->assertUnprocessable();
        $this->withSession($session)->getJson($report.'&without_next_lesson=true&next_lesson_by=2030-01-01')->assertUnprocessable();
    }

    public function test_office_report_picks_earliest_future_lesson_and_excludes_planned_courses_from_gap_filter(): void
    {
        $actor = $this->examActor();
        $course = $this->completionCourse($actor, 60, 120);
        foreach (['training_sessions.view', 'training_sessions.create'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $first = CarbonImmutable::now('Europe/Warsaw')->addWeek()->startOfDay()->addMinutes(15);
        foreach ([$first->addDay(), $first] as $start) {
            app(TrainingSessionService::class)->create($actor['session_id'], $course['id'], [
                'session_type' => 'practical',
                'starts_at' => $start->toIso8601String(),
                'ends_at' => $start->addHour()->toIso8601String(),
                'instructor_id' => $course['lead_instructor_id'],
                'display_name' => 'Report lesson',
            ], (string) Str::uuid7());
        }

        $session = ['auth_session_id' => $actor['session_id']];
        $report = '/api/v1/students?course_progress=true';
        $row = $this->withSession($session)->getJson($report)->assertOk()
            ->assertJsonPath('data.0.last_attendance', null)
            ->assertJsonPath('data.0.hours.totals.practical_minutes', 0);
        $this->assertSame($first->getTimestamp(), CarbonImmutable::parse($row->json('data.0.next_lesson'))->getTimestamp());
        $this->withSession($session)->getJson($report.'&next_lesson_by='.$first->subDay()->toDateString())->assertOk()->assertJsonPath('meta.total', 0);
        $this->withSession($session)->getJson($report.'&next_lesson_by='.$first->toDateString())->assertOk()->assertJsonPath('meta.total', 1);
        $this->withSession($session)->getJson($report.'&without_next_lesson=true')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_training_assessment_requires_all_three_scopes_and_keeps_plain_hours_independent(): void
    {
        $actor = $this->examActor();
        $course = $this->completionCourse($actor, 60, 120);
        $session = ['auth_session_id' => $actor['session_id']];
        $hours = "/api/v1/course-enrollments/{$course['id']}/training-hours";
        $report = '/api/v1/students?course_progress=true';
        $this->withSession($session)->getJson($report)->assertForbidden();
        $url = $hours.'?include_assessment=true';
        $this->withSession($session)->getJson($url)->assertForbidden();
        FoundationSchema::grant($actor['membership_id'], 'training_sessions.view', ['organization']);
        $this->withSession($session)->getJson($url)->assertOk()
            ->assertJsonPath('assessment.theory.remaining_minutes', 60)
            ->assertJsonPath('assessment.practical.remaining_minutes', 120)
            ->assertJsonPath('assessment.blockers', ['theory_minutes', 'practical_minutes', 'theory_exam', 'practical_exam']);
        $profile = $this->withSession($session)->getJson($url)->assertOk()->json();
        $this->withSession($session)->getJson($report.'&without_next_lesson=true')->assertOk()
            ->assertJsonPath('data.0.course_id', $course['id'])
            ->assertJsonPath('data.0.hours', $profile)
            ->assertJsonPath('data.0.next_lesson', null)
            ->assertJsonMissingPath('data.0.pesel');
        $this->withSession($session)->getJson($report.'&location_id='.(string) Str::uuid7())->assertOk()->assertJsonPath('meta.total', 0);
        $this->withSession($session)->getJson($report.'&lead_instructor_id='.(string) Str::uuid7())->assertOk()->assertJsonPath('meta.total', 0);
        foreach (['exams.view', 'courses.view', 'students.view'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, []);
            $this->withSession($session)->getJson($report)->assertForbidden();
            if ($permission !== 'students.view') {
                $this->withSession($session)->getJson($url)->assertForbidden();
            }
            $this->withSession($session)->getJson($hours)->assertOk()->assertJsonMissingPath('assessment');
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        FoundationSchema::grant($actor['membership_id'], 'training_sessions.view', ['own']);
        $this->withSession($session)->getJson($report)->assertForbidden();
        $other = $this->examActor();
        FoundationSchema::grant($other['membership_id'], 'training_sessions.view', ['organization']);
        $this->withSession(['auth_session_id' => $other['session_id']])->getJson($report)->assertOk()->assertJsonPath('meta.total', 0);
        $this->withSession(['auth_session_id' => $other['session_id']])->getJson($url)->assertNotFound();
    }

    public function test_failed_theory_retry_reconciles_course_history_filter_completion_and_consumption(): void
    {
        $actor = $this->examActor();
        $course = $this->completionCourse($actor, 60, 0);
        $courses = app(CourseEnrollmentService::class);
        $courses->recognizeExternalTraining(
            $actor['session_id'],
            $course['id'],
            'theory',
            60,
            'OSK-OLD',
            'retry-theory-transfer',
            'recognized external theory',
            (string) Str::uuid7(),
            '"v1"',
        );

        $fixtures = $this->examFixtures($actor, $course);
        $station = $this->station($actor);
        $session = ['auth_session_id' => $actor['session_id']];
        FoundationSchema::grant($actor['membership_id'], 'training_sessions.view', ['organization']);
        $assessment = "/api/v1/course-enrollments/{$course['id']}/training-hours?include_assessment=true";
        $filter = '/api/v1/students?internal_exam_not_passed=true';
        $history = "/api/v1/course-enrollments/{$course['id']}/internal-exam-attempts";
        $failed = $this->completeTheoryAttempt($actor, $course, $station, false);
        $this->assertFalse($failed['passed']);
        $results = '/api/v1/students?course_progress=true&exam_result=';
        $this->withSession($session)->getJson($results.'theory_failed')->assertOk()->assertJsonPath('data.0.course_id', $course['id']);
        $this->withSession($session)->getJson($results.'theory_passed')->assertOk()->assertJsonPath('meta.total', 0);
        $this->withSession($session)->getJson($history)->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.id', $failed['attempt_id'])->assertJsonPath('0.status', 'failed');
        $this->withSession($session)->getJson($filter)->assertOk()->assertJsonPath('data.0.id', $course['student_id']);
        $this->withSession($session)->getJson($assessment)->assertOk()
            ->assertJsonPath('recognized_external.theory_minutes', 60)
            ->assertJsonPath('assessment.theory.remaining_minutes', 0)
            ->assertJsonPath('assessment.blockers', ['theory_exam']);
        $blocked = $this->captureDomainException(fn () => $courses->changeStage(
            $actor['session_id'],
            $course['id'],
            'training_completed',
            null,
            (string) Str::uuid7(),
            '"v2"',
        ));
        $this->assertSame('RESOURCE_VERSION_CONFLICT', $blocked->machineCode);
        $this->assertCompletionStillOpen($course['id'], 2);

        $secondUnit = $this->grantInventory($actor);
        $passed = $this->completeTheoryAttempt($actor, $course, $station, true);
        $this->assertTrue($passed['passed']);
        $this->withSession($session)->getJson($results.'theory_failed')->assertOk()->assertJsonPath('meta.total', 0);
        $this->withSession($session)->getJson($results.'theory_passed')->assertOk()->assertJsonPath('data.0.course_id', $course['id']);
        $this->withSession($session)->getJson($history)->assertOk()->assertJsonCount(2)
            ->assertJsonPath('0.id', $passed['attempt_id'])->assertJsonPath('0.status', 'passed')
            ->assertJsonPath('0.has_passing_evidence', true)->assertJsonPath('1.has_passing_evidence', false)
            ->assertJsonPath('1.id', $failed['attempt_id'])->assertJsonPath('1.status', 'failed');
        $this->withSession($session)->getJson($filter)->assertOk()->assertJsonPath('meta.total', 0);
        $this->withSession($session)->getJson($assessment)->assertOk()->assertJsonPath('assessment.blockers', []);
        $completed = $courses->changeStage(
            $actor['session_id'],
            $course['id'],
            'training_completed',
            'passed on retry',
            (string) Str::uuid7(),
            '"v2"',
        );
        $this->assertSame('training_completed', $completed['training_stage']);
        foreach ([[$failed, $fixtures['inventory_id']], [$passed, $secondUnit]] as [$attempt, $unit]) {
            $this->assertSame([$unit], DB::table('internal_exam_inventory_ledger_entries')
                ->where('internal_exam_attempt_id', $attempt['attempt_id'])
                ->where('event_type', 'unit_consumed')
                ->pluck('internal_exam_inventory_entry_id')->all());
        }
    }

    public function test_course_completion_uses_still_passed_attempt_not_latest_management_status_across_requirement_supersession(): void
    {
        $actor = $this->examActor();
        $course = $this->completionCourse($actor, 60, 0);

        app(CourseEnrollmentService::class)->recognizeExternalTraining(
            $actor['session_id'],
            $course['id'],
            'theory',
            60,
            'OSK-OLD',
            'completion-theory-transfer-full',
            'recognized external theory',
            (string) Str::uuid7(),
            '"v1"',
        );

        $this->examFixtures($actor, $course);
        $station = $this->station($actor);

        $passed = $this->completeTheoryAttempt($actor, $course, $station, true);
        $this->grantInventory($actor);
        $failed = $this->completeTheoryAttempt($actor, $course, $station, false);

        $this->withSession(['auth_session_id' => $actor['session_id']])->getJson('/api/v1/students?internal_exam_not_passed=true')->assertOk()->assertJsonPath('meta.total', 0);
        $this->assertTrue($passed['passed']);
        $this->assertFalse($failed['passed']);
        $this->assertSame(
            'failed',
            DB::table('internal_exam_attempts')
                ->where('course_enrollment_id', $course['id'])
                ->orderByDesc('course_attempt_sequence')
                ->value('status'),
        );

        $passedRevision = (int) DB::table('internal_exam_attempts')
            ->where('id', $passed['attempt_id'])
            ->value('requirements_revision');

        app(CourseEnrollmentService::class)->updateRequirementContext(
            $actor['session_id'],
            $course['id'],
            ['evidence_reference' => 'requirements-reviewed-after-formal-pass'],
            (string) Str::uuid7(),
            '"v2"',
        );

        $currentProfile = DB::table('training_requirement_profiles')
            ->where('course_enrollment_id', $course['id'])
            ->whereNull('superseded_at')
            ->firstOrFail();
        $this->assertGreaterThan($passedRevision, (int) $currentProfile->requirements_revision);
        $this->assertTrue((bool) $currentProfile->internal_theory_exam_required);

        $completed = app(CourseEnrollmentService::class)->changeStage(
            $actor['session_id'],
            $course['id'],
            'training_completed',
            'formal requirements satisfied',
            (string) Str::uuid7(),
            '"v3"',
        );

        $this->assertSame('training_completed', $completed['training_stage']);
        $this->assertSame(4, $completed['version']);
        $this->assertNotNull(DB::table('course_enrollments')->where('id', $course['id'])->value('completed_at'));
        $this->assertSame('passed', DB::table('internal_exam_attempts')->where('id', $passed['attempt_id'])->value('status'));
        $this->assertSame('failed', DB::table('internal_exam_attempts')->where('id', $failed['attempt_id'])->value('status'));
    }

    public function test_course_completion_rejects_explicitly_invalidated_pass(): void
    {
        $actor = $this->examActor();
        $course = $this->completionCourse($actor, 60, 0);

        app(CourseEnrollmentService::class)->recognizeExternalTraining(
            $actor['session_id'],
            $course['id'],
            'theory',
            60,
            'OSK-OLD',
            'completion-invalidated-transfer',
            'recognized external theory',
            (string) Str::uuid7(),
            '"v1"',
        );

        $this->examFixtures($actor, $course);
        $station = $this->station($actor);
        $passed = $this->completeTheoryAttempt($actor, $course, $station, true);
        $this->withSession(['auth_session_id' => $actor['session_id']])->getJson('/api/v1/students?internal_exam_not_passed=true')->assertOk()->assertJsonPath('meta.total', 0);

        // A valid B pass cannot satisfy a separate course, even for the same person.
        $courses = app(CourseEnrollmentService::class);
        $second = $courses->create($actor['session_id'], $course['student_id'], [
            'training_type' => 'supplementary',
            'driving_category_code' => 'C',
            'pkk_number' => 'PKK-'.str_replace('-', '', (string) Str::uuid7()),
            'started_at' => '2026-09-15T08:00:00+02:00',
            'declared_theory_minutes' => 60,
            'declared_practical_minutes' => 0,
            'lead_instructor_id' => $course['lead_instructor_id'],
        ], (string) Str::uuid7());
        $url = '/api/v1/students?internal_exam_not_passed=true';
        $session = ['auth_session_id' => $actor['session_id']];
        $this->withSession($session)->getJson($url.'&category=B')->assertOk()->assertJsonPath('meta.total', 0);
        $this->withSession($session)->getJson($url.'&category=C')->assertOk()->assertJsonPath('data.0.id', $course['student_id']);
        FoundationSchema::grant($actor['membership_id'], 'training_sessions.view', ['organization']);
        $report = '/api/v1/students?course_progress=true';
        $this->withSession($session)->getJson($report.'&per_page=1')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 2)->assertJsonPath('meta.last_page', 2);
        $this->withSession($session)->getJson($report.'&category=B&training_stage=unassigned&lead_instructor_id='.$course['lead_instructor_id'])
            ->assertOk()->assertJsonPath('data.0.course_id', $course['id'])
            ->assertJsonPath('data.0.theory_attempts', 1)->assertJsonPath('data.0.hours.assessment.blockers', []);
        $this->withSession($session)->getJson($report.'&category=C')->assertOk()
            ->assertJsonPath('data.0.course_id', $second['id'])->assertJsonPath('data.0.theory_attempts', 0)
            ->assertJsonPath('data.0.hours.assessment.blockers', ['theory_minutes', 'theory_exam']);
        $this->withSession($session)->getJson($report.'&category=B&training_stage=practice')->assertOk()->assertJsonPath('meta.total', 0);
        FoundationSchema::grant($actor['membership_id'], 'courses.cancel', ['organization']);
        $courses->cancel($actor['session_id'], $second['id'], 'Second course cancelled', (string) Str::uuid7(), '"v1"');
        $this->withSession($session)->getJson($url)->assertOk()->assertJsonPath('meta.total', 0);

        $this->withSession($session)->getJson($report)->assertOk()->assertJsonPath('meta.total', 1);
        $this->invalidateCompletedAttempt($actor, $passed['attempt_id'], $passed['access_id']);

        $this->withSession(['auth_session_id' => $actor['session_id']])->getJson('/api/v1/students?internal_exam_not_passed=true')->assertOk()->assertJsonPath('meta.total', 1);
        $blocked = $this->captureDomainException(fn () => app(CourseEnrollmentService::class)->changeStage(
            $actor['session_id'],
            $course['id'],
            'training_completed',
            null,
            (string) Str::uuid7(),
            '"v2"',
        ));

        $this->assertSame('RESOURCE_VERSION_CONFLICT', $blocked->machineCode);
        $this->assertSame('invalidated', DB::table('internal_exam_attempts')->where('id', $passed['attempt_id'])->value('status'));
        $this->assertCompletionStillOpen($course['id'], 2);
    }

    public function test_course_completion_checks_required_practical_exam_independently(): void
    {
        $actor = $this->examActor();
        $course = $this->completionCourse($actor, 0, 60);

        $this->withSession(['auth_session_id' => $actor['session_id']])->getJson('/api/v1/students?internal_exam_not_passed=true')->assertOk()->assertJsonPath('meta.total', 1);
        app(CourseEnrollmentService::class)->recognizeExternalTraining(
            $actor['session_id'],
            $course['id'],
            'practical',
            60,
            'OSK-OLD',
            'completion-practical-transfer',
            'recognized external practical training',
            (string) Str::uuid7(),
            '"v1"',
        );

        $blocked = $this->captureDomainException(fn () => app(CourseEnrollmentService::class)->changeStage(
            $actor['session_id'],
            $course['id'],
            'training_completed',
            null,
            (string) Str::uuid7(),
            '"v2"',
        ));

        $this->assertSame('RESOURCE_VERSION_CONFLICT', $blocked->machineCode);
        $this->assertCompletionStillOpen($course['id'], 2);
    }

    /**
     * @param  array{organization_id:string,user_id:string,membership_id:string,session_id:string}  $actor
     * @return array<string,mixed>
     */
    private function completionCourse(array $actor, int $theoryMinutes, int $practicalMinutes): array
    {
        $student = app(StudentService::class)->create($actor['session_id'], [
            'first_name' => 'Anna',
            'last_name' => 'Completion',
            'contact_email' => 'anna.completion@example.test',
            'pesel' => '02070803628',
            'no_pesel' => false,
        ], (string) Str::uuid7());

        $instructor = app(StaffService::class)->create($actor['session_id'], [
            'email' => 'completion.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
            'first_name' => 'Jan',
            'last_name' => 'Instruktor',
            'staff_type_codes' => ['Instructor'],
            'category_ids' => [],
            'location_ids' => [],
        ], (string) Str::uuid7());

        return app(CourseEnrollmentService::class)->create($actor['session_id'], $student['id'], [
            'training_type' => 'supplementary',
            'driving_category_code' => 'B',
            'pkk_number' => 'PKK-'.str_replace('-', '', (string) Str::uuid7()),
            'started_at' => '2026-09-14T08:00:00+02:00',
            'declared_theory_minutes' => $theoryMinutes,
            'declared_practical_minutes' => $practicalMinutes,
            'recognized_external_theory_minutes' => 0,
            'recognized_external_practical_minutes' => 0,
            'lead_instructor_id' => $instructor['id'],
            'location_id' => null,
        ], (string) Str::uuid7());
    }

    /**
     * @param  array{organization_id:string,user_id:string,membership_id:string,session_id:string}  $actor
     * @param  array<string,mixed>  $course
     * @return array{attempt_id:string,access_id:string,passed:bool}
     */
    private function completeTheoryAttempt(array $actor, array $course, string $station, bool $shouldPass): array
    {
        $service = app(InternalExamService::class);
        $attempt = $service->createAttempt(
            $actor['session_id'],
            $course['id'],
            'theory',
            'pl',
            (string) Str::uuid7(),
        );
        $access = $service->createAccess(
            $actor['session_id'],
            $attempt['id'],
            'assigned_exam_station',
            $station,
            null,
            null,
            (string) Str::uuid7(),
        );
        $service->startLocal(
            $actor['session_id'],
            $access['id'],
            $this->stationCredential($station),
            (string) Str::uuid7(),
        );
        $result = $service->submitAsStaff(
            $actor['session_id'],
            $attempt['id'],
            $shouldPass
                ? [
                    ['ordinal' => 1, 'answer' => 'A'],
                    ['ordinal' => 2, 'answer' => true],
                ]
                : [
                    ['ordinal' => 1, 'answer' => 'B'],
                    ['ordinal' => 2, 'answer' => false],
                ],
            (string) Str::uuid7(),
        );

        return [
            'attempt_id' => (string) $attempt['id'],
            'access_id' => (string) $access['id'],
            'passed' => (bool) $result['passed'],
        ];
    }

    /** @param array{organization_id:string,user_id:string,membership_id:string,session_id:string} $actor */
    private function invalidateCompletedAttempt(array $actor, string $attemptId, string $accessId): void
    {
        DB::transaction(function () use ($actor, $attemptId, $accessId): void {
            $attempt = DB::table('internal_exam_attempts')
                ->where('organization_id', $actor['organization_id'])
                ->where('id', $attemptId)
                ->lockForUpdate()
                ->firstOrFail();
            $access = DB::table('internal_exam_accesses')
                ->where('organization_id', $actor['organization_id'])
                ->where('id', $accessId)
                ->where('internal_exam_attempt_id', $attemptId)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertSame('passed', $attempt->status);
            $this->assertSame('completed', $access->status);

            $now = CarbonImmutable::now();
            $attemptVersion = (int) $attempt->version + 1;
            $accessVersion = (int) $access->version + 1;

            DB::table('internal_exam_attempts')->where('id', $attemptId)->update([
                'status' => 'invalidated',
                'version' => $attemptVersion,
                'invalidated_at' => $now,
            ]);
            DB::table('internal_exam_attempt_lifecycle_events')->insert([
                'id' => (string) Str::uuid7(),
                'organization_id' => $actor['organization_id'],
                'internal_exam_attempt_id' => $attemptId,
                'event_type' => 'invalidated',
                'from_status' => 'passed',
                'to_status' => 'invalidated',
                'version_before' => (int) $attempt->version,
                'version_after' => $attemptVersion,
                'actor_user_id' => $actor['user_id'],
                'reason' => 'course-completion invalidation fixture',
                'occurred_at' => $now,
                'created_at' => $now,
            ]);

            DB::table('internal_exam_accesses')->where('id', $accessId)->update([
                'status' => 'invalidated',
                'version' => $accessVersion,
                'invalidated_at' => $now,
            ]);
            DB::table('internal_exam_access_lifecycle_events')->insert([
                'id' => (string) Str::uuid7(),
                'organization_id' => $actor['organization_id'],
                'internal_exam_access_id' => $accessId,
                'internal_exam_attempt_id' => $attemptId,
                'event_type' => 'invalidated',
                'from_status' => 'completed',
                'to_status' => 'invalidated',
                'version_before' => (int) $access->version,
                'version_after' => $accessVersion,
                'actor_user_id' => $actor['user_id'],
                'reason' => 'course-completion invalidation fixture',
                'occurred_at' => $now,
                'created_at' => $now,
            ]);
        });
    }

    private function assertCompletionStillOpen(string $courseId, int $expectedVersion): void
    {
        $course = DB::table('course_enrollments')->where('id', $courseId)->firstOrFail();
        $this->assertSame($expectedVersion, (int) $course->version);
        $this->assertNull($course->completed_at);
        $this->assertNotSame('training_completed', $course->training_stage);
        $this->assertSame(0, DB::table('course_enrollment_lifecycle_events')
            ->where('course_enrollment_id', $courseId)
            ->where('event_type', 'completed')
            ->count());
        $this->assertSame(0, DB::table('audit_logs')
            ->where('entity_type', 'course_enrollment')
            ->where('entity_id', $courseId)
            ->where('action', 'course.completed')
            ->count());
    }

    /** @return array{organization_id:string,user_id:string,membership_id:string,session_id:string} */
    public function test_owner_cockpit_exam_outcomes_use_immutable_first_and_all_valid_attempt_evidence(): void
    {
        $actor = $this->examActor();
        FoundationSchema::grant($actor['membership_id'], 'owner_cockpit.training_outcomes.view', ['organization']);
        DB::table('organizations')->where('id', $actor['organization_id'])->update(['timezone' => 'Europe/Warsaw']);
        CarbonImmutable::setTestNow('2027-03-28T10:00:00Z');
        try {
            $course = $this->course($actor);
            $this->examFixtures($actor, $course, 'theory');
            $service = app(InternalExamService::class);
            $station = $this->station($actor);
            $first = $service->createAttempt($actor['session_id'], $course['id'], 'theory', 'pl', (string) Str::uuid7());
            $firstAccess = $service->createAccess($actor['session_id'], $first['id'], 'assigned_exam_station', $station, null, null, (string) Str::uuid7());
            $service->startLocal($actor['session_id'], $firstAccess['id'], $this->stationCredential($station), (string) Str::uuid7());
            $firstResult = $service->submitAsStaff($actor['session_id'], $first['id'], [
                ['ordinal' => 1, 'answer' => 'B'], ['ordinal' => 2, 'answer' => false],
            ], (string) Str::uuid7());
            self::assertFalse($firstResult['passed']);

            $this->grantInventory($actor);
            $second = $service->createAttempt($actor['session_id'], $course['id'], 'theory', 'pl', (string) Str::uuid7());
            $secondAccess = $service->createAccess($actor['session_id'], $second['id'], 'assigned_exam_station', $station, null, null, (string) Str::uuid7());
            $service->startLocal($actor['session_id'], $secondAccess['id'], $this->stationCredential($station), (string) Str::uuid7());
            $secondResult = $service->submitAsStaff($actor['session_id'], $second['id'], [
                ['ordinal' => 1, 'answer' => 'A'], ['ordinal' => 2, 'answer' => true],
            ], (string) Str::uuid7());
            self::assertTrue($secondResult['passed']);

            $this->examFixtures($actor, $course, 'practical');
            $practical = $service->createAttempt($actor['session_id'], $course['id'], 'practical', 'pl', (string) Str::uuid7());
            $practicalAccess = $service->createAccess($actor['session_id'], $practical['id'], 'assigned_exam_station', $station, null, null, (string) Str::uuid7());
            $service->startLocal($actor['session_id'], $practicalAccess['id'], $this->stationCredential($station), (string) Str::uuid7());
            $practicalResult = $service->submitAsStaff($actor['session_id'], $practical['id'], [
                ['ordinal' => 1, 'answer' => 'A'], ['ordinal' => 2, 'answer' => true],
            ], (string) Str::uuid7());
            self::assertTrue($practicalResult['passed']);

            $report = app(OwnerCockpitService::class)->report($actor['session_id'], '2027-03-28', '2027-03-28', 'training_outcomes');
            self::assertNull($report['capacity']);
            self::assertNull($report['sales']);
            self::assertNull($report['finance']);
            $firstTheory = collect($report['training_outcomes']['current']['first_attempts'])->firstWhere('exam_part', 'theory');
            $allTheory = collect($report['training_outcomes']['current']['all_valid_attempts'])->firstWhere('exam_part', 'theory');
            self::assertSame(1, $firstTheory['denominator']);
            self::assertSame(0, $firstTheory['passed']);
            self::assertSame(0.0, $firstTheory['pass_rate_percent']);
            $firstPractical = collect($report['training_outcomes']['current']['first_attempts'])->firstWhere('exam_part', 'practical');
            self::assertSame(1, $firstPractical['denominator']);
            self::assertSame(1, $firstPractical['passed']);
            self::assertSame(2, $allTheory['denominator']);
            self::assertSame(1, $allTheory['passed']);
            self::assertSame(50.0, $allTheory['pass_rate_percent']);
            self::assertSame(0, $report['training_outcomes']['current']['excluded_evidence_count']);
            self::assertArrayNotHasKey('student_id', $allTheory);
            self::assertArrayNotHasKey('internal_exam_attempt_id', $allTheory);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_a20_single_course_completion_and_formal_document_approval_share_the_same_student_and_course(): void
    {
        Storage::fake('local');
        config(['formal_documents.document_storage_disk' => 'local']);
        app(FormalTrainingDocumentTemplateSeeder::class)->run();

        $actor = $this->examActor();
        foreach ([
            'training_sessions.create',
            'training_sessions.edit',
            'training_sessions.view',
            'formal_documents.view',
            'formal_documents.approve',
        ] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }

        $course = $this->course($actor);
        $courseId = (string) $course['id'];
        $studentId = (string) $course['student_id'];
        $instructorId = (string) $course['lead_instructor_id'];
        $training = app(TrainingSessionService::class);
        $initialCourse = DB::table('course_enrollments')
            ->where('organization_id', $actor['organization_id'])
            ->where('id', $courseId)
            ->firstOrFail();
        try {
            app(CourseEnrollmentService::class)->changeStage(
                $actor['session_id'],
                $courseId,
                'training_completed',
                'A20: przed spełnieniem wymagań',
                (string) Str::uuid7(),
                '"v'.(int) $initialCourse->version.'"',
            );
            self::fail('The same course must reject completion before training and exam requirements are met.');
        } catch (ResourceDomainException $exception) {
            self::assertSame(409, $exception->httpStatus);
            self::assertStringContainsString('theory-minute minimum', $exception->getMessage());
        }
        self::assertSame('unassigned', (string) DB::table('course_enrollments')->where('id', $courseId)->value('training_stage'));
        self::assertSame((int) $initialCourse->version, (int) DB::table('course_enrollments')->where('id', $courseId)->value('version'));
        $cursor = CarbonImmutable::parse('2026-09-12T06:00:00+02:00');
        $credited = ['theory' => 0, 'practical' => 0];

        foreach (array_merge(array_fill(0, 30, ['type' => 'theory', 'minutes' => 45]), array_fill(0, 4, ['type' => 'practical', 'minutes' => 450])) as $index => $plan) {
            $startsAt = $cursor;
            $endsAt = $startsAt->addMinutes($plan['minutes']);
            $session = $training->create($actor['session_id'], $courseId, [
                'session_type' => $plan['type'],
                'starts_at' => $startsAt->toIso8601String(),
                'ends_at' => $endsAt->toIso8601String(),
                'instructor_id' => $instructorId,
                'display_name' => $plan['type'] === 'practical' ? 'A20 verified practical session '.($index + 1) : null,
            ], (string) Str::uuid7());

            $attendance = $training->recordAttendance(
                $actor['session_id'],
                (string) $session['id'],
                'present',
                (string) Str::uuid7(),
                '"v1"',
            );
            self::assertSame('present', $attendance['status']);
            self::assertSame(2, $attendance['session_version']);

            $completed = $training->complete(
                $actor['session_id'],
                (string) $session['id'],
                (string) Str::uuid7(),
                '"v2"',
            );
            self::assertSame('completed', $completed['status']);
            self::assertSame(3, $completed['version']);
            $credited[$plan['type']] += $plan['minutes'];
            $cursor = $endsAt->addMinutes(1);
        }

        $hours = $training->hours($actor['session_id'], $courseId);
        self::assertSame(1350, $hours['current_osk']['theory_minutes']);
        self::assertSame(1800, $hours['current_osk']['practical_minutes']);
        self::assertSame(1350, $credited['theory']);
        self::assertSame(1800, $credited['practical']);

        $stationId = $this->station($actor);
        $exams = app(InternalExamService::class);
        foreach (['theory', 'practical'] as $part) {
            $this->examFixtures($actor, $course, $part);
            $attempt = $exams->createAttempt(
                $actor['session_id'],
                $courseId,
                $part,
                'pl',
                (string) Str::uuid7(),
            );
            $access = $exams->createAccess(
                $actor['session_id'],
                (string) $attempt['id'],
                'assigned_exam_station',
                $stationId,
                null,
                null,
                (string) Str::uuid7(),
            );
            $exams->startLocal(
                $actor['session_id'],
                (string) $access['id'],
                $this->stationCredential($stationId),
                (string) Str::uuid7(),
            );
            $result = $exams->submitAsStaff(
                $actor['session_id'],
                (string) $attempt['id'],
                [
                    ['ordinal' => 1, 'answer' => 'A'],
                    ['ordinal' => 2, 'answer' => true],
                ],
                (string) Str::uuid7(),
            );
            self::assertTrue($result['passed'], 'Both required internal exam parts must have immutable passing evidence.');
        }

        $beforeCompletion = DB::table('course_enrollments')
            ->where('organization_id', $actor['organization_id'])
            ->where('id', $courseId)
            ->firstOrFail();
        self::assertSame($studentId, (string) $beforeCompletion->student_id);
        self::assertSame('unassigned', (string) $beforeCompletion->training_stage);

        $completedCourse = app(CourseEnrollmentService::class)->changeStage(
            $actor['session_id'],
            $courseId,
            'training_completed',
            'A20: wymagane godziny i oba egzaminy potwierdzone',
            (string) Str::uuid7(),
            '"v'.(int) $beforeCompletion->version.'"',
        );
        self::assertSame($courseId, $completedCourse['id']);
        self::assertSame($studentId, $completedCourse['student_id']);
        self::assertSame('training_completed', $completedCourse['training_stage']);
        self::assertNotNull($completedCourse['completed_at']);

        $documents = app(FormalTrainingDocumentService::class);
        $preview = $documents->preview($actor['session_id'], $courseId, 'training_record_card');
        self::assertSame($courseId, $preview['course_enrollment_id']);
        self::assertSame(2, $preview['course_version']);
        self::assertSame(1350, $preview['totals']['osk_theory_minutes']);
        self::assertSame(1800, $preview['totals']['osk_practical_minutes']);

        $template = $preview['template'];
        $approved = $documents->approve(
            $actor['session_id'],
            $courseId,
            [
                'document_type' => 'training_record_card',
                'requirements_revision' => $preview['requirements_revision'],
                'evidence_bundle_hash' => $preview['evidence_bundle_hash'],
                'template_id' => $template['id'],
                'template_version' => $template['template_version'],
                'renderer_version' => $template['renderer_version'],
                'template_content_hash' => $template['template_content_hash'],
            ],
            (string) Str::uuid7(),
            '"v2"',
        );
        self::assertSame($courseId, $approved['course_enrollment_id']);
        self::assertSame('training_record_card', $approved['document_type']);
        self::assertSame(1, $approved['revision']);

        $persistedCourse = DB::table('course_enrollments')
            ->where('organization_id', $actor['organization_id'])
            ->where('id', $courseId)
            ->firstOrFail();
        $persistedDocument = DB::table('formal_training_documents')
            ->where('organization_id', $actor['organization_id'])
            ->where('id', $approved['id'])
            ->firstOrFail();
        self::assertSame($studentId, (string) $persistedCourse->student_id);
        self::assertSame($courseId, (string) $persistedDocument->course_enrollment_id);
        self::assertSame((int) $persistedCourse->version, (int) $persistedDocument->course_version_snapshot);
        self::assertSame((int) $persistedCourse->requirements_revision, (int) $persistedDocument->requirements_revision_snapshot);
        self::assertSame($preview['evidence_bundle_hash'], (string) $persistedDocument->evidence_bundle_hash);
        self::assertSame(1, DB::table('formal_training_document_events')
            ->where('formal_training_document_id', $approved['id'])
            ->where('event_type', 'approved')
            ->count());

        $reloadedCourse = app(CourseEnrollmentService::class)->get($actor['session_id'], $courseId);
        self::assertSame($studentId, $reloadedCourse['student_id']);
        self::assertSame($courseId, $reloadedCourse['id']);
        self::assertSame($approved['id'], app(FormalTrainingDocumentService::class)->list($actor['session_id'], $courseId)[0]['id']);
    }

    public function test_a07_training_and_exam_evidence_never_bleeds_between_courses_of_the_same_student(): void
    {
        $actor = $this->examActor();
        foreach ([
            'training_sessions.create',
            'training_sessions.edit',
            'training_sessions.view',
        ] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }

        $firstCourse = $this->course($actor);
        $studentId = (string) $firstCourse['student_id'];
        $firstCourseId = (string) $firstCourse['id'];
        $secondCourse = app(CourseEnrollmentService::class)->create(
            $actor['session_id'],
            $studentId,
            [
                'training_type' => 'basic',
                'driving_category_code' => 'A',
                'pkk_number' => 'PKK-'.str_replace('-', '', (string) Str::uuid7()),
                'started_at' => '2026-09-12T08:00:00+02:00',
                'declared_theory_minutes' => 0,
                'declared_practical_minutes' => 0,
                'recognized_external_theory_minutes' => 0,
                'recognized_external_practical_minutes' => 0,
                'lead_instructor_id' => $firstCourse['lead_instructor_id'],
                'location_id' => null,
            ],
            (string) Str::uuid7(),
        );
        $secondCourseId = (string) $secondCourse['id'];

        self::assertNotSame($firstCourseId, $secondCourseId);
        self::assertSame($studentId, (string) $secondCourse['student_id']);
        $courseCategories = DB::table('course_enrollments')
            ->where('organization_id', $actor['organization_id'])
            ->whereIn('id', [$firstCourseId, $secondCourseId])
            ->orderBy('id')
            ->pluck('driving_category_id')
            ->map(static fn ($id): string => (string) $id)
            ->all();
        self::assertCount(2, array_unique($courseCategories));

        $training = app(TrainingSessionService::class);
        $cursor = CarbonImmutable::parse('2026-09-13T06:00:00+02:00');
        foreach ([
            ['type' => 'theory', 'minutes' => 45],
            ['type' => 'practical', 'minutes' => 60],
        ] as $plan) {
            $session = $training->create($actor['session_id'], $secondCourseId, [
                'session_type' => $plan['type'],
                'starts_at' => $cursor->toIso8601String(),
                'ends_at' => $cursor->addMinutes($plan['minutes'])->toIso8601String(),
                'instructor_id' => (string) $firstCourse['lead_instructor_id'],
                'display_name' => $plan['type'] === 'practical' ? 'A07 second-course practical evidence' : null,
            ], (string) Str::uuid7());
            $training->recordAttendance($actor['session_id'], (string) $session['id'], 'present', (string) Str::uuid7(), '"v1"');
            $training->complete($actor['session_id'], (string) $session['id'], (string) Str::uuid7(), '"v2"');
            $cursor = $cursor->addMinutes($plan['minutes'] + 1);
        }

        $stationId = $this->station($actor);
        $exams = app(InternalExamService::class);
        foreach (['theory', 'practical'] as $part) {
            $this->examFixtures($actor, $secondCourse, $part);
            $attempt = $exams->createAttempt($actor['session_id'], $secondCourseId, $part, 'pl', (string) Str::uuid7());
            $access = $exams->createAccess(
                $actor['session_id'],
                (string) $attempt['id'],
                'assigned_exam_station',
                $stationId,
                null,
                null,
                (string) Str::uuid7(),
            );
            $exams->startLocal(
                $actor['session_id'],
                (string) $access['id'],
                $this->stationCredential($stationId),
                (string) Str::uuid7(),
            );
            $result = $exams->submitAsStaff(
                $actor['session_id'],
                (string) $attempt['id'],
                [
                    ['ordinal' => 1, 'answer' => 'A'],
                    ['ordinal' => 2, 'answer' => true],
                ],
                (string) Str::uuid7(),
            );
            self::assertTrue($result['passed']);
        }

        $firstHours = $training->hours($actor['session_id'], $firstCourseId);
        $secondHours = $training->hours($actor['session_id'], $secondCourseId);
        self::assertSame(0, $firstHours['current_osk']['theory_minutes']);
        self::assertSame(0, $firstHours['current_osk']['practical_minutes']);
        self::assertSame(45, $secondHours['current_osk']['theory_minutes']);
        self::assertSame(60, $secondHours['current_osk']['practical_minutes']);

        $firstAssessment = app(CourseEnrollmentService::class)->assessedHours($actor['session_id'], $firstCourseId);
        $secondAssessment = app(CourseEnrollmentService::class)->assessedHours($actor['session_id'], $secondCourseId);
        self::assertSame(0, $firstAssessment['totals']['theory_minutes']);
        self::assertSame(0, $firstAssessment['totals']['practical_minutes']);
        self::assertSame(45, $secondAssessment['totals']['theory_minutes']);
        self::assertSame(60, $secondAssessment['totals']['practical_minutes']);
        self::assertContains('theory_minutes', $firstAssessment['assessment']['blockers']);
        self::assertContains('practical_minutes', $firstAssessment['assessment']['blockers']);
        self::assertContains('theory_exam', $firstAssessment['assessment']['blockers']);
        self::assertContains('practical_exam', $firstAssessment['assessment']['blockers']);
        self::assertNotContains('theory_exam', $secondAssessment['assessment']['blockers']);
        self::assertNotContains('practical_exam', $secondAssessment['assessment']['blockers']);

        $before = DB::table('course_enrollments')->where('id', $firstCourseId)->firstOrFail();
        try {
            app(CourseEnrollmentService::class)->changeStage(
                $actor['session_id'],
                $firstCourseId,
                'training_completed',
                'A07: dowody należą do drugiego kursu tej samej osoby',
                (string) Str::uuid7(),
                '"v'.(int) $before->version.'"',
            );
            self::fail('Training and passing exams from another course of the same student must not complete this course.');
        } catch (ResourceDomainException $exception) {
            self::assertSame(409, $exception->httpStatus);
            self::assertStringContainsString('theory-minute minimum', $exception->getMessage());
        }

        $after = DB::table('course_enrollments')->where('id', $firstCourseId)->firstOrFail();
        self::assertSame((int) $before->version, (int) $after->version);
        self::assertSame('unassigned', (string) $after->training_stage);
        self::assertSame($studentId, (string) $after->student_id);
        self::assertSame(2, DB::table('course_enrollments')->where('student_id', $studentId)->where('organization_id', $actor['organization_id'])->count());
    }

    public function test_a07_requirement_context_cancel_restore_and_idempotent_retries_stay_bound_to_one_course(): void
    {
        $actor = $this->examActor();
        FoundationSchema::grant($actor['membership_id'], 'courses.cancel', ['organization']);
        FoundationSchema::grant($actor['membership_id'], 'courses.restore', ['organization']);

        $courseB = $this->course($actor);
        $studentId = (string) $courseB['student_id'];
        $courseA = app(CourseEnrollmentService::class)->create(
            $actor['session_id'],
            $studentId,
            [
                'training_type' => 'basic',
                'driving_category_code' => 'A',
                'pkk_number' => 'PKK-'.str_replace('-', '', (string) Str::uuid7()),
                'started_at' => '2026-09-12T08:00:00+02:00',
                'declared_theory_minutes' => 0,
                'declared_practical_minutes' => 0,
                'recognized_external_theory_minutes' => 0,
                'recognized_external_practical_minutes' => 0,
                'lead_instructor_id' => $courseB['lead_instructor_id'],
                'location_id' => null,
            ],
            (string) Str::uuid7(),
        );
        $courseAId = (string) $courseA['id'];
        $courseBId = (string) $courseB['id'];

        $readA = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/course-enrollments/'.$courseAId.'/requirements');
        $readB = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/course-enrollments/'.$courseBId.'/requirements');
        $readA->assertOk()->assertJsonPath('state_theory_passed', false)->assertJsonPath('held_categories', []);
        $readB->assertOk()->assertJsonPath('state_theory_passed', false)->assertJsonPath('held_categories', []);
        $profileB = DB::table('training_requirement_profiles')
            ->where('course_enrollment_id', $courseBId)
            ->whereNull('superseded_at')
            ->firstOrFail();

        $contextKey = (string) Str::uuid7();
        $contextPayload = [
            'state_theory_passed' => true,
            'evidence_reference' => 'A07-state-theory-proof',
            'held_categories' => ['B'],
        ];
        $context = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('If-Match', '"v1"')
            ->withHeader('Idempotency-Key', $contextKey)
            ->postJson('/api/v1/course-enrollments/'.$courseAId.'/requirement-context', $contextPayload);
        $context->assertOk()
            ->assertJsonPath('state_theory_passed', true)
            ->assertJsonPath('evidence_reference', 'A07-state-theory-proof')
            ->assertJsonPath('held_categories', ['B']);
        $this->assertSame(2, (int) DB::table('course_enrollments')->where('id', $courseAId)->value('version'));
        $this->assertSame(2, (int) DB::table('course_enrollments')->where('id', $courseAId)->value('requirements_revision'));

        $contextReplay = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('If-Match', '"v1"')
            ->withHeader('Idempotency-Key', $contextKey)
            ->postJson('/api/v1/course-enrollments/'.$courseAId.'/requirement-context', $contextPayload);
        $contextReplay->assertOk()->assertJsonPath('held_categories', ['B']);
        $this->assertSame(2, (int) DB::table('course_enrollments')->where('id', $courseAId)->value('version'));

        $readBAfterContext = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/course-enrollments/'.$courseBId.'/requirements');
        $readBAfterContext->assertOk()
            ->assertJsonPath('state_theory_passed', false)
            ->assertJsonPath('evidence_reference', null)
            ->assertJsonPath('held_categories', []);
        $this->assertSame((string) $profileB->id, (string) DB::table('training_requirement_profiles')
            ->where('course_enrollment_id', $courseBId)
            ->whereNull('superseded_at')
            ->value('id'));

        $cancelKey = (string) Str::uuid7();
        $cancel = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('If-Match', '"v2"')
            ->withHeader('Idempotency-Key', $cancelKey)
            ->postJson('/api/v1/course-enrollments/'.$courseAId.'/cancel', ['reason' => 'A07 lifecycle test']);
        $cancel->assertOk()->assertJsonPath('id', $courseAId)->assertJsonPath('version', 3);
        $this->assertNotNull(DB::table('course_enrollments')->where('id', $courseAId)->value('cancelled_at'));

        $cancelReplay = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('If-Match', '"v2"')
            ->withHeader('Idempotency-Key', $cancelKey)
            ->postJson('/api/v1/course-enrollments/'.$courseAId.'/cancel', ['reason' => 'A07 lifecycle test']);
        $cancelReplay->assertOk()->assertJsonPath('version', 3);
        $this->assertSame(3, (int) DB::table('course_enrollments')->where('id', $courseAId)->value('version'));

        $restoreKey = (string) Str::uuid7();
        $restore = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('If-Match', '"v3"')
            ->withHeader('Idempotency-Key', $restoreKey)
            ->postJson('/api/v1/course-enrollments/'.$courseAId.'/restore', []);
        $restore->assertOk()->assertJsonPath('id', $courseAId)->assertJsonPath('version', 4);
        $this->assertNull(DB::table('course_enrollments')->where('id', $courseAId)->value('cancelled_at'));

        $restoreReplay = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('If-Match', '"v3"')
            ->withHeader('Idempotency-Key', $restoreKey)
            ->postJson('/api/v1/course-enrollments/'.$courseAId.'/restore', []);
        $restoreReplay->assertOk()->assertJsonPath('version', 4);
        $this->assertSame(4, (int) DB::table('course_enrollments')->where('id', $courseAId)->value('version'));

        $this->assertSame($studentId, (string) DB::table('course_enrollments')->where('id', $courseAId)->value('student_id'));
        $this->assertSame($studentId, (string) DB::table('course_enrollments')->where('id', $courseBId)->value('student_id'));
        $this->assertSame(1, (int) DB::table('course_enrollments')->where('id', $courseBId)->value('version'));
        $this->assertNull(DB::table('course_enrollments')->where('id', $courseBId)->value('cancelled_at'));
        $this->assertSame(2, DB::table('course_enrollment_lifecycle_events')->where('course_enrollment_id', $courseAId)->whereIn('event_type', ['cancelled', 'restored'])->count());
        $this->assertSame(0, DB::table('course_enrollment_lifecycle_events')->where('course_enrollment_id', $courseBId)->whereIn('event_type', ['cancelled', 'restored'])->count());
    }

    public function test_a07_retry_creates_a_fresh_course_enrollment_without_copying_cancelled_course_evidence(): void
    {
        $actor = $this->examActor();
        FoundationSchema::grant($actor['membership_id'], 'courses.cancel', ['organization']);
        foreach (['training_sessions.create', 'training_sessions.edit', 'training_sessions.view'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }

        $cancelledCourse = $this->course($actor);
        $studentId = (string) $cancelledCourse['student_id'];
        $cancelledCourseId = (string) $cancelledCourse['id'];
        $training = app(TrainingSessionService::class);
        $lesson = $training->create($actor['session_id'], $cancelledCourseId, [
            'session_type' => 'practical',
            'starts_at' => '2026-09-13T10:00:00+02:00',
            'ends_at' => '2026-09-13T11:00:00+02:00',
            'instructor_id' => (string) $cancelledCourse['lead_instructor_id'],
            'display_name' => 'A07 cancelled course evidence',
        ], (string) Str::uuid7());
        $training->recordAttendance($actor['session_id'], (string) $lesson['id'], 'present', (string) Str::uuid7(), '"v1"');
        $training->complete($actor['session_id'], (string) $lesson['id'], (string) Str::uuid7(), '"v2"');
        $this->assertGreaterThan(0, DB::table('training_hour_ledger_entries')
            ->where('course_enrollment_id', $cancelledCourseId)
            ->count());

        $cancelled = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('If-Match', '"v1"')
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/course-enrollments/'.$cancelledCourseId.'/cancel', [
                'reason' => 'Nowy enrollment po anulowaniu poprzedniego kursu',
            ]);
        $cancelled->assertOk()->assertJsonPath('version', 2);
        $this->assertNotNull(DB::table('course_enrollments')->where('id', $cancelledCourseId)->value('cancelled_at'));

        $newCourseKey = (string) Str::uuid7();
        $newCoursePayload = [
            'training_type' => 'basic',
            'driving_category_code' => 'B',
            'pkk_number' => 'PKK-RETRY-'.str_replace('-', '', (string) Str::uuid7()),
            'started_at' => '2026-09-14T08:00:00+02:00',
            'declared_theory_minutes' => 0,
            'declared_practical_minutes' => 0,
            'recognized_external_theory_minutes' => 0,
            'recognized_external_practical_minutes' => 0,
            'lead_instructor_id' => $cancelledCourse['lead_instructor_id'],
            'location_id' => null,
        ];
        $created = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $newCourseKey)
            ->postJson('/api/v1/students/'.$studentId.'/course-enrollments', $newCoursePayload);
        $created->assertCreated()
            ->assertJsonPath('student_id', $studentId)
            ->assertJsonPath('driving_category_code', 'B')
            ->assertJsonPath('training_stage', 'unassigned')
            ->assertJsonPath('version', 1)
            ->assertJsonPath('cancelled_at', null);
        $newCourseId = (string) $created->json('id');
        self::assertNotSame($cancelledCourseId, $newCourseId);

        $replay = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $newCourseKey)
            ->postJson('/api/v1/students/'.$studentId.'/course-enrollments', $newCoursePayload);
        $replay->assertCreated()->assertJsonPath('id', $newCourseId)->assertJsonPath('version', 1);

        $this->assertSame(2, DB::table('course_enrollments')
            ->where('organization_id', $actor['organization_id'])
            ->where('student_id', $studentId)
            ->count());
        $this->assertSame(1, DB::table('training_hour_ledger_entries')
            ->where('course_enrollment_id', $cancelledCourseId)
            ->count());
        $this->assertSame(0, DB::table('training_hour_ledger_entries')
            ->where('course_enrollment_id', $newCourseId)
            ->count());
        $this->assertSame(0, DB::table('training_sessions')
            ->where('course_enrollment_id', $newCourseId)
            ->count());
        $this->assertSame(0, DB::table('internal_exam_attempts')
            ->where('course_enrollment_id', $newCourseId)
            ->count());
        $this->assertSame(0, DB::table('recognized_external_training')
            ->where('course_enrollment_id', $newCourseId)
            ->count());
        $this->assertSame(0, DB::table('formal_training_documents')
            ->where('course_enrollment_id', $newCourseId)
            ->count());

        $newRequirements = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/course-enrollments/'.$newCourseId.'/requirements');
        $newRequirements->assertOk()
            ->assertJsonPath('state_theory_passed', false)
            ->assertJsonPath('evidence_reference', null)
            ->assertJsonPath('held_categories', []);
        $this->assertSame(1, DB::table('training_requirement_profiles')
            ->where('course_enrollment_id', $newCourseId)
            ->whereNull('superseded_at')
            ->count());
        $this->assertSame(1, DB::table('course_enrollment_lifecycle_events')
            ->where('course_enrollment_id', $newCourseId)
            ->where('event_type', 'created')
            ->count());
        $this->assertSame(1, (int) DB::table('course_enrollments')->where('id', $newCourseId)->value('version'));
        $this->assertSame(2, (int) DB::table('course_enrollments')->where('id', $cancelledCourseId)->value('version'));
    }

    private function examActor(): array
    {
        $actor = FoundationSchema::actor();
        foreach ([
            'students.view', 'students.create', 'students.edit',
            'courses.view', 'courses.create', 'courses.edit', 'courses.stage.change', 'course_requirements.correct',
            'external_training.recognize', 'training_hours.correct',
            'exams.view', 'exams.generate', 'exams.access.send', 'exams.start.local', 'exams.results.view',
            'exams.documents.download', 'exams.inventory.adjust', 'exams.stations.view', 'exams.stations.manage',
        ] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }

        return $actor;
    }

    /**
     * @param  array{organization_id:string,user_id:string,membership_id:string,session_id:string}  $actor
     * @return array<string,mixed>
     */
    private function course(array $actor): array
    {
        $student = app(StudentService::class)->create($actor['session_id'], [
            'first_name' => 'Anna',
            'last_name' => 'Egzamin',
            'contact_email' => 'anna.exam@example.test',
            'pesel' => '02070803628',
            'no_pesel' => false,
        ], (string) Str::uuid7());

        $instructor = app(StaffService::class)->create($actor['session_id'], [
            'email' => 'exam.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
            'first_name' => 'Jan',
            'last_name' => 'Instruktor',
            'staff_type_codes' => ['Instructor'],
            'category_ids' => [],
            'location_ids' => [],
        ], (string) Str::uuid7());

        return app(CourseEnrollmentService::class)->create($actor['session_id'], $student['id'], [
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
    }

    /**
     * @param  array{organization_id:string,user_id:string,membership_id:string,session_id:string}  $actor
     * @param  array<string,mixed>  $course
     * @return array{inventory_id:string,capability_id:string,definition_id:string}
     */
    private function examFixtures(array $actor, array $course, string $examPart = 'theory'): array
    {
        $base = $this->capabilityAndDefinition($course, $examPart);
        $inventoryId = (string) Str::uuid7();
        $now = now()->subMinute();
        DB::table('internal_exam_inventory_entries')->insert([
            'id' => $inventoryId,
            'organization_id' => $actor['organization_id'],
            'source_type' => 'free',
            'source_order_item_id' => null,
            'source_adjustment_id' => null,
            'current_state' => 'available',
            'created_at' => $now,
        ]);
        DB::table('internal_exam_inventory_ledger_entries')->insert([
            'id' => (string) Str::uuid7(),
            'organization_id' => $actor['organization_id'],
            'internal_exam_inventory_entry_id' => $inventoryId,
            'internal_exam_reservation_id' => null,
            'internal_exam_attempt_id' => null,
            'internal_exam_inventory_adjustment_id' => null,
            'event_sequence' => 1,
            'event_type' => 'unit_granted',
            'available_delta' => 1,
            'actor_user_id' => null,
            'reason' => null,
            'occurred_at' => $now,
            'created_at' => $now,
        ]);

        return ['inventory_id' => $inventoryId, ...$base];
    }

    /**
     * @param  array<string,mixed>  $course
     * @return array{capability_id:string,definition_id:string}
     */
    private function capabilityAndDefinition(array $course, string $examPart = 'theory'): array
    {
        $categoryId = (string) DB::table('driving_categories')->where('code', $course['driving_category_code'])->value('id');
        $capabilityId = (string) Str::uuid7();
        $definitionId = (string) Str::uuid7();
        $now = now()->subMinute();

        DB::table('internal_exam_capabilities')->insert([
            'id' => $capabilityId,
            'driving_category_id' => $categoryId,
            'exam_part' => $examPart,
            'language_code' => 'pl',
            'enabled_at' => $now,
            'disabled_at' => null,
            'source_reference' => 'test-fixture',
            'created_at' => $now,
        ]);

        $composition = [
            'questions' => [
                [
                    'group' => 'basic',
                    'source_question_identifier' => 'fixture-q1',
                    'source_question_revision_identifier' => 'v1',
                    'question_snapshot_schema_version' => 1,
                    'question_snapshot' => [
                        'text' => 'Fixture question one',
                        'answer_type' => 'single',
                        'ordered_answer_options' => ['A', 'B'],
                        'correct_answer' => 'A',
                        'category_context' => 'B',
                    ],
                    'max_points' => 3,
                ],
                [
                    'group' => 'specialized',
                    'source_question_identifier' => 'fixture-q2',
                    'source_question_revision_identifier' => 'v1',
                    'question_snapshot_schema_version' => 1,
                    'question_snapshot' => [
                        'text' => 'Fixture question two',
                        'answer_type' => 'boolean',
                        'ordered_answer_options' => [true, false],
                        'correct_answer' => true,
                        'category_context' => 'B',
                    ],
                    'max_points' => 2,
                ],
            ],
        ];
        $scoring = [
            'question_scoring' => 'all_or_nothing',
            'pass_rule' => 'minimum_score',
            'pass_threshold' => 4,
        ];
        DB::table('internal_exam_definitions')->insert([
            'id' => $definitionId,
            'driving_category_id' => $categoryId,
            'exam_part' => $examPart,
            'language_code' => 'pl',
            'engine_kind' => 'question_test',
            'definition_version' => 'fixture-v1',
            'definition_schema_version' => 1,
            'composition_snapshot' => json_encode($composition, JSON_THROW_ON_ERROR),
            'scoring_policy_snapshot' => json_encode($scoring, JSON_THROW_ON_ERROR),
            'definition_content_hash' => hash('sha256', json_encode([$composition, $scoring], JSON_THROW_ON_ERROR)),
            'published_at' => $now,
            'retired_at' => null,
            'created_at' => $now,
        ]);

        return ['capability_id' => $capabilityId, 'definition_id' => $definitionId];
    }

    /** @param  array{organization_id:string,user_id:string,membership_id:string,session_id:string}  $actor */
    private function station(array $actor): string
    {
        $stationId = (string) Str::uuid7();
        $now = now();
        DB::table('exam_stations')->insert([
            'id' => $stationId,
            'organization_id' => $actor['organization_id'],
            'administrative_status' => 'enabled',
            'last_authenticated_heartbeat_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $issued = app(ExamStationCredentialService::class)->issue(
            $actor['organization_id'],
            $stationId,
            $actor['user_id'],
            CarbonImmutable::instance($now),
        );
        $this->stationCredentialSecrets[$stationId] = (string) $issued['raw_credential'];

        return $stationId;
    }

    private function stationCredential(string $stationId): string
    {
        $credential = $this->stationCredentialSecrets[$stationId] ?? null;
        if (is_string($credential) && $credential !== '') {
            return $credential;
        }

        $this->fail('Expected provisioned station credential.');
    }

    /** @param  array{organization_id:string,user_id:string,membership_id:string,session_id:string}  $actor */
    private function grantInventory(array $actor): string
    {
        $inventoryId = (string) Str::uuid7();
        $now = now()->subMinute();
        DB::table('internal_exam_inventory_entries')->insert([
            'id' => $inventoryId,
            'organization_id' => $actor['organization_id'],
            'source_type' => 'free',
            'source_order_item_id' => null,
            'source_adjustment_id' => null,
            'current_state' => 'available',
            'created_at' => $now,
        ]);
        DB::table('internal_exam_inventory_ledger_entries')->insert([
            'id' => (string) Str::uuid7(),
            'organization_id' => $actor['organization_id'],
            'internal_exam_inventory_entry_id' => $inventoryId,
            'internal_exam_reservation_id' => null,
            'internal_exam_attempt_id' => null,
            'internal_exam_inventory_adjustment_id' => null,
            'event_sequence' => 1,
            'event_type' => 'unit_granted',
            'available_delta' => 1,
            'actor_user_id' => null,
            'reason' => null,
            'occurred_at' => $now,
            'created_at' => $now,
        ]);

        return $inventoryId;
    }

    private function tokenFromOneTimeUrl(string $url): string
    {
        $fragment = parse_url($url, PHP_URL_FRAGMENT);
        if (is_string($fragment) && $fragment !== '') {
            parse_str($fragment, $parts);
        } else {
            $this->fail('Expected one-time URL fragment.');
        }
        $token = $parts['exam_access_token'] ?? null;
        if (is_string($token) && $token !== '') {
            return $token;
        }

        $this->fail('Expected exam_access_token in one-time URL fragment.');
    }

    /** @param  callable():mixed  $callback */
    private function captureDomainException(callable $callback): ResourceDomainException
    {
        try {
            $callback();
        } catch (ResourceDomainException $exception) {
            return $exception;
        }

        $this->fail('Expected ResourceDomainException.');
    }
}
