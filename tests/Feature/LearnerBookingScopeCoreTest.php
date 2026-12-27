<?php

namespace Tests\Feature;

use App\Modules\AuditNotification\AtomicAuditOutbox;
use App\Modules\CalendarTraining\AvailabilityFormalizationService;
use App\Modules\CalendarTraining\AvailabilitySlotService;
use App\Modules\CalendarTraining\LearnerBookingFeatureAccess;
use App\Modules\CalendarTraining\LearnerBookingReminderService;
use App\Modules\CalendarTraining\LearnerBookingRequestService;
use App\Modules\CalendarTraining\LearnerBookingScopeAuthorizer;
use App\Modules\CalendarTraining\LearnerBookingService;
use App\Modules\CalendarTraining\LearnerSlotPublicationService;
use App\Modules\CalendarTraining\TrainingSessionService;
use App\Modules\IdentityTenant\AuthSessionService;
use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\LearningAccess\LearningAccountService;
use App\Modules\ResourcesCore\ResourceDomainException;
use App\Modules\ResourcesCore\StaffService;
use App\Modules\StudentsCourses\CourseEnrollmentService;
use App\Modules\StudentsCourses\StudentService;
use App\Support\Migrations\ControlledMigrationContext;
use App\Support\Migrations\MigrationPlan;
use App\Support\Migrations\Stage5LearnerAuditMigrationPlan;
use App\Support\Migrations\Stage5LearnerBookingCourseBindingMigrationPlan;
use App\Support\Migrations\Stage5LearnerBookingOfficeRequestMigrationPlan;
use App\Support\Migrations\Stage5LearnerSlotPublicationMigrationPlan;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class LearnerBookingScopeCoreTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FoundationSchema::reset();
    }

    public function test_office_booking_request_queue_is_default_denied_for_owner_membership(): void
    {
        DB::beginTransaction();

        try {
            $actor = $this->actor();

            $this->withSession(['auth_session_id' => $actor['session_id']]);
            $frameworkSessionId = (string) $this->app['session']->getId();
            DB::table('auth_sessions')->where('id', $actor['session_id'])->update([
                'token_or_framework_session_hash' => hash('sha256', $frameworkSessionId),
            ]);

            $this->getJson('/api/v1/calendar/learner-booking-requests')->assertForbidden();
        } finally {
            DB::rollBack();
        }
    }

    public function test_learner_audit_actor_schema_rejects_mismatched_identity(): void
    {
        DB::beginTransaction();

        try {
            $actor = $this->actor();
            $course = $this->course($actor);
            $learner = $this->login($actor, $course['student_id']);
            $foreign = $this->actor();
            $accountId = (string) DB::table('student_learning_accounts')->where('user_id', $learner['user_id'])->value('id');
            $plan = app(MigrationPlan::class);
            foreach ($plan->phaseSteps('write_fence') as $step) {
                if ($step['node_id'] !== 'MIG-CON-EVENTS') {
                    continue;
                }
                ControlledMigrationContext::enter('write_fence', $step['node_id'], $plan->executionIdentity());
                try {
                    $migration = require base_path($step['migration_file']);
                    $migration->up();
                } finally {
                    ControlledMigrationContext::leave();
                }
            }
            DB::statement('ALTER TABLE audit_logs VALIDATE CONSTRAINT audit_scope_actor_entity_closed');

            $before = DB::table('audit_logs')->count();
            $auditPlan = app(Stage5LearnerAuditMigrationPlan::class);
            $auditPlan->validate();
            $this->assertSame(3, $auditPlan->implementedStepCount());
            $this->assertSame(0, Artisan::call('migration:stage5:learner-audit:plan:validate', ['--json' => true]), Artisan::output());

            foreach (['preflight', 'expand', 'validate'] as $phase) {
                $this->assertSame(0, Artisan::call('migration:stage5:learner-audit:controlled', [
                    '--plan' => $auditPlan->identity(),
                    '--execution' => $auditPlan->executionIdentity(),
                    '--phase' => $phase,
                    '--force' => true,
                ]), Artisan::output());
                foreach ($auditPlan->phaseSteps($phase) as $step) {
                    $this->assertTrue(DB::table('migrations')->where('migration', $step['migration_name'])->exists());
                }
            }

            $this->assertSame($before, DB::table('audit_logs')->count());
            $this->assertSame(0, DB::table('audit_logs')->whereNotNull('actor_learner_account_id')->count());

            $row = [
                'id' => (string) Str::uuid7(),
                'audit_scope' => 'organization',
                'organization_id' => $actor['organization_id'],
                'actor_kind' => 'learner',
                'actor_user_id' => $learner['user_id'],
                'actor_learner_account_id' => $accountId,
                'action' => 'organization.settings.updated',
                'audit_policy_version' => 1,
                'entity_reference_mode' => 'snapshot_only',
                'entity_type' => 'organization',
                'entity_id' => $actor['organization_id'],
                // Keep the audit payload valid so each negative case reaches the actor-identity constraints.
                'before_redacted_json' => json_encode(['fields' => ['phone'], 'version' => 1], JSON_THROW_ON_ERROR),
                'after_redacted_json' => json_encode(['fields' => ['phone'], 'version' => 2], JSON_THROW_ON_ERROR),
                'request_id' => (string) Str::uuid7(),
                'created_at' => now(),
            ];
            foreach ([
                ['organization_id' => $foreign['organization_id']],
                ['actor_user_id' => $foreign['user_id']],
                ['actor_learner_account_id' => null],
                ['actor_organization_membership_id' => $actor['membership_id']],
                ['audit_scope' => 'platform_global', 'organization_id' => null],
                ['actor_kind' => 'global_user', 'audit_scope' => 'platform_global', 'organization_id' => null],
                ['actor_kind' => 'unknown'],
            ] as $invalid) {
                try {
                    DB::transaction(fn () => DB::table('audit_logs')->insert([...$row, ...$invalid]));
                    $this->fail('Invalid learner audit identity was accepted.');
                } catch (QueryException $exception) {
                    $this->assertContains((string) $exception->getCode(), ['23503', '23514']);
                }
            }
            DB::table('audit_logs')->insert($row);
            $this->assertSame($before + 1, DB::table('audit_logs')->count());
            $writer = app(AtomicAuditOutbox::class);
            $identity = app(LearnerBookingScopeAuthorizer::class)->requireAuditIdentity($learner['session_id'], $learner['framework_id'], $course['id']);
            $requestId = (string) Str::uuid7();
            $eventsBefore = DB::table('domain_events')->count();
            $outboxBefore = DB::table('outbox_messages')->count();
            $write = fn (string $organizationId): array => $writer->recordLearnerEvent(
                $organizationId, $identity['user_id'], $identity['learner_account_id'],
                'organization.settings.updated', 'organization', $actor['organization_id'], $requestId,
                ['fields' => ['phone'], 'version' => 1], ['fields' => ['phone'], 'version' => 2],
            );

            try {
                DB::transaction(fn () => $write($foreign['organization_id']));
                $this->fail('Cross-tenant audit identity must be rejected.');
            } catch (QueryException $exception) {
                $this->assertSame('23503', (string) $exception->getCode());
            }
            $this->assertSame($before + 1, DB::table('audit_logs')->count());
            $this->assertSame($eventsBefore, DB::table('domain_events')->count());
            $this->assertSame($outboxBefore, DB::table('outbox_messages')->count());

            $ids = $write($actor['organization_id']);
            $this->assertDatabaseHas('audit_logs', [
                'id' => $ids['audit_log_id'],
                'actor_kind' => 'learner',
                'organization_id' => $actor['organization_id'],
                'actor_user_id' => $learner['user_id'],
                'actor_organization_membership_id' => null,
                'actor_learner_account_id' => $accountId,
                'request_id' => $requestId,
            ]);
            $this->assertDatabaseHas('domain_events', [
                'id' => $ids['domain_event_id'],
                'required_audit_log_id' => $ids['audit_log_id'],
                'organization_id' => $actor['organization_id'],
            ]);
            $outbox = DB::table('outbox_messages')->where('id', $ids['outbox_message_id'])->firstOrFail();
            $this->assertSame($ids['domain_event_id'], $outbox->domain_event_id);
            $this->assertSame($outbox->created_at, $outbox->next_attempt_at);
            $this->assertSame('pending', $outbox->publication_state);
            $this->assertSame($before + 2, DB::table('audit_logs')->count());
            $this->assertSame($eventsBefore + 1, DB::table('domain_events')->count());
            $this->assertSame($outboxBefore + 1, DB::table('outbox_messages')->count());
        } finally {
            DB::rollBack();
        }
    }

    public function test_learner_booking_course_binding_is_immutable_and_tenant_safe(): void
    {
        DB::beginTransaction();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-24T10:00:00+02:00'));

        try {
            $actor = $this->actor();
            FoundationSchema::grant($actor['membership_id'], 'calendar.book_for_student', ['organization']);
            $course = $this->course($actor);
            $foreignActor = $this->actor();
            $foreign = $this->course($foreignActor);
            $otherStudent = $this->course($actor);
            $otherCourse = $this->course($actor, $course['student_id']);
            $plan = app(MigrationPlan::class);
            foreach ($plan->phaseSteps('write_fence') as $step) {
                if ($step['node_id'] !== 'MIG-CON-EVENTS') {
                    continue;
                }
                ControlledMigrationContext::enter('write_fence', $step['node_id'], $plan->executionIdentity());
                try {
                    $migration = require base_path($step['migration_file']);
                    $migration->up();
                } finally {
                    ControlledMigrationContext::leave();
                }
            }
            DB::statement('ALTER TABLE audit_logs VALIDATE CONSTRAINT audit_scope_actor_entity_closed');

            foreach ([
                'learner-slot-publication' => app(Stage5LearnerSlotPublicationMigrationPlan::class),
                'learner-audit' => app(Stage5LearnerAuditMigrationPlan::class),
                'learner-booking-course-binding' => app(Stage5LearnerBookingCourseBindingMigrationPlan::class),
                'learner-booking-requests' => app(Stage5LearnerBookingOfficeRequestMigrationPlan::class),
            ] as $name => $extension) {
                $this->assertSame(0, Artisan::call('migration:stage5:'.$name.':plan:validate', ['--json' => true]), Artisan::output());
                foreach (['preflight', 'expand', 'validate'] as $phase) {
                    $this->assertSame(0, Artisan::call('migration:stage5:'.$name.':controlled', [
                        '--plan' => $extension->identity(),
                        '--execution' => $extension->executionIdentity(),
                        '--phase' => $phase,
                        '--force' => true,
                    ]), Artisan::output());
                    foreach ($extension->phaseSteps($phase) as $step) {
                        $this->assertTrue(DB::table('migrations')->where('migration', $step['migration_name'])->exists());
                    }
                }
            }

            $requestPlan = app(Stage5LearnerBookingOfficeRequestMigrationPlan::class);
            $this->assertSame(1, $requestPlan->implementedNodeCount());
            $this->assertSame(3, $requestPlan->implementedStepCount());
            $this->assertTrue(Schema::hasTable('learner_booking_requests'));
            $this->assertTrue(Schema::hasTable('learner_booking_request_events'));
            $this->assertTrue(DB::selectOne("SELECT 1 FROM pg_trigger WHERE tgrelid = 'learner_booking_request_events'::regclass AND tgname = 'learner_booking_request_events_immutable' AND tgenabled = 'O'") !== null);

            $categoryId = (string) DB::table('driving_categories')->where('code', 'B')->value('id');
            app(StaffService::class)->update($actor['session_id'], $course['instructor_id'], [
                'category_ids' => [$categoryId],
            ], (string) Str::uuid7());
            $slots = app(AvailabilitySlotService::class);
            $publish = app(LearnerSlotPublicationService::class);
            $slot = $slots->create($actor['session_id'], [
                'instructor_id' => $course['instructor_id'],
                'starts_at' => '2026-10-25T02:00:00-07:00',
                'ends_at' => '2026-10-25T03:00:00-07:00',
            ], (string) Str::uuid7());
            $publication = $publish->publish($actor['session_id'], $slot['id'], $categoryId, 1, (string) Str::uuid7(), (string) Str::uuid7());
            $row = [
                'organization_id' => $actor['organization_id'],
                'availability_slot_id' => $slot['id'],
                'student_id' => $course['student_id'],
                'course_enrollment_id' => $course['id'],
                'publication_id' => $publication['id'],
                'created_at' => now(),
            ];

            $reject = function (callable $operation): void {
                try {
                    DB::transaction($operation);
                    $this->fail('Invalid learner booking binding was accepted.');
                } catch (QueryException $exception) {
                    $this->assertContains((string) $exception->getCode(), ['23503', '23505', '23514']);
                }
            };
            $reject(fn () => DB::table('learner_booking_course_bindings')->insert($row));
            $slots->book($actor['session_id'], $slot['id'], $course['student_id'], (string) Str::uuid7(), '"v1"');
            foreach ([
                ['organization_id' => $foreignActor['organization_id']],
                ['course_enrollment_id' => $foreign['id']],
                ['course_enrollment_id' => $otherStudent['id']],
                ['student_id' => $otherStudent['student_id']],
                ['publication_id' => (string) Str::uuid7()],
            ] as $invalid) {
                $reject(fn () => DB::table('learner_booking_course_bindings')->insert([...$row, ...$invalid]));
            }
            DB::table('learner_booking_course_bindings')->insert($row);
            $reject(fn () => DB::table('learner_booking_course_bindings')->insert($row));
            $reject(fn () => DB::table('learner_booking_course_bindings')->where('availability_slot_id', $slot['id'])->update(['course_enrollment_id' => $otherStudent['id']]));
            $reject(fn () => DB::table('learner_booking_course_bindings')->where('availability_slot_id', $slot['id'])->delete());
            $reject(fn () => DB::statement('TRUNCATE learner_booking_course_bindings'));

            $slots->cancel($actor['session_id'], $slot['id'], 'Test cancellation', (string) Str::uuid7(), '"v2"');
            $this->assertDatabaseHas('learner_booking_course_bindings', [
                'availability_slot_id' => $slot['id'],
                'course_enrollment_id' => $course['id'],
                'student_id' => $course['student_id'],
            ]);
            $this->assertSame(1, DB::table('learner_booking_course_bindings')->count());

            $second = $slots->create($actor['session_id'], [
                'instructor_id' => $course['instructor_id'],
                'starts_at' => '2026-10-25T12:00:00+01:00',
                'ends_at' => '2026-10-25T13:00:00+01:00',
            ], (string) Str::uuid7());
            $secondPublication = $publish->publish($actor['session_id'], $second['id'], $categoryId, 1, (string) Str::uuid7(), (string) Str::uuid7());
            $slots->book($actor['session_id'], $second['id'], $course['student_id'], (string) Str::uuid7(), '"v1"');
            DB::table('learner_booking_course_bindings')->insert([
                ...$row,
                'availability_slot_id' => $second['id'],
                'publication_id' => $secondPublication['id'],
            ]);

            $formalization = app(AvailabilityFormalizationService::class);
            $sessionsBefore = DB::table('training_sessions')->count();
            $ledgerBefore = DB::table('training_hour_ledger_entries')->count();
            try {
                $formalization->formalize($actor['session_id'], $second['id'], [
                    'course_enrollment_id' => $otherCourse['id'],
                ], (string) Str::uuid7(), '"v2"');
                $this->fail('A different active course of the same student was accepted.');
            } catch (ResourceDomainException $exception) {
                $this->assertStringContainsString('bound to another CourseEnrollment', $exception->getMessage());
            }
            $this->assertSame($sessionsBefore, DB::table('training_sessions')->count());
            $this->assertDatabaseHas('availability_slots', [
                'id' => $second['id'], 'version' => 2, 'training_session_id' => null,
            ]);
            $this->assertSame(2, DB::table('calendar_resource_claims')
                ->where('claim_owner_kind', 'availability_slot_booking')
                ->where('claim_owner_id', $second['id'])->count());

            $result = $formalization->formalize($actor['session_id'], $second['id'], [], (string) Str::uuid7(), '"v2"');
            $this->assertSame($course['id'], $result['training_session']['course_enrollment_id']);
            $this->assertSame('planned', $result['training_session']['status']);
            $this->assertSame($sessionsBefore + 1, DB::table('training_sessions')->count());
            $this->assertSame($ledgerBefore, DB::table('training_hour_ledger_entries')->count());
            $this->assertSame(0, DB::table('calendar_resource_claims')
                ->where('claim_owner_kind', 'availability_slot_booking')
                ->where('claim_owner_id', $second['id'])->count());
            $this->assertSame(2, DB::table('calendar_resource_claims')
                ->where('claim_owner_kind', 'training_session')
                ->where('claim_owner_id', $result['training_session']['id'])->count());
            $this->assertDatabaseHas('learner_booking_course_bindings', [
                'availability_slot_id' => $second['id'],
                'course_enrollment_id' => $course['id'],
            ]);
        } finally {
            DB::rollBack();
            CarbonImmutable::setTestNow();
        }
    }

    public function test_learner_http_routes_are_disabled_by_default_and_legacy_direct_booking_is_unavailable(): void
    {
        DB::beginTransaction();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-24T10:00:00+02:00'));

        try {
            $actor = $this->actor();
            FoundationSchema::grant($actor['membership_id'], 'calendar.book_for_student', ['organization']);
            $course = $this->course($actor);
            $foreignActor = $this->actor();
            $foreign = $this->course($foreignActor);
            $otherStudent = $this->course($actor);
            $instructorMembership = FoundationSchema::member($actor['organization_id']);
            $instructorUser = (string) DB::table('organization_memberships')->where('id', $instructorMembership)->value('user_id');
            DB::table('staff_membership_links')->insert([
                'id' => (string) Str::uuid7(),
                'organization_id' => $actor['organization_id'],
                'staff_profile_id' => $course['instructor_id'],
                'organization_membership_id' => $instructorMembership,
                'linked_at' => now(),
                'linked_by_user_id' => $actor['user_id'],
            ]);
            $identifier = Str::uuid7().'@example.test';
            $password = str_repeat('x', 16);
            app(LearningAccountService::class)->create($actor['session_id'], $course['student_id'], [
                'login_identifier' => $identifier,
                'language_code' => 'pl',
                'initial_password' => $password,
            ], (string) Str::uuid7());
            $plan = app(MigrationPlan::class);
            foreach ($plan->phaseSteps('write_fence') as $step) {
                if ($step['node_id'] !== 'MIG-CON-EVENTS') {
                    continue;
                }
                ControlledMigrationContext::enter('write_fence', $step['node_id'], $plan->executionIdentity());
                try {
                    $migration = require base_path($step['migration_file']);
                    $migration->up();
                } finally {
                    ControlledMigrationContext::leave();
                }
            }
            DB::statement('ALTER TABLE audit_logs VALIDATE CONSTRAINT audit_scope_actor_entity_closed');

            foreach ([
                'learner-slot-publication' => app(Stage5LearnerSlotPublicationMigrationPlan::class),
                'learner-audit' => app(Stage5LearnerAuditMigrationPlan::class),
                'learner-booking-course-binding' => app(Stage5LearnerBookingCourseBindingMigrationPlan::class),
                'learner-booking-requests' => app(Stage5LearnerBookingOfficeRequestMigrationPlan::class),
            ] as $name => $extension) {
                $this->assertSame(0, Artisan::call('migration:stage5:'.$name.':plan:validate', ['--json' => true]), Artisan::output());
                foreach (['preflight', 'expand', 'validate'] as $phase) {
                    $this->assertSame(0, Artisan::call('migration:stage5:'.$name.':controlled', [
                        '--plan' => $extension->identity(),
                        '--execution' => $extension->executionIdentity(),
                        '--phase' => $phase,
                        '--force' => true,
                    ]), Artisan::output());
                    foreach ($extension->phaseSteps($phase) as $step) {
                        $this->assertTrue(DB::table('migrations')->where('migration', $step['migration_name'])->exists());
                    }
                }
            }

            $categoryId = (string) DB::table('driving_categories')->where('code', 'B')->value('id');
            app(StaffService::class)->update($actor['session_id'], $course['instructor_id'], [
                'category_ids' => [$categoryId],
            ], (string) Str::uuid7());
            $slots = app(AvailabilitySlotService::class);
            $publish = app(LearnerSlotPublicationService::class);
            $slot = $slots->create($actor['session_id'], [
                'instructor_id' => $course['instructor_id'],
                'starts_at' => '2026-10-25T02:00:00-07:00',
                'ends_at' => '2026-10-25T03:00:00-07:00',
            ], (string) Str::uuid7());
            $publication = $publish->publish($actor['session_id'], $slot['id'], $categoryId, 1, (string) Str::uuid7(), (string) Str::uuid7());
            $base = '/api/v1/learner/courses';
            $book = $base.'/'.$course['id'].'/slots/'.$slot['id'].'/book';
            $payload = ['publication_id' => $publication['id']];
            $headers = ['Idempotency-Key' => (string) Str::uuid7(), 'If-Match' => '"v1"'];
            config(['learner_booking.enabled' => false]);
            $this->assertFalse(config('learner_booking.enabled'));
            $this->getJson($base)->assertNotFound();
            $this->get('/moje-jazdy')->assertNotFound();
            $this->get('/learner.webmanifest')->assertNotFound();
            $this->get('/learner-sw.js')->assertNotFound();
            $this->postJson($book, $payload, $headers)->assertNotFound();

            config(['learner_booking.enabled' => true]);
            $this->withoutVite();
            $learnerPage = $this->get('/moje-jazdy')->assertOk()->assertSee('learner-booking-enabled', false);
            $this->assertStringContainsString('no-store', (string) $learnerPage->headers->get('Cache-Control'));
            $this->get('/login?return_url=%2Fmoje-jazdy')->assertOk();
            $this->get('/learner.webmanifest')->assertNotFound();
            $this->get('/learner-sw.js')->assertNotFound();
            $this->getJson($base)->assertUnauthorized();
            $this->getJson($base.'/'.$course['id'].'/bookings')->assertUnauthorized();
            $this->postJson($book, $payload, $headers)->assertUnauthorized();
            $login = $this->postJson('/api/v1/auth/login', [
                'identifier' => $identifier,
                'password' => $password,
                'return_url' => '/moje-jazdy',
            ])->assertOk()->assertJsonPath('return_url', '/moje-jazdy');
            $sessionId = (string) $login->json('id');
            // Laravel's feature client does not automatically retain response cookies.
            // Carry the actual encrypted session cookie, including the regenerated ID.
            $cookieName = (string) config('session.cookie');
            $cookie = $login->getCookie($cookieName, false);
            $this->assertNotNull($cookie);
            $this->withUnencryptedCookie($cookieName, (string) $cookie->getValue())->withCredentials();
            $manifestResponse = $this->get('/learner.webmanifest')->assertOk()->assertHeader('Content-Type', 'application/manifest+json; charset=utf-8');
            $manifest = json_decode($manifestResponse->getContent(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('/moje-jazdy', $manifest['start_url']);
            $this->assertSame('standalone', $manifest['display']);
            $worker = $this->get('/learner-sw.js')->assertOk()->assertHeader('Service-Worker-Allowed', '/');
            $this->assertStringContainsString('never cache authenticated HTML, API data, or session responses', $worker->getContent());
            $this->getJson($base)->assertOk()->assertJsonCount(1, 'items')
                ->assertJsonPath('items.0.id', $course['id'])
                ->assertJsonPath('next_cursor', null);
            $this->getJson($base.'/'.$otherStudent['id'].'/offers')->assertNotFound();
            $this->getJson($base.'/'.$foreign['id'].'/offers')->assertNotFound();
            $this->getJson($base.'/'.$course['id'].'/offers?student_id='.$otherStudent['student_id'])->assertUnprocessable();
            $this->getJson($base.'/'.$course['id'].'/offers')->assertOk()
                ->assertJsonCount(1, 'items')->assertJsonPath('items.0.publication_id', $publication['id']);
            $this->getJson($base.'/'.$course['id'].'/upcoming')->assertOk()->assertJsonCount(0, 'items');

            $courseUrl = $base.'/'.$course['id'];
            $slotUrl = $courseUrl.'/slots/'.$slot['id'];
            foreach ([false, true] as $globalEnabled) {
                config(['learner_booking.enabled' => $globalEnabled]);
                DB::table('organization_settings')->where('organization_id', $actor['organization_id'])
                    ->update(['preferences' => json_encode(['learner_booking' => ['enabled' => $globalEnabled === false]])]);
                $this->get('/moje-jazdy')->assertNotFound();
                $this->get('/learner.webmanifest')->assertNotFound();
                $this->get('/learner-sw.js')->assertNotFound();
                foreach (['offers', 'upcoming', 'bookings', 'booking-requests'] as $projection) {
                    $this->getJson($courseUrl.'/'.$projection)->assertNotFound();
                }
                $this->postJson($book, $payload, $headers)->assertNotFound();
                $this->postJson($slotUrl.'/booking-requests', $payload, $headers)->assertNotFound();
                $this->postJson($slotUrl.'/cancel', [], $headers)->assertNotFound();
                $this->postJson($slotUrl.'/reschedule', [
                    'publication_id' => $publication['id'],
                    'new_slot_id' => (string) Str::uuid7(),
                    'new_slot_version' => 1,
                ], $headers)->assertNotFound();
                $this->assertDatabaseCount('learner_booking_course_bindings', 0);
                $this->assertDatabaseCount('notifications', 0);
            }
            config(['learner_booking.enabled' => true]);
            DB::table('organization_settings')->where('organization_id', $actor['organization_id'])
                ->update(['preferences' => json_encode(['learner_booking' => ['enabled' => true]])]);

            $this->postJson($book, $payload, $headers)->assertUnprocessable();
            $this->postJson($book, $payload, [...$headers, 'If-Match' => '*'])->assertUnprocessable();
            $this->postJson($book, [...$payload, 'student_id' => $otherStudent['student_id']], $headers)->assertUnprocessable();
            $this->postJson($book, [...$payload, 'organization_id' => $foreignActor['organization_id']], $headers)->assertUnprocessable();
            $this->assertSame(0, DB::table('learner_booking_course_bindings')->count());

            $requestPath = $base.'/'.$course['id'].'/slots/'.$slot['id'].'/booking-requests';
            $requestReceipt = $this->postJson($requestPath, $payload, $headers)->assertCreated()
                ->assertJsonPath('status', 'pending')
                ->assertJsonPath('slot_id', $slot['id']);
            $requestId = (string) $requestReceipt->json('id');
            $this->assertStringContainsString('no-store', (string) $requestReceipt->headers->get('Cache-Control'));
            $this->assertDatabaseHas('availability_slots', ['id' => $slot['id'], 'status' => 'available', 'version' => 1, 'booked_student_id' => null]);
            $this->assertSame(0, DB::table('calendar_resource_claims')->where('claim_owner_kind', 'availability_slot_booking')->where('claim_owner_id', $slot['id'])->count());
            $this->assertSame(0, DB::table('learner_booking_course_bindings')->count());

            FoundationSchema::grant($actor['membership_id'], 'learner_booking_requests.review', ['organization']);
            $approved = app(LearnerBookingRequestService::class)->approve(
                $actor['session_id'], $requestId, 1, (string) Str::uuid7(), (string) Str::uuid7(),
            );
            $this->assertSame('approved', $approved['status']);
            $this->assertSame(2, $approved['version']);
            $this->assertDatabaseCount('learner_booking_request_events', 2);
            $this->assertDatabaseHas('availability_slots', ['id' => $slot['id'], 'status' => 'booked', 'version' => 2, 'booked_student_id' => $course['student_id']]);
            $this->assertDatabaseCount('notifications', 0);
            $this->getJson($base.'/'.$course['id'].'/offers')->assertOk()->assertJsonCount(0, 'items');
            $this->assertSame(1, DB::table('learner_booking_course_bindings')->count());
            $this->getJson($base.'/'.$course['id'].'/bookings')->assertOk()->assertJsonCount(1, 'items')
                ->assertJsonPath('items.0.slot_id', $slot['id'])
                ->assertJsonPath('items.0.course_enrollment_id', $course['id'])
                ->assertJsonPath('items.0.status', 'booked')
                ->assertJsonPath('next_cursor', null);
            $this->getJson($base.'/'.$otherStudent['id'].'/bookings')->assertNotFound();
            $this->getJson($base.'/'.$foreign['id'].'/bookings')->assertNotFound();
            $this->getJson($base.'/'.$course['id'].'/bookings?limit=51')->assertUnprocessable();
            $newSlot = $slots->create($actor['session_id'], [
                'instructor_id' => $course['instructor_id'],
                'starts_at' => '2026-10-25T12:00:00+01:00',
                'ends_at' => '2026-10-25T13:00:00+01:00',
            ], (string) Str::uuid7());
            $newPublication = $publish->publish($actor['session_id'], $newSlot['id'], $categoryId, 1, (string) Str::uuid7(), (string) Str::uuid7());
            $rescheduleUrl = $base.'/'.$course['id'].'/slots/'.$slot['id'].'/reschedule';
            $rescheduleHeaders = ['Idempotency-Key' => (string) Str::uuid7(), 'If-Match' => '"v2"'];
            $reschedulePayload = ['publication_id' => $newPublication['id'], 'new_slot_id' => $newSlot['id'], 'new_slot_version' => 1];
            $moved = $this->postJson($rescheduleUrl, $reschedulePayload, $rescheduleHeaders)->assertOk()
                ->assertHeader('ETag', '"v2"')->assertJsonPath('slot_id', $newSlot['id'])
                ->assertJsonPath('previous_slot_id', $slot['id'])->assertJsonPath('status', 'booked');
            $this->postJson($rescheduleUrl, $reschedulePayload, $rescheduleHeaders)->assertOk()->assertExactJson($moved->json());
            $this->assertDatabaseCount('notifications', 2);
            $reminders = app(LearnerBookingReminderService::class);
            $this->assertSame(0, $reminders->run());
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-24T14:00:00+02:00'));
            config(['learner_booking.enabled' => false]);
            $this->assertSame(0, $reminders->run());
            config(['learner_booking.enabled' => true]);
            DB::table('organization_settings')->where('organization_id', $actor['organization_id'])
                ->update(['preferences' => json_encode(['learner_booking' => ['enabled' => false]])]);
            $this->assertSame(0, $reminders->run());
            DB::table('organization_settings')->where('organization_id', $actor['organization_id'])
                ->update(['preferences' => json_encode(['learner_booking' => ['enabled' => true]])]);
            $this->assertSame(1, $reminders->run());
            $this->assertSame(0, $reminders->run());
            // Reminder-window coverage advances the frozen clock; restore the booking baseline
            // before asserting cancellation against the configured 24-hour cutoff.
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-24T10:00:00+02:00'));
            $this->assertSame(1, DB::table('notifications')->where('type', 'learner_booking.reminder')
                ->where('organization_membership_id', $instructorMembership)
                ->where('payload->slot_id', $newSlot['id'])->count());
            $this->assertDatabaseHas('availability_slots', ['id' => $slot['id'], 'status' => 'cancelled', 'booked_student_id' => null, 'version' => 3]);
            $this->assertDatabaseHas('availability_slots', ['id' => $newSlot['id'], 'status' => 'booked', 'booked_student_id' => $course['student_id'], 'version' => 2]);
            $this->assertDatabaseCount('learner_booking_course_bindings', 2);
            $this->getJson($base.'/'.$course['id'].'/bookings')->assertOk()->assertJsonCount(2, 'items');
            $cancelUrl = $base.'/'.$course['id'].'/slots/'.$newSlot['id'].'/cancel';
            $cancelHeaders = ['Idempotency-Key' => (string) Str::uuid7(), 'If-Match' => '"v2"'];
            $cancelled = $this->postJson($cancelUrl, [], $cancelHeaders)->assertOk()
                ->assertHeader('ETag', '"v3"')
                ->assertJsonPath('status', 'cancelled');
            $this->postJson($cancelUrl, [], $cancelHeaders)->assertOk()->assertExactJson($cancelled->json());
            $this->assertDatabaseCount('notifications', 4);
            $this->assertSame(0, $reminders->run());
            $this->assertSame(4, DB::table('notifications')->where('organization_id', $actor['organization_id'])
                ->where('organization_membership_id', $instructorMembership)->where('user_id', $instructorUser)->count());
            $this->assertSame(1, DB::table('notifications')->where('type', 'learner_booking.booked')->count());
            $this->assertSame(2, DB::table('notifications')->where('type', 'learner_booking.cancelled')->count());
            $this->assertSame(4, DB::table('notifications')->distinct()->count('source_event_id'));
            $this->getJson($base.'/'.$course['id'].'/bookings')->assertOk()->assertJsonPath('items.0.status', 'cancelled');
            $this->assertDatabaseHas('learner_booking_course_bindings', ['availability_slot_id' => $slot['id']]);
            $this->assertDatabaseHas('learner_booking_course_bindings', ['availability_slot_id' => $newSlot['id']]);
            $this->assertDatabaseHas('availability_slots', ['id' => $newSlot['id'], 'status' => 'cancelled', 'booked_student_id' => null]);
            $this->assertSame(0, DB::table('training_hour_ledger_entries')->count());

            DB::table('auth_sessions')->where('id', $sessionId)->update(['revoked_at' => now()]);
            $this->postJson($book, $payload, $headers)->assertNotFound();
            $this->postJson($cancelUrl, [], $cancelHeaders)->assertUnauthorized();
            $this->getJson($base)->assertUnauthorized();
        } finally {
            config(['learner_booking.enabled' => false]);
            DB::rollBack();
            CarbonImmutable::setTestNow();
        }
    }

    public function test_learner_booking_command_commits_once_and_isolates_replay(): void
    {
        DB::beginTransaction();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-24T10:00:00+02:00'));

        try {
            $actor = $this->actor();
            FoundationSchema::grant($actor['membership_id'], 'calendar.book_for_student', ['organization']);
            $course = $this->course($actor);
            $foreignActor = $this->actor();
            $foreign = $this->course($foreignActor);
            $otherStudent = $this->course($actor);
            $learner = $this->login($actor, $course['student_id']);
            $otherLearner = $this->login($actor, $otherStudent['student_id']);
            $foreignLearner = $this->login($foreignActor, $foreign['student_id']);
            $plan = app(MigrationPlan::class);
            foreach ($plan->phaseSteps('write_fence') as $step) {
                if ($step['node_id'] !== 'MIG-CON-EVENTS') {
                    continue;
                }
                ControlledMigrationContext::enter('write_fence', $step['node_id'], $plan->executionIdentity());
                try {
                    $migration = require base_path($step['migration_file']);
                    $migration->up();
                } finally {
                    ControlledMigrationContext::leave();
                }
            }
            DB::statement('ALTER TABLE audit_logs VALIDATE CONSTRAINT audit_scope_actor_entity_closed');

            foreach ([
                'learner-slot-publication' => app(Stage5LearnerSlotPublicationMigrationPlan::class),
                'learner-audit' => app(Stage5LearnerAuditMigrationPlan::class),
                'learner-booking-course-binding' => app(Stage5LearnerBookingCourseBindingMigrationPlan::class),
                'learner-booking-requests' => app(Stage5LearnerBookingOfficeRequestMigrationPlan::class),
            ] as $name => $extension) {
                $this->assertSame(0, Artisan::call('migration:stage5:'.$name.':plan:validate', ['--json' => true]), Artisan::output());
                foreach (['preflight', 'expand', 'validate'] as $phase) {
                    $this->assertSame(0, Artisan::call('migration:stage5:'.$name.':controlled', [
                        '--plan' => $extension->identity(),
                        '--execution' => $extension->executionIdentity(),
                        '--phase' => $phase,
                        '--force' => true,
                    ]), Artisan::output());
                    foreach ($extension->phaseSteps($phase) as $step) {
                        $this->assertTrue(DB::table('migrations')->where('migration', $step['migration_name'])->exists());
                    }
                }
            }

            $categoryId = (string) DB::table('driving_categories')->where('code', 'B')->value('id');
            app(StaffService::class)->update($actor['session_id'], $course['instructor_id'], [
                'category_ids' => [$categoryId],
            ], (string) Str::uuid7());
            $slots = app(AvailabilitySlotService::class);
            $publish = app(LearnerSlotPublicationService::class);
            $slot = $slots->create($actor['session_id'], [
                'instructor_id' => $course['instructor_id'],
                'starts_at' => '2026-10-25T10:00:00+01:00',
                'ends_at' => '2026-10-25T11:00:00+01:00',
            ], (string) Str::uuid7());
            $publication = $publish->publish($actor['session_id'], $slot['id'], $categoryId, 1, (string) Str::uuid7(), (string) Str::uuid7());
            $service = app(LearnerBookingService::class);
            $key = (string) Str::uuid7();
            $request = (string) Str::uuid7();
            $auditBefore = DB::table('audit_logs')->count();
            $eventsBefore = DB::table('domain_events')->count();
            $outboxBefore = DB::table('outbox_messages')->count();
            $ledgerBefore = DB::table('training_hour_ledger_entries')->count();
            $result = $service->book($learner['session_id'], $learner['framework_id'], $course['id'], (string) $publication['id'], $slot['id'], 1, $key, $request);
            $this->assertSame('booked', $result['status']);
            $this->assertSame(2, $result['slot_version']);
            $this->assertSame($course['id'], $result['course_enrollment_id']);
            $this->assertSame($result, $service->book($learner['session_id'], $learner['framework_id'], $course['id'], (string) $publication['id'], $slot['id'], 1, $key, (string) Str::uuid7()));

            foreach ([
                [$otherLearner, $otherStudent['id'], $key, 1],
                [$foreignLearner, $foreign['id'], $key, 1],
                [$learner, $course['id'], $key, 2],
                [$learner, $course['id'], (string) Str::uuid7(), 1],
            ] as [$identity, $targetCourse, $retryKey, $version]) {
                try {
                    $service->book($identity['session_id'], $identity['framework_id'], $targetCourse, (string) $publication['id'], $slot['id'], $version, $retryKey, (string) Str::uuid7());
                    $this->fail('Invalid booking or replay was accepted.');
                } catch (ResourceDomainException $exception) {
                    $this->assertNotEmpty($exception->getMessage());
                }
            }

            $this->assertDatabaseHas('availability_slots', ['id' => $slot['id'], 'booked_student_id' => $course['student_id'], 'version' => 2]);
            $this->assertDatabaseHas('learner_booking_course_bindings', ['availability_slot_id' => $slot['id'], 'course_enrollment_id' => $course['id'], 'publication_id' => $publication['id']]);
            $this->assertDatabaseHas('audit_logs', ['request_id' => $request, 'actor_kind' => 'learner', 'actor_user_id' => $learner['user_id'], 'actor_organization_membership_id' => null, 'action' => 'availability.slot.booked']);
            $this->assertSame(2, DB::table('calendar_resource_claims')->where('claim_owner_kind', 'availability_slot_booking')->where('claim_owner_id', $slot['id'])->count());
            $this->assertSame(1, DB::table('availability_slot_lifecycle_events')->where('availability_slot_id', $slot['id'])->where('event_type', 'booked')->count());
            $this->assertSame(1, DB::table('learner_booking_course_bindings')->count());
            $this->assertSame($auditBefore + 1, DB::table('audit_logs')->count());
            $this->assertSame($eventsBefore + 1, DB::table('domain_events')->count());
            $this->assertSame($outboxBefore + 1, DB::table('outbox_messages')->count());
            $this->assertSame($ledgerBefore, DB::table('training_hour_ledger_entries')->count());

            config(['learner_booking.enabled' => true]);
            $preferences = json_decode((string) DB::table('organization_settings')
                ->where('organization_id', $actor['organization_id'])->value('preferences'), true);
            $preferences['learner_booking']['enabled'] = true;
            DB::table('organization_settings')->where('organization_id', $actor['organization_id'])
                ->update(['preferences' => json_encode($preferences, JSON_THROW_ON_ERROR)]);
            $requestSlot = $slots->create($actor['session_id'], [
                'instructor_id' => $course['instructor_id'],
                'starts_at' => '2026-10-25T12:00:00+01:00',
                'ends_at' => '2026-10-25T13:00:00+01:00',
            ], (string) Str::uuid7());
            $requestPublication = $publish->publish(
                $actor['session_id'], $requestSlot['id'], $categoryId, 1, (string) Str::uuid7(), (string) Str::uuid7(),
            );
            $requestService = app(LearnerBookingRequestService::class);
            $requestKey = (string) Str::uuid7();
            $requestReceipt = $requestService->submit(
                $learner['session_id'], $learner['framework_id'], $course['id'],
                $requestPublication['id'], $requestSlot['id'], 1, $requestKey, (string) Str::uuid7(),
            );
            $this->assertSame('pending', $requestReceipt['status']);
            $this->assertDatabaseHas('availability_slots', ['id' => $requestSlot['id'], 'status' => 'available', 'version' => 1]);
            $this->assertSame(0, DB::table('calendar_resource_claims')->where('claim_owner_kind', 'availability_slot_booking')->where('claim_owner_id', $requestSlot['id'])->count());

            // The organization policy is enforced on direct learner commands, not only in the UI.
            $preferences = json_decode((string) DB::table('organization_settings')
                ->where('organization_id', $actor['organization_id'])->value('preferences'), true);
            $preferences['learner_booking'] = [
                'enabled' => true,
                'mode' => 'instant',
                'max_upcoming_bookings' => 1,
                'minimum_booking_notice_hours' => 12,
                'cancellation_cutoff_hours' => 26,
                'reschedule_cutoff_hours' => 26,
            ];
            DB::table('organization_settings')->where('organization_id', $actor['organization_id'])
                ->update(['preferences' => json_encode($preferences, JSON_THROW_ON_ERROR)]);

            try {
                $service->book($learner['session_id'], $learner['framework_id'], $course['id'],
                    (string) $requestPublication['id'], $requestSlot['id'], 1, (string) Str::uuid7(), (string) Str::uuid7());
                $this->fail('School upcoming-booking cap was not enforced.');
            } catch (ResourceDomainException $exception) {
                $this->assertStringContainsString('maximum number', $exception->getMessage());
            }
            try {
                $service->cancel($learner['session_id'], $learner['framework_id'], $course['id'],
                    $slot['id'], 2, (string) Str::uuid7(), (string) Str::uuid7());
                $this->fail('School cancellation cutoff was not enforced.');
            } catch (ResourceDomainException $exception) {
                $this->assertStringContainsString('cancellation deadline', $exception->getMessage());
            }
            try {
                $service->reschedule($learner['session_id'], $learner['framework_id'], $course['id'],
                    $slot['id'], 2, (string) $requestPublication['id'], $requestSlot['id'], 1,
                    (string) Str::uuid7(), (string) Str::uuid7());
                $this->fail('School rescheduling cutoff was not enforced.');
            } catch (ResourceDomainException $exception) {
                $this->assertStringContainsString('rescheduling deadline', $exception->getMessage());
            }
            $this->assertDatabaseHas('availability_slots', ['id' => $slot['id'], 'status' => 'booked', 'version' => 2]);
            $this->assertDatabaseHas('availability_slots', ['id' => $requestSlot['id'], 'status' => 'available', 'version' => 1]);

            FoundationSchema::grant($actor['membership_id'], 'learner_booking_requests.review', ['organization']);
            $approvalKey = (string) Str::uuid7();
            $approved = $requestService->approve($actor['session_id'], $requestReceipt['id'], 1, $approvalKey, (string) Str::uuid7());
            $this->assertSame('approved', $approved['status']);
            $this->assertSame(2, $approved['version']);
            $this->assertEqualsCanonicalizing($approved, $requestService->approve($actor['session_id'], $requestReceipt['id'], 1, $approvalKey, (string) Str::uuid7()));
            $this->assertDatabaseHas('availability_slots', ['id' => $requestSlot['id'], 'status' => 'booked', 'version' => 2]);
            $this->assertDatabaseHas('learner_booking_course_bindings', [
                'availability_slot_id' => $requestSlot['id'],
                'course_enrollment_id' => $course['id'],
                'publication_id' => $requestPublication['id'],
            ]);
            $this->assertSame(2, DB::table('learner_booking_request_events')->where('request_id', $requestReceipt['id'])->count());
            $preferences['learner_booking']['mode'] = 'office_approval';
            DB::table('organization_settings')->where('organization_id', $actor['organization_id'])
                ->update(['preferences' => json_encode($preferences, JSON_THROW_ON_ERROR)]);
            try {
                DB::transaction(fn () => DB::table('learner_booking_request_events')->where('request_id', $requestReceipt['id'])->delete());
                $this->fail('Learner booking request history must be immutable.');
            } catch (QueryException $exception) {
                $this->assertSame('23514', (string) $exception->getCode());
            }

            $makeRequest = function (string $startsAt) use ($slots, $publish, $actor, $course, $learner, $categoryId, $requestService): array {
                $slot = $slots->create($actor['session_id'], [
                    'instructor_id' => $course['instructor_id'],
                    'starts_at' => $startsAt,
                    'ends_at' => CarbonImmutable::parse($startsAt)->addHour()->toIso8601String(),
                ], (string) Str::uuid7());
                $publication = $publish->publish(
                    $actor['session_id'], $slot['id'], $categoryId, 1, (string) Str::uuid7(), (string) Str::uuid7(),
                );
                $receipt = $requestService->submit(
                    $learner['session_id'], $learner['framework_id'], $course['id'],
                    $publication['id'], $slot['id'], 1, (string) Str::uuid7(), (string) Str::uuid7(),
                );

                return ['slot' => $slot, 'publication' => $publication, 'receipt' => $receipt];
            };

            $withdrawal = $makeRequest('2026-10-25T14:00:00+02:00');
            $withdrawKey = (string) Str::uuid7();
            $withdrawn = $requestService->withdraw(
                $learner['session_id'], $learner['framework_id'], $course['id'],
                $withdrawal['receipt']['id'], 1, $withdrawKey, (string) Str::uuid7(),
            );
            $this->assertSame('withdrawn', $withdrawn['status']);
            $this->assertEqualsCanonicalizing($withdrawn, $requestService->withdraw(
                $learner['session_id'], $learner['framework_id'], $course['id'],
                $withdrawal['receipt']['id'], 1, $withdrawKey, (string) Str::uuid7(),
            ));
            $this->assertDatabaseHas('availability_slots', ['id' => $withdrawal['slot']['id'], 'status' => 'available', 'version' => 1]);

            $rejection = $makeRequest('2026-10-25T16:00:00+02:00');
            $rejectKey = (string) Str::uuid7();
            $rejected = $requestService->reject(
                $actor['session_id'], $rejection['receipt']['id'], 1, 'Biuro nie może przyjąć tego terminu.',
                $rejectKey, (string) Str::uuid7(),
            );
            $this->assertSame('rejected', $rejected['status']);
            $this->assertEqualsCanonicalizing($rejected, $requestService->reject(
                $actor['session_id'], $rejection['receipt']['id'], 1, 'Biuro nie może przyjąć tego terminu.',
                $rejectKey, (string) Str::uuid7(),
            ));
            $this->assertDatabaseHas('availability_slots', ['id' => $rejection['slot']['id'], 'status' => 'available', 'version' => 1]);

            $stale = $makeRequest('2026-10-25T18:00:00+02:00');
            app(LearnerSlotPublicationService::class)->withdraw(
                $actor['session_id'], $stale['slot']['id'], $stale['publication']['id'],
                (string) Str::uuid7(), (string) Str::uuid7(),
            );
            $conflictKey = (string) Str::uuid7();
            $conflict = $requestService->approve(
                $actor['session_id'], $stale['receipt']['id'], 1, $conflictKey, (string) Str::uuid7(),
            );
            $this->assertSame('conflict', $conflict['status']);
            $this->assertEqualsCanonicalizing($conflict, $requestService->approve(
                $actor['session_id'], $stale['receipt']['id'], 1, $conflictKey, (string) Str::uuid7(),
            ));
            $this->assertDatabaseHas('availability_slots', ['id' => $stale['slot']['id'], 'status' => 'available', 'version' => 1]);

            DB::table('auth_sessions')->where('id', $learner['session_id'])->update(['revoked_at' => now()]);
            try {
                $service->book($learner['session_id'], $learner['framework_id'], $course['id'], (string) $publication['id'], $slot['id'], 1, $key, (string) Str::uuid7());
                $this->fail('Revoked learner replay was accepted.');
            } catch (AuthenticationException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            }
        } finally {
            DB::rollBack();
            CarbonImmutable::setTestNow();
        }
    }

    public function test_two_independent_postgres_sessions_contend_for_one_learner_booking(): void
    {
        $schema = 'learner_race_'.str_replace('-', '', (string) Str::uuid7());
        $original = config('database.connections.pgsql.search_path');
        DB::statement('CREATE SCHEMA '.$schema);
        config(['database.connections.pgsql.search_path' => $schema]);
        DB::purge('pgsql');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-24T10:00:00+02:00'));

        try {
            FoundationSchema::reset();
            DB::beginTransaction();
            $actor = $this->actor();
            FoundationSchema::grant($actor['membership_id'], 'calendar.book_for_student', ['organization']);
            $course = $this->course($actor);
            $otherStudent = $this->course($actor);
            $learner = $this->login($actor, $course['student_id']);
            $otherLearner = $this->login($actor, $otherStudent['student_id']);
            $plan = app(MigrationPlan::class);
            foreach ($plan->phaseSteps('write_fence') as $step) {
                if ($step['node_id'] !== 'MIG-CON-EVENTS') {
                    continue;
                }
                ControlledMigrationContext::enter('write_fence', $step['node_id'], $plan->executionIdentity());
                try {
                    $migration = require base_path($step['migration_file']);
                    $migration->up();
                } finally {
                    ControlledMigrationContext::leave();
                }
            }
            DB::statement('ALTER TABLE audit_logs VALIDATE CONSTRAINT audit_scope_actor_entity_closed');

            foreach ([
                'learner-slot-publication' => app(Stage5LearnerSlotPublicationMigrationPlan::class),
                'learner-audit' => app(Stage5LearnerAuditMigrationPlan::class),
                'learner-booking-course-binding' => app(Stage5LearnerBookingCourseBindingMigrationPlan::class),
            ] as $name => $extension) {
                $this->assertSame(0, Artisan::call('migration:stage5:'.$name.':plan:validate', ['--json' => true]), Artisan::output());
                foreach (['preflight', 'expand', 'validate'] as $phase) {
                    $this->assertSame(0, Artisan::call('migration:stage5:'.$name.':controlled', [
                        '--plan' => $extension->identity(),
                        '--execution' => $extension->executionIdentity(),
                        '--phase' => $phase,
                        '--force' => true,
                    ]), Artisan::output());
                    foreach ($extension->phaseSteps($phase) as $step) {
                        $this->assertTrue(DB::table('migrations')->where('migration', $step['migration_name'])->exists());
                    }
                }
            }

            $categoryId = (string) DB::table('driving_categories')->where('code', 'B')->value('id');
            app(StaffService::class)->update($actor['session_id'], $course['instructor_id'], [
                'category_ids' => [$categoryId],
            ], (string) Str::uuid7());
            $slots = app(AvailabilitySlotService::class);
            $publish = app(LearnerSlotPublicationService::class);
            $slot = $slots->create($actor['session_id'], [
                'instructor_id' => $course['instructor_id'],
                'starts_at' => '2026-10-25T10:00:00+01:00',
                'ends_at' => '2026-10-25T11:00:00+01:00',
            ], (string) Str::uuid7());
            $publication = $publish->publish($actor['session_id'], $slot['id'], $categoryId, 1, (string) Str::uuid7(), (string) Str::uuid7());
            DB::commit();

            // The first command runs to completion inside an outer transaction.
            // A second independent connection must encounter the still-held lock.
            $config = config('database.connections.pgsql');
            config(['database.connections.learner_race' => $config]);
            $first = DB::connection('pgsql');
            $second = DB::connection('learner_race');
            $this->assertNotSame($first->scalar('select pg_backend_pid()'), $second->scalar('select pg_backend_pid()'));
            $second->statement("SET lock_timeout = '300ms'");
            $first->beginTransaction();
            $winner = app(LearnerBookingService::class)->book(
                $learner['session_id'], $learner['framework_id'], $course['id'],
                (string) $publication['id'], $slot['id'], 1, (string) Str::uuid7(), (string) Str::uuid7(),
            );
            $this->assertSame('booked', $winner['status']);
            $this->assertSame('available', $second->table('availability_slots')->where('id', $slot['id'])->value('status'));

            DB::setDefaultConnection('learner_race');

            // The office endpoint and learner endpoint share the same slot-row lock.
            // While the learner transaction is still open, an office booking must wait
            // rather than commit a second owner for the same published slot.
            try {
                app(AvailabilitySlotService::class)->book(
                    $actor['session_id'], $slot['id'], $otherStudent['student_id'],
                    (string) Str::uuid7(), '"v1"',
                );
                $this->fail('Office booking bypassed the learner-held slot lock.');
            } catch (QueryException $exception) {
                $this->assertSame('55P03', (string) $exception->getCode());
            }

            try {
                app(LearnerBookingService::class)->book(
                    $otherLearner['session_id'], $otherLearner['framework_id'], $otherStudent['id'],
                    (string) $publication['id'], $slot['id'], 1, (string) Str::uuid7(), (string) Str::uuid7(),
                );
                $this->fail('Concurrent booking did not encounter the held transaction lock.');
            } catch (QueryException $exception) {
                $this->assertSame('55P03', (string) $exception->getCode());
            } finally {
                DB::setDefaultConnection('pgsql');
            }

            $first->commit();
            DB::setDefaultConnection('learner_race');
            try {
                app(LearnerBookingService::class)->book(
                    $otherLearner['session_id'], $otherLearner['framework_id'], $otherStudent['id'],
                    (string) $publication['id'], $slot['id'], 1, (string) Str::uuid7(), (string) Str::uuid7(),
                );
                $this->fail('Second learner booked the committed slot.');
            } catch (ResourceDomainException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            }

            // After the winning learner transaction commits, the office path must
            // observe the terminal booked state and still reject the stale v1 write.
            try {
                app(AvailabilitySlotService::class)->book(
                    $actor['session_id'], $slot['id'], $otherStudent['student_id'],
                    (string) Str::uuid7(), '"v1"',
                );
                $this->fail('Office booking overwrote the committed learner booking.');
            } catch (ResourceDomainException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            } finally {
                DB::setDefaultConnection('pgsql');
            }

            $this->assertDatabaseHas('availability_slots', ['id' => $slot['id'], 'booked_student_id' => $course['student_id'], 'version' => 2]);
            $this->assertSame(1, DB::table('learner_booking_course_bindings')->count());
            $this->assertSame(2, DB::table('calendar_resource_claims')->where('claim_owner_id', $slot['id'])->count());
            $this->assertSame(1, DB::table('availability_slot_lifecycle_events')->where('availability_slot_id', $slot['id'])->where('event_type', 'booked')->count());
            $this->assertSame(1, DB::table('audit_logs')->where('entity_id', $slot['id'])->where('actor_kind', 'learner')->where('action', 'availability.slot.booked')->count());
            $this->assertSame(0, DB::table('training_hour_ledger_entries')->count());

            // Exercise the reverse winner: an office booking owns the slot first,
            // and the learner endpoint must not create a second booking binding.
            $officeSlot = $slots->create($actor['session_id'], [
                'instructor_id' => $course['instructor_id'],
                'starts_at' => '2026-10-25T12:00:00+01:00',
                'ends_at' => '2026-10-25T13:00:00+01:00',
            ], (string) Str::uuid7());
            $officePublication = $publish->publish(
                $actor['session_id'], $officeSlot['id'], $categoryId, 1, (string) Str::uuid7(), (string) Str::uuid7(),
            );

            $first->beginTransaction();
            $officeWinner = $slots->book(
                $actor['session_id'], $officeSlot['id'], $course['student_id'],
                (string) Str::uuid7(), '"v1"',
            );
            $this->assertSame('booked', $officeWinner['status']);
            DB::setDefaultConnection('learner_race');
            try {
                app(LearnerBookingService::class)->book(
                    $otherLearner['session_id'], $otherLearner['framework_id'], $otherStudent['id'],
                    (string) $officePublication['id'], $officeSlot['id'], 1, (string) Str::uuid7(), (string) Str::uuid7(),
                );
                $this->fail('Learner booking bypassed the office-held slot lock.');
            } catch (QueryException $exception) {
                $this->assertSame('55P03', (string) $exception->getCode());
            }
            DB::setDefaultConnection('pgsql');
            $first->commit();

            DB::setDefaultConnection('learner_race');
            try {
                app(LearnerBookingService::class)->book(
                    $otherLearner['session_id'], $otherLearner['framework_id'], $otherStudent['id'],
                    (string) $officePublication['id'], $officeSlot['id'], 1, (string) Str::uuid7(), (string) Str::uuid7(),
                );
                $this->fail('Learner booking overwrote the committed office booking.');
            } catch (ResourceDomainException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            } finally {
                DB::setDefaultConnection('pgsql');
            }

            $this->assertDatabaseHas('availability_slots', [
                'id' => $officeSlot['id'], 'status' => 'booked', 'booked_student_id' => $course['student_id'], 'version' => 2,
            ]);
            $this->assertSame(0, DB::table('learner_booking_course_bindings')->where('availability_slot_id', $officeSlot['id'])->count());
            $this->assertSame(2, DB::table('calendar_resource_claims')
                ->where('claim_owner_kind', 'availability_slot_booking')
                ->where('claim_owner_id', $officeSlot['id'])->count());
            $this->assertSame(1, DB::table('availability_slot_lifecycle_events')
                ->where('availability_slot_id', $officeSlot['id'])->where('event_type', 'booked')->count());
        } finally {
            DB::setDefaultConnection('pgsql');
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            DB::purge('learner_race');
            DB::purge('pgsql');
            config(['database.connections.pgsql.search_path' => $original]);
            DB::statement('DROP SCHEMA '.$schema.' CASCADE');
            CarbonImmutable::setTestNow();
        }
    }

    public function test_published_slots_are_filtered_by_current_course_version_category_and_claims(): void
    {
        DB::beginTransaction();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-24T10:00:00+02:00'));
        try {
            $plan = app(Stage5LearnerSlotPublicationMigrationPlan::class);
            foreach (['preflight', 'expand', 'validate'] as $phase) {
                $this->assertSame(0, Artisan::call('migration:stage5:learner-slot-publication:controlled', [
                    '--plan' => $plan->identity(),
                    '--execution' => $plan->executionIdentity(),
                    '--phase' => $phase,
                    '--force' => true,
                ]), Artisan::output());
            }

            $actor = $this->actor();
            $own = $this->course($actor);
            $another = $this->course($actor, $own['student_id']);
            $foreignActor = $this->actor();
            $foreign = $this->course($foreignActor);
            $learner = $this->login($actor, $own['student_id']);
            $categoryId = (string) DB::table('driving_categories')->where('code', 'B')->value('id');
            $otherCategoryId = (string) DB::table('driving_categories')->where('code', 'C')->value('id');
            foreach ([[$actor, $own], [$actor, $another], [$foreignActor, $foreign]] as [$staffActor, $course]) {
                app(StaffService::class)->update($staffActor['session_id'], $course['instructor_id'], [
                    'category_ids' => [$categoryId, $otherCategoryId],
                ], (string) Str::uuid7());
            }

            $slots = app(AvailabilitySlotService::class);
            $publish = app(LearnerSlotPublicationService::class);
            $create = static fn (string $sessionId, string $instructorId, string $start): array => $slots->create($sessionId, [
                'instructor_id' => $instructorId,
                'starts_at' => $start,
                'ends_at' => CarbonImmutable::parse($start)->addHour()->toIso8601String(),
            ], (string) Str::uuid7());
            $offer = static fn (string $sessionId, string $slotId, string $category): array => $publish->publish(
                $sessionId, $slotId, $category, 1, (string) Str::uuid7(), (string) Str::uuid7(),
            );

            $good = $create($actor['session_id'], $own['instructor_id'], '2026-10-25T10:00:00+01:00');
            $goodOffer = $offer($actor['session_id'], $good['id'], $categoryId);
            $create($actor['session_id'], $own['instructor_id'], '2026-10-26T10:00:00+01:00');
            $stale = $create($actor['session_id'], $own['instructor_id'], '2026-10-27T10:00:00+01:00');
            $offer($actor['session_id'], $stale['id'], $categoryId);
            $slots->update($actor['session_id'], $stale['id'], ['ends_at' => '2026-10-27T11:30:00+01:00'], (string) Str::uuid7(), '"v1"');
            $withdraw = $create($actor['session_id'], $own['instructor_id'], '2026-10-28T10:00:00+01:00');
            $withdrawOffer = $offer($actor['session_id'], $withdraw['id'], $categoryId);
            $publish->withdraw($actor['session_id'], $withdraw['id'], (string) $withdrawOffer['id'], (string) Str::uuid7(), (string) Str::uuid7());
            $wrong = $create($actor['session_id'], $own['instructor_id'], '2026-10-29T10:00:00+01:00');
            $offer($actor['session_id'], $wrong['id'], $otherCategoryId);
            $outside = $create($actor['session_id'], $own['instructor_id'], '2026-11-25T10:00:00+01:00');
            $offer($actor['session_id'], $outside['id'], $categoryId);
            $cross = $create($foreignActor['session_id'], $foreign['instructor_id'], '2026-10-25T09:00:00+01:00');
            $offer($foreignActor['session_id'], $cross['id'], $categoryId);
            $busy = $create($actor['session_id'], $own['instructor_id'], '2026-10-30T10:00:00+01:00');
            $offer($actor['session_id'], $busy['id'], $categoryId);
            $this->planned($actor, $own, '2026-10-30T10:00:00+01:00');
            $studentBusy = $create($actor['session_id'], $another['instructor_id'], '2026-10-31T10:00:00+01:00');
            $offer($actor['session_id'], $studentBusy['id'], $categoryId);
            $this->planned($actor, $own, '2026-10-31T10:00:00+01:00');
            $this->planned($actor, $own, '2026-10-25T09:00:00+01:00');

            $scope = app(LearnerBookingScopeAuthorizer::class);
            $result = $scope->listPublishedSlots($learner['session_id'], $learner['framework_id'], $own['id']);
            $this->assertSame([
                'items' => [[
                    'publication_id' => (string) $goodOffer['id'],
                    'slot_id' => $good['id'],
                    'slot_version' => 1,
                    'starts_at' => '2026-10-25T10:00:00+01:00',
                    'ends_at' => '2026-10-25T11:00:00+01:00',
                    'duration_minutes' => 60,
                ]],
                'truncated' => false,
                'policy' => [
                    'mode' => 'office_approval',
                    'max_upcoming_bookings' => 4,
                    'minimum_booking_notice_hours' => 12,
                    'cancellation_cutoff_hours' => 24,
                    'reschedule_cutoff_hours' => 24,
                ],
            ], $result);

            $this->assertSame($result['items'][0], $scope->requirePublishedSlot(
                $learner['session_id'], $learner['framework_id'], $own['id'], (string) $goodOffer['id'], $good['id'], 1,
            ));

            foreach ([
                [(string) $goodOffer['id'], $good['id'], 2],
                [(string) $withdrawOffer['id'], $withdraw['id'], 1],
                [(string) $goodOffer['id'], $stale['id'], 1],
                [(string) Str::uuid7(), $good['id'], 1],
                ['invalid', $good['id'], 1],
            ] as [$publicationId, $slotId, $version]) {
                try {
                    $scope->requirePublishedSlot($learner['session_id'], $learner['framework_id'], $own['id'], $publicationId, $slotId, $version);
                    $this->fail('Ineligible exact offer must not be resolved.');
                } catch (ResourceDomainException $exception) {
                    $this->assertSame(404, $exception->httpStatus);
                }
            }

            app(StaffService::class)->update($actor['session_id'], $own['instructor_id'], ['category_ids' => [$otherCategoryId]], (string) Str::uuid7());
            $this->assertSame([], $scope->listPublishedSlots($learner['session_id'], $learner['framework_id'], $own['id'])['items']);

            try {
                $scope->listPublishedSlots($learner['session_id'], $learner['framework_id'], $foreign['id']);
                $this->fail('Foreign course offers must be hidden.');
            } catch (ResourceDomainException $exception) {
                $this->assertSame(404, $exception->httpStatus);
            }

            app(AuthSessionService::class)->revokeCurrent($learner['session_id']);
            $this->expectException(AuthenticationException::class);
            $scope->listPublishedSlots($learner['session_id'], $learner['framework_id'], $own['id']);
        } finally {
            CarbonImmutable::setTestNow();
            DB::rollBack();
        }
    }

    public function test_real_learner_credentials_resolve_own_course_without_staff_access(): void
    {
        $actor = $this->actor();
        $own = $this->course($actor);
        $learner = $this->login($actor, $own['student_id']);

        $this->assertSame([
            'user_id' => $learner['user_id'],
            'organization_id' => $actor['organization_id'],
            'student_id' => $own['student_id'],
            'course_enrollment_id' => $own['id'],
        ], app(LearnerBookingScopeAuthorizer::class)->requireCourse($learner['session_id'], $learner['framework_id'], $own['id']));
        $this->assertFalse(DB::table('organization_memberships')->where('user_id', $learner['user_id'])->exists());
        $this->expectException(AuthorizationException::class);
        app(TenantAuthorizer::class)->activeMembershipForSession($learner['session_id']);
    }

    public function test_audit_identity_is_derived_from_exact_authenticated_course_account(): void
    {
        $actor = $this->actor();
        $own = $this->course($actor);
        $foreign = $this->course($this->actor());
        $learner = $this->login($actor, $own['student_id']);
        $scope = app(LearnerBookingScopeAuthorizer::class);
        $accountId = (string) DB::table('student_learning_accounts')
            ->where('user_id', $learner['user_id'])->value('id');

        $this->assertSame([
            'user_id' => $learner['user_id'],
            'organization_id' => $actor['organization_id'],
            'student_id' => $own['student_id'],
            'course_enrollment_id' => $own['id'],
            'learner_account_id' => $accountId,
        ], $scope->requireAuditIdentity($learner['session_id'], $learner['framework_id'], $own['id']));

        $this->expectException(ResourceDomainException::class);
        $scope->requireAuditIdentity($learner['session_id'], $learner['framework_id'], $foreign['id']);
    }

    public function test_foreign_courses_and_unknown_ids_are_indistinguishable(): void
    {
        $actor = $this->actor();
        $own = $this->course($actor);
        $sameSchool = $this->course($actor);
        $otherSchool = $this->course($this->actor());
        $learner = $this->login($actor, $own['student_id']);

        foreach ([$sameSchool['id'], $otherSchool['id'], (string) Str::uuid7()] as $id) {
            $this->assertCourseHidden($learner, $id);
        }

        $this->assertSame($own['id'], app(LearnerBookingScopeAuthorizer::class)
            ->requireCourse($learner['session_id'], $learner['framework_id'], $own['id'])['course_enrollment_id']);
    }

    public function test_course_cancel_immediately_removes_learner_eligibility(): void
    {
        $actor = $this->actor();
        $own = $this->course($actor);
        $learner = $this->login($actor, $own['student_id']);

        app(CourseEnrollmentService::class)->cancel($actor['session_id'], $own['id'], 'Synthetic cancellation', (string) Str::uuid7(), '"v1"');
        $this->assertCourseHidden($learner, $own['id']);
    }

    public function test_staff_session_is_not_learner_context(): void
    {
        $actor = $this->actor();
        $own = $this->course($actor);

        $this->expectException(AuthorizationException::class);
        app(LearnerBookingScopeAuthorizer::class)->requireCourse($actor['session_id'], $actor['session_id'], $own['id']);
    }

    public function test_wrong_framework_session_is_rejected(): void
    {
        $actor = $this->actor();
        $own = $this->course($actor);
        $learner = $this->login($actor, $own['student_id']);

        $this->expectException(AuthenticationException::class);
        app(LearnerBookingScopeAuthorizer::class)->requireCourse($learner['session_id'], 'different-framework-session', $own['id']);
    }

    public function test_revoked_session_is_rejected(): void
    {
        $actor = $this->actor();
        $own = $this->course($actor);
        $learner = $this->login($actor, $own['student_id']);
        app(AuthSessionService::class)->revokeCurrent($learner['session_id']);

        $this->expectException(AuthenticationException::class);
        app(LearnerBookingScopeAuthorizer::class)->requireCourse($learner['session_id'], $learner['framework_id'], $own['id']);
    }

    public function test_course_picker_is_minimal_paginated_and_never_lists_foreign_or_cancelled_courses(): void
    {
        $actor = $this->actor();
        $own = $this->course($actor);
        $second = $this->course($actor, $own['student_id']);
        $cancelled = $this->course($actor, $own['student_id']);
        $this->course($actor);
        $this->course($this->actor());
        $learner = $this->login($actor, $own['student_id']);
        app(CourseEnrollmentService::class)->cancel($actor['session_id'], $cancelled['id'], 'Synthetic cancellation', (string) Str::uuid7(), '"v1"');
        $scope = app(LearnerBookingScopeAuthorizer::class);

        $ids = [$own['id'], $second['id']];
        sort($ids, SORT_STRING);
        $page = $scope->listCourses($learner['session_id'], $learner['framework_id'], null, 1);
        $this->assertSame([$ids[0]], array_column($page['items'], 'id'));
        $this->assertSame($ids[0], $page['next_cursor']);
        $this->assertSame(['id', 'school_name', 'driving_category_code', 'training_type', 'timezone', 'started_at'], array_keys($page['items'][0]));
        $this->assertSame('Synthetic OSK', $page['items'][0]['school_name']);
        $this->assertSame('B', $page['items'][0]['driving_category_code']);
        $this->assertSame('2026-09-11T08:00:00+02:00', $page['items'][0]['started_at']);
        DB::table('organizations')->where('id', $actor['organization_id'])->update(['timezone' => 'America/Los_Angeles']);
        $localZonePage = $scope->listCourses($learner['session_id'], $learner['framework_id'], null, 1);
        $this->assertSame('America/Los_Angeles', $localZonePage['items'][0]['timezone']);
        $this->assertSame('2026-09-10T23:00:00-07:00', $localZonePage['items'][0]['started_at']);

        $next = $scope->listCourses($learner['session_id'], $learner['framework_id'], $page['next_cursor'], 1);
        $this->assertSame([$ids[1]], array_column($next['items'], 'id'));
        $this->assertNull($next['next_cursor']);
        $this->assertSame($ids, array_column($scope->listCourses($learner['session_id'], $learner['framework_id'])['items'], 'id'));
    }

    public function test_course_picker_rejects_invalid_page_boundary_and_staff_context(): void
    {
        $actor = $this->actor();
        $own = $this->course($actor);
        $learner = $this->login($actor, $own['student_id']);
        $scope = app(LearnerBookingScopeAuthorizer::class);

        foreach ([[null, 0], [null, 51], ['not-a-uuid', 1]] as [$cursor, $limit]) {
            try {
                $scope->listCourses($learner['session_id'], $learner['framework_id'], $cursor, $limit);
                $this->fail('Invalid page boundary must be rejected.');
            } catch (ResourceDomainException $exception) {
                $this->assertSame(422, $exception->httpStatus);
            }
        }

        $this->expectException(AuthorizationException::class);
        $scope->listCourses($actor['session_id'], $actor['session_id']);
    }

    public function test_revoked_session_cannot_list_courses(): void
    {
        $actor = $this->actor();
        $own = $this->course($actor);
        $learner = $this->login($actor, $own['student_id']);
        app(AuthSessionService::class)->revokeCurrent($learner['session_id']);

        $this->expectException(AuthenticationException::class);
        app(LearnerBookingScopeAuthorizer::class)->listCourses($learner['session_id'], $learner['framework_id']);
    }

    public function test_upcoming_driving_projection_uses_selected_course_current_session_and_warsaw_time(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-24T10:00:00+02:00'));
        try {
            $actor = $this->actor();
            $own = $this->course($actor);
            $second = $this->course($actor, $own['student_id']);
            $foreign = $this->course($actor);
            $learner = $this->login($actor, $own['student_id']);

            $later = $this->planned($actor, $own, '2026-10-26T10:00:00+01:00');
            $first = $this->planned($actor, $own, '2026-10-25T10:00:00+01:00');
            $this->planned($actor, $own, '2026-10-23T10:00:00+02:00');
            $this->planned($actor, $own, '2026-11-25T10:00:00+01:00');
            $this->planned($actor, $own, '2026-10-27T10:00:00+01:00', 'theory');
            $cancelled = $this->planned($actor, $own, '2026-10-28T10:00:00+01:00');
            app(TrainingSessionService::class)->cancel($actor['session_id'], $cancelled, 'Synthetic cancellation', (string) Str::uuid7());
            $otherCourse = $this->planned($actor, $second, '2026-10-29T10:00:00+01:00');
            $this->planned($actor, $foreign, '2026-10-30T10:00:00+01:00');

            app(AvailabilitySlotService::class)->create($actor['session_id'], [
                'instructor_id' => $own['instructor_id'],
                'starts_at' => '2026-10-31T10:00:00+01:00',
                'ends_at' => '2026-10-31T11:00:00+01:00',
            ], (string) Str::uuid7());

            $scope = app(LearnerBookingScopeAuthorizer::class);
            $result = $scope->listUpcomingPracticalSessions($learner['session_id'], $learner['framework_id'], $own['id']);
            $this->assertSame([$first, $later], array_column($result['items'], 'id'));
            $this->assertSame([
                'id' => $first,
                'starts_at' => '2026-10-25T10:00:00+01:00',
                'ends_at' => '2026-10-25T11:00:00+01:00',
                'duration_minutes' => 60,
            ], $result['items'][0]);
            $this->assertFalse($result['truncated']);
            $this->assertSame([$otherCourse], array_column($scope->listUpcomingPracticalSessions($learner['session_id'], $learner['framework_id'], $second['id'])['items'], 'id'));
            $this->assertSame(0, DB::table('training_hour_ledger_entries')->count());

            try {
                $scope->listUpcomingPracticalSessions($learner['session_id'], $learner['framework_id'], $foreign['id']);
                $this->fail('Foreign course schedule must be hidden.');
            } catch (ResourceDomainException $exception) {
                $this->assertSame(404, $exception->httpStatus);
            }
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    /**
     * @param  array{organization_id:string,user_id:string,membership_id:string,session_id:string}  $actor
     * @param  array{id:string,student_id:string,instructor_id:string}  $course
     */
    private function planned(array $actor, array $course, string $start, string $type = 'practical'): string
    {
        $session = app(TrainingSessionService::class)->create($actor['session_id'], $course['id'], [
            'session_type' => $type,
            'instructor_id' => $course['instructor_id'],
            'starts_at' => $start,
            'ends_at' => CarbonImmutable::parse($start)->addHour()->toIso8601String(),
        ], (string) Str::uuid7());

        return (string) $session['id'];
    }

    /** @param array{user_id:string,session_id:string,framework_id:string} $learner */
    private function assertCourseHidden(array $learner, string $courseId): void
    {
        try {
            app(LearnerBookingScopeAuthorizer::class)->requireCourse($learner['session_id'], $learner['framework_id'], $courseId);
        } catch (ResourceDomainException $exception) {
            $this->assertSame('RESOURCE_NOT_FOUND', $exception->machineCode);
            $this->assertSame(404, $exception->httpStatus);

            return;
        }

        $this->fail('Course must be hidden from this learner.');
    }

    public function test_learner_booking_is_hidden_when_the_organization_switch_is_off(): void
    {
        config(['learner_booking.enabled' => true]);
        $actor = $this->actor();
        $course = $this->course($actor);
        $learner = $this->login($actor, $course['student_id']);
        DB::table('organization_settings')->where('organization_id', $actor['organization_id'])
            ->update(['preferences' => json_encode(['learner_booking' => ['enabled' => false]])]);

        $page = app(LearnerBookingScopeAuthorizer::class)->listCourses(
            $learner['session_id'], $learner['framework_id'],
        );
        $this->assertSame([], $page['items']);
        $featureAccess = app(LearnerBookingFeatureAccess::class);
        $this->assertFalse($featureAccess->isEnabledForCurrentSession(
            $learner['session_id'], $learner['framework_id'],
        ));
        DB::table('organization_settings')->where('organization_id', $actor['organization_id'])
            ->update(['preferences' => json_encode(['learner_booking' => ['enabled' => true]])]);
        $this->assertTrue($featureAccess->isEnabledForCurrentSession(
            $learner['session_id'], $learner['framework_id'],
        ));
        DB::table('organization_settings')->where('organization_id', $actor['organization_id'])
            ->update(['preferences' => json_encode(['learner_booking' => ['enabled' => false]])]);

        try {
            app(LearnerBookingScopeAuthorizer::class)->requireCourse(
                $learner['session_id'], $learner['framework_id'], $course['id'],
            );
            $this->fail('A learner must not resolve a course while its OSK booking switch is off.');
        } catch (ResourceDomainException $exception) {
            $this->assertSame('RESOURCE_NOT_FOUND', $exception->machineCode);
            $this->assertSame(404, $exception->httpStatus);
        }
    }

    public function test_global_booking_switch_is_an_emergency_kill_switch_over_the_default_off_tenant_preference(): void
    {
        $this->assertTrue(config('learner_booking.enabled'));

        $actor = $this->actor();
        $course = $this->course($actor);
        $learner = $this->login($actor, $course['student_id']);
        $featureAccess = app(LearnerBookingFeatureAccess::class);

        $this->assertTrue($featureAccess->isEnabledForCurrentSession(
            $learner['session_id'], $learner['framework_id'],
        ));

        DB::table('organization_settings')->where('organization_id', $actor['organization_id'])
            ->update(['preferences' => json_encode(['learner_booking' => ['enabled' => false]])]);
        $this->assertFalse($featureAccess->isEnabledForOrganization($actor['organization_id']));
        $this->assertFalse($featureAccess->isEnabledForCurrentSession(
            $learner['session_id'], $learner['framework_id'],
        ));

        DB::table('organization_settings')->where('organization_id', $actor['organization_id'])
            ->update(['preferences' => json_encode(['learner_booking' => ['enabled' => true]])]);
        $this->assertTrue($featureAccess->isEnabledForCurrentSession(
            $learner['session_id'], $learner['framework_id'],
        ));

        config(['learner_booking.enabled' => false]);
        $this->assertFalse($featureAccess->globalEnabled());
        $this->assertFalse($featureAccess->isEnabledForOrganization($actor['organization_id']));
        $this->assertFalse($featureAccess->isEnabledForCurrentSession(
            $learner['session_id'], $learner['framework_id'],
        ));
    }

    /** @return array{organization_id:string,user_id:string,membership_id:string,session_id:string} */
    private function actor(): array
    {
        config(['learner_booking.enabled' => true]);
        $actor = FoundationSchema::actor();
        foreach (['students.view', 'students.create', 'courses.view', 'courses.create', 'courses.cancel', 'student_access.create', 'student_access.manage_credentials', 'training_sessions.create', 'training_sessions.cancel', 'calendar.publish_student_slots'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        // This suite exercises the learner-booking domain with an explicitly
        // enabled synthetic tenant; production defaults remain false.
        DB::table('organization_settings')->where('organization_id', $actor['organization_id'])
            ->update(['preferences' => json_encode(['learner_booking' => ['enabled' => true]])]);

        return $actor;
    }

    /**
     * @param  array{organization_id:string,user_id:string,membership_id:string,session_id:string}  $actor
     * @return array{id:string,student_id:string,instructor_id:string}
     */
    private function course(array $actor, ?string $studentId = null): array
    {
        if ($studentId === null) {
            $student = app(StudentService::class)->create($actor['session_id'], [
                'first_name' => 'Anna',
                'last_name' => 'Testowa',
                'no_pesel' => true,
                'birth_date' => '1990-01-01',
            ], (string) Str::uuid7());
            $studentId = (string) $student['id'];
        }
        $instructor = app(StaffService::class)->create($actor['session_id'], [
            'email' => Str::uuid7().'@example.test',
            'first_name' => 'Jan',
            'last_name' => 'Instruktor',
            'staff_type_codes' => ['Instructor'],
            'category_ids' => [],
            'location_ids' => [],
        ], (string) Str::uuid7());
        $course = app(CourseEnrollmentService::class)->create($actor['session_id'], $studentId, [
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

        return ['id' => (string) $course['id'], 'student_id' => $studentId, 'instructor_id' => (string) $instructor['id']];
    }

    /**
     * @param  array{organization_id:string,user_id:string,membership_id:string,session_id:string}  $actor
     * @return array{user_id:string,session_id:string,framework_id:string}
     */
    private function login(array $actor, string $studentId): array
    {
        $identifier = Str::uuid7().'@example.test';
        $password = str_repeat('x', 16);
        app(LearningAccountService::class)->create($actor['session_id'], $studentId, [
            'login_identifier' => $identifier,
            'language_code' => 'pl',
            'initial_password' => $password,
        ], (string) Str::uuid7());
        $auth = app(AuthSessionService::class);
        $credentials = $auth->verifyCredentials($identifier, $password, null);
        $this->assertNull($credentials['organization_membership_id']);
        $frameworkId = (string) Str::uuid7();
        $session = $auth->startSession($credentials['user_id'], null, $frameworkId, null, null);

        return ['user_id' => $credentials['user_id'], 'session_id' => $session['id'], 'framework_id' => $frameworkId];
    }

    public function test_upcoming_driving_projection_uses_selected_course_current_session_and_organization_timezone(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-24T10:00:00+02:00'));
        try {
            $actor = $this->actor();
            $own = $this->course($actor);
            DB::table('organizations')->where('id', $actor['organization_id'])->update(['timezone' => 'America/Los_Angeles']);
            $second = $this->course($actor, $own['student_id']);
            $foreign = $this->course($actor);
            $learner = $this->login($actor, $own['student_id']);

            $later = $this->planned($actor, $own, '2026-10-26T10:00:00+01:00');
            $first = $this->planned($actor, $own, '2026-10-25T10:00:00+01:00');
            $this->planned($actor, $own, '2026-10-23T10:00:00+02:00');
            $this->planned($actor, $own, '2026-11-25T10:00:00+01:00');
            $this->planned($actor, $own, '2026-10-27T10:00:00+01:00', 'theory');
            $cancelled = $this->planned($actor, $own, '2026-10-28T10:00:00+01:00');
            app(TrainingSessionService::class)->cancel($actor['session_id'], $cancelled, 'Synthetic cancellation', (string) Str::uuid7());
            $otherCourse = $this->planned($actor, $second, '2026-10-29T10:00:00+01:00');
            $this->planned($actor, $foreign, '2026-10-30T10:00:00+01:00');

            app(AvailabilitySlotService::class)->create($actor['session_id'], [
                'instructor_id' => $own['instructor_id'],
                'starts_at' => '2026-10-31T10:00:00+01:00',
                'ends_at' => '2026-10-31T11:00:00+01:00',
            ], (string) Str::uuid7());

            $scope = app(LearnerBookingScopeAuthorizer::class);
            $result = $scope->listUpcomingPracticalSessions($learner['session_id'], $learner['framework_id'], $own['id']);
            $this->assertSame([$first, $later], array_column($result['items'], 'id'));
            $this->assertSame([
                'id' => $first,
                'starts_at' => '2026-10-25T02:00:00-07:00',
                'ends_at' => '2026-10-25T03:00:00-07:00',
                'duration_minutes' => 60,
            ], $result['items'][0]);
            $this->assertFalse($result['truncated']);
            $this->assertSame([$otherCourse], array_column($scope->listUpcomingPracticalSessions($learner['session_id'], $learner['framework_id'], $second['id'])['items'], 'id'));
            $this->assertSame(0, DB::table('training_hour_ledger_entries')->count());

            try {
                $scope->listUpcomingPracticalSessions($learner['session_id'], $learner['framework_id'], $foreign['id']);
                $this->fail('Foreign course schedule must be hidden.');
            } catch (ResourceDomainException $exception) {
                $this->assertSame(404, $exception->httpStatus);
            }
        } finally {
            CarbonImmutable::setTestNow();
        }
    }
}
