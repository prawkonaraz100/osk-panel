<?php

namespace Tests\Feature;

use App\Modules\CalendarTraining\AvailabilitySlotService;
use App\Modules\CalendarTraining\LearnerBookingFeatureAccess;
use App\Modules\CalendarTraining\LearnerSlotPublicationService;
use App\Modules\ResourcesCore\ResourceDomainException;
use App\Modules\ResourcesCore\StaffService;
use App\Support\Migrations\Stage5LearnerSlotPublicationMigrationPlan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class LearnerSlotPublicationCoreTest extends TestCase
{
    public function test_staff_http_publication_lifecycle_and_permissions(): void
    {
        FoundationSchema::ensureMigrated();
        DB::beginTransaction();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09T10:00:00+01:00'));
        try {
            FoundationSchema::reset();
            $plan = app(Stage5LearnerSlotPublicationMigrationPlan::class);
            foreach (['preflight', 'expand', 'validate'] as $phase) {
                $this->assertSame(0, Artisan::call('migration:stage5:learner-slot-publication:controlled', [
                    '--plan' => $plan->identity(),
                    '--execution' => $plan->executionIdentity(),
                    '--phase' => $phase,
                    '--force' => true,
                ]), Artisan::output());
            }

            $actor = FoundationSchema::actor();
            $foreign = FoundationSchema::actor();
            FoundationSchema::grant($actor['membership_id'], 'calendar.publish_student_slots', ['organization']);
            FoundationSchema::grant($foreign['membership_id'], 'calendar.publish_student_slots', ['organization']);
            $categoryId = (string) DB::table('driving_categories')->where('code', 'B')->value('id');
            $instructor = app(StaffService::class)->create($actor['session_id'], [
                'email' => Str::uuid7().'@example.test',
                'first_name' => 'Test',
                'last_name' => 'Instructor',
                'staff_type_codes' => ['Instructor'],
                'category_ids' => [$categoryId],
                'location_ids' => [],
            ], (string) Str::uuid7());
            $slots = app(AvailabilitySlotService::class);
            $slot = $slots->create($actor['session_id'], [
                'instructor_id' => $instructor['id'],
                'starts_at' => '2026-12-10T10:00:00+01:00',
                'ends_at' => '2026-12-10T11:00:00+01:00',
            ], (string) Str::uuid7());
            $foreignSlot = $slots->create($foreign['session_id'], [
                'starts_at' => '2026-12-10T12:00:00+01:00',
                'ends_at' => '2026-12-10T13:00:00+01:00',
            ], (string) Str::uuid7());
            $foreignUrl = '/api/v1/availability-slots/'.$foreignSlot['id'].'/learner-publication';
            $url = '/api/v1/availability-slots/'.$slot['id'].'/learner-publication';
            $input = ['driving_category_id' => $categoryId];
            $headers = ['Idempotency-Key' => (string) Str::uuid7(), 'If-Match' => '"v1"'];
            config(['learner_booking.enabled' => false]);
            $this->assertFalse(config('learner_booking.enabled'));
            $this->getJson($url)->assertNotFound();
            config(['learner_booking.enabled' => true]);
            $this->assertFalse(app(LearnerBookingFeatureAccess::class)
                ->isEnabledForOrganization($actor['organization_id']));
            DB::table('organization_settings')->whereIn('organization_id', [$actor['organization_id'], $foreign['organization_id']])
                ->update(['preferences' => json_encode(['learner_booking' => ['enabled' => true]])]);
            $this->assertTrue(app(LearnerBookingFeatureAccess::class)
                ->isEnabledForOrganization($actor['organization_id']));
            $this->getJson($url)->assertUnauthorized();

            // Login in separate cookie contexts; never replace the durable session binding.
            [$foreignSession, $foreignCookie] = $this->loginStaff($foreign['user_id']);
            $this->getJson($foreignUrl)->assertOk()->assertJsonPath('slot_id', $foreignSlot['id']);
            [$staffSession, $staffCookie] = $this->loginStaff($actor['user_id']);
            $this->getJson($url)->assertOk()->assertJsonPath('slot_id', $slot['id']);
            $this->assertNotSame($staffSession, $foreignSession);
            $this->assertNotSame($staffCookie, $foreignCookie);
            $this->assertDatabaseHas('auth_sessions', ['id' => $foreignSession, 'user_id' => $foreign['user_id'], 'organization_membership_id' => $foreign['membership_id'], 'revoked_at' => null]);
            $this->assertDatabaseHas('auth_sessions', ['id' => $staffSession, 'user_id' => $actor['user_id'], 'organization_membership_id' => $actor['membership_id'], 'revoked_at' => null]);

            $cookieName = (string) config('session.cookie');
            $this->getJson($foreignUrl)->assertNotFound()->assertJsonPath('error.code', 'RESOURCE_NOT_FOUND');
            $this->postJson($foreignUrl, $input, $headers)->assertNotFound();
            $this->withUnencryptedCookie($cookieName, $foreignCookie);
            $this->getJson($url)->assertNotFound()->assertJsonPath('error.code', 'RESOURCE_NOT_FOUND');
            $this->postJson($url, $input, $headers)->assertNotFound();
            $this->getJson($foreignUrl)->assertOk();
            $this->withUnencryptedCookie($cookieName, '');
            $this->getJson($url)->assertUnauthorized()->assertJsonPath('error.code', 'UNAUTHENTICATED');
            $this->postJson($url, $input, $headers)->assertUnauthorized();
            $this->withUnencryptedCookie($cookieName, $staffCookie);
            $this->getJson($url)->assertOk();
            $sessionHash = (string) DB::table('auth_sessions')->where('id', $staffSession)->value('token_or_framework_session_hash');
            DB::table('auth_sessions')->where('id', $staffSession)->update([
                'token_or_framework_session_hash' => hash('sha256', (string) Str::uuid7()),
            ]);
            $this->getJson($url)->assertUnauthorized();
            DB::table('auth_sessions')->where('id', $staffSession)->update([
                'token_or_framework_session_hash' => $sessionHash,
            ]);
            $this->getJson($url)->assertOk()->assertJsonPath('publication', null)
                ->assertJsonPath('matches_slot_version', false);
            $this->getJson($url.'/preview?driving_category_id='.$categoryId.'&slot_version=1')
                ->assertOk()->assertJsonPath('slot_version', 1);
            $this->postJson($url, $input)->assertUnprocessable();
            $this->postJson($url, [...$input, 'organization_id' => $foreign['organization_id']], $headers)->assertUnprocessable();
            $this->postJson($url, $input, [...$headers, 'If-Match' => '"v2"'])->assertConflict();
            $this->assertSame(0, DB::table('learner_slot_publications')->count());

            $first = $this->postJson($url, $input, $headers)->assertOk();
            $publicationId = (string) $first->json('id');
            $this->assertStringContainsString('no-store', (string) $first->headers->get('Cache-Control'));
            $this->postJson($url, $input, $headers)->assertOk()->assertExactJson($first->json());
            $this->getJson($url)->assertOk()->assertJsonPath('publication.id', $publicationId)
                ->assertJsonPath('matches_slot_version', true);

            DB::table('membership_permission_scopes')->where('membership_id', $actor['membership_id'])->where('permission_code', 'calendar.publish_student_slots')->delete();
            DB::table('membership_permissions')->where('membership_id', $actor['membership_id'])->where('permission_code', 'calendar.publish_student_slots')->delete();
            $this->getJson($url)->assertNotFound();
            $this->postJson($url, $input, $headers)->assertNotFound();
            FoundationSchema::grant($actor['membership_id'], 'calendar.publish_student_slots', ['organization']);

            $slots->update($actor['session_id'], $slot['id'], ['ends_at' => '2026-12-10T11:30:00+01:00'], (string) Str::uuid7(), '"v1"');
            $this->getJson($url)->assertOk()->assertJsonPath('slot_version', 2)
                ->assertJsonPath('matches_slot_version', false);
            $second = $this->postJson($url, $input, ['Idempotency-Key' => (string) Str::uuid7(), 'If-Match' => '"v2"'])->assertOk();
            $secondId = (string) $second->json('id');
            $this->assertNotSame($publicationId, $secondId);
            $this->postJson($url.'/'.$publicationId.'/withdraw', [], ['Idempotency-Key' => (string) Str::uuid7()])->assertOk();
            $this->getJson($url)->assertOk()->assertJsonPath('publication.id', $secondId);
            $withdrawHeaders = ['Idempotency-Key' => (string) Str::uuid7()];
            $withdrawn = $this->postJson($url.'/'.$secondId.'/withdraw', [], $withdrawHeaders)->assertOk();
            $this->assertNotNull($withdrawn->json('withdrawn_at'));
            $this->postJson($url.'/'.$secondId.'/withdraw', [], $withdrawHeaders)->assertOk()->assertExactJson($withdrawn->json());
            $this->getJson($url)->assertOk()->assertJsonPath('publication', null);
            $this->assertSame(2, DB::table('learner_slot_publications')->count());
            $this->assertSame(0, DB::table('calendar_resource_claims')->count());
            $this->assertSame(0, DB::table('training_hour_ledger_entries')->count());
            DB::table('auth_sessions')->where('id', $staffSession)->update(['revoked_at' => now()]);
            $this->getJson($url)->assertUnauthorized();
        } finally {
            config(['learner_booking.enabled' => false]);
            CarbonImmutable::setTestNow();
            DB::rollBack();
        }
    }

    public function test_publish_replay_edit_replace_and_exact_withdrawal_are_atomic_and_audited(): void
    {
        config(['learner_booking.enabled' => true]);
        FoundationSchema::ensureMigrated();
        DB::beginTransaction();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09T10:00:00+01:00'));
        try {
            FoundationSchema::reset();
            $plan = app(Stage5LearnerSlotPublicationMigrationPlan::class);
            foreach (['preflight', 'expand', 'validate'] as $phase) {
                $this->assertSame(0, Artisan::call('migration:stage5:learner-slot-publication:controlled', [
                    '--plan' => $plan->identity(),
                    '--execution' => $plan->executionIdentity(),
                    '--phase' => $phase,
                    '--force' => true,
                ]), Artisan::output());
            }

            $actor = FoundationSchema::actor();
            $foreign = FoundationSchema::actor();
            FoundationSchema::grant($actor['membership_id'], 'calendar.publish_student_slots', ['organization']);
            FoundationSchema::grant($foreign['membership_id'], 'calendar.publish_student_slots', ['organization']);
            DB::table('organization_settings')->whereIn('organization_id', [$actor['organization_id'], $foreign['organization_id']])
                ->update(['preferences' => json_encode(['learner_booking' => ['enabled' => true]])]);
            $categoryId = (string) DB::table('driving_categories')->where('code', 'B')->value('id');
            $instructor = app(StaffService::class)->create($actor['session_id'], [
                'email' => Str::uuid7().'@example.test',
                'first_name' => 'Test',
                'last_name' => 'Instructor',
                'staff_type_codes' => ['Instructor'],
                'category_ids' => [$categoryId],
                'location_ids' => [],
            ], (string) Str::uuid7());
            $slots = app(AvailabilitySlotService::class);
            $slot = $slots->create($actor['session_id'], [
                'instructor_id' => $instructor['id'],
                'starts_at' => '2026-12-10T10:00:00+01:00',
                'ends_at' => '2026-12-10T11:00:00+01:00',
            ], (string) Str::uuid7());
            $service = app(LearnerSlotPublicationService::class);
            $key = (string) Str::uuid7();
            $request = (string) Str::uuid7();
            $first = $service->publish($actor['session_id'], $slot['id'], $categoryId, 1, $key, $request);
            $this->assertSame($first, $service->publish($actor['session_id'], $slot['id'], $categoryId, 1, $key, (string) Str::uuid7()));
            $this->assertSame($first, $service->publish($actor['session_id'], $slot['id'], $categoryId, 1, (string) Str::uuid7(), $request));
            $this->assertSame(1, DB::table('learner_slot_publications')->count());

            $this->assertDomainStatus(404, fn () => $service->publish($foreign['session_id'], $slot['id'], $categoryId, 1, $key, $request));
            DB::table('membership_permission_scopes')->where('membership_id', $actor['membership_id'])->where('permission_code', 'calendar.publish_student_slots')->delete();
            DB::table('membership_permissions')->where('membership_id', $actor['membership_id'])->where('permission_code', 'calendar.publish_student_slots')->delete();
            $this->assertDomainStatus(404, fn () => $service->publish($actor['session_id'], $slot['id'], $categoryId, 1, $key, $request));
            FoundationSchema::grant($actor['membership_id'], 'calendar.publish_student_slots', ['organization']);

            $slots->update($actor['session_id'], $slot['id'], ['ends_at' => '2026-12-10T11:30:00+01:00'], $request, '"v1"');
            $this->assertDomainStatus(409, fn () => $service->publish($actor['session_id'], $slot['id'], $categoryId, 1, (string) Str::uuid7(), $request));
            $this->assertDomainStatus(409, fn () => $service->publish($actor['session_id'], $slot['id'], $categoryId, 2, $key, $request));
            $second = $service->publish($actor['session_id'], $slot['id'], $categoryId, 2, (string) Str::uuid7(), $request);
            $this->assertNotSame($first['id'], $second['id']);
            $this->assertSame(2, $second['slot_version']);
            $this->assertNotNull(DB::table('learner_slot_publications')->where('id', $first['id'])->value('withdrawn_at'));

            $service->withdraw($actor['session_id'], $slot['id'], (string) $first['id'], (string) Str::uuid7(), $request);
            $this->assertNull(DB::table('learner_slot_publications')->where('id', $second['id'])->value('withdrawn_at'));
            $withdrawKey = (string) Str::uuid7();
            $withdrawn = $service->withdraw($actor['session_id'], $slot['id'], (string) $second['id'], $withdrawKey, $request);
            $this->assertNotNull($withdrawn['withdrawn_at']);
            $this->assertSame($withdrawn, $service->withdraw($actor['session_id'], $slot['id'], (string) $second['id'], $withdrawKey, $request));
            $this->assertSame(0, DB::table('learner_slot_publications')->whereNull('withdrawn_at')->count());
            foreach (['audit_logs' => 'action', 'domain_events' => 'event_type', 'outbox_messages' => 'event_type'] as $table => $column) {
                $this->assertSame(2, DB::table($table)->where($column, 'availability.learner_publication.published')->count());
                $this->assertSame(2, DB::table($table)->where($column, 'availability.learner_publication.withdrawn')->count());
            }
            $this->assertSame('available', DB::table('availability_slots')->where('id', $slot['id'])->value('status'));
            $this->assertSame(0, DB::table('calendar_resource_claims')->count());
            $this->assertSame(0, DB::table('training_hour_ledger_entries')->count());
        } finally {
            CarbonImmutable::setTestNow();
            DB::rollBack();
        }
    }

    public function test_bulk_publication_previews_and_publishes_all_selected_slots_atomically(): void
    {
        config(['learner_booking.enabled' => true]);
        FoundationSchema::ensureMigrated();
        DB::beginTransaction();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09T10:00:00+01:00'));
        try {
            FoundationSchema::reset();
            $plan = app(Stage5LearnerSlotPublicationMigrationPlan::class);
            foreach (['preflight', 'expand', 'validate'] as $phase) {
                $this->assertSame(0, Artisan::call('migration:stage5:learner-slot-publication:controlled', [
                    '--plan' => $plan->identity(),
                    '--execution' => $plan->executionIdentity(),
                    '--phase' => $phase,
                    '--force' => true,
                ]), Artisan::output());
            }

            $actor = FoundationSchema::actor();
            FoundationSchema::grant($actor['membership_id'], 'calendar.publish_student_slots', ['organization']);
            DB::table('organization_settings')->where('organization_id', $actor['organization_id'])
                ->update(['preferences' => json_encode(['learner_booking' => ['enabled' => true]])]);
            $categoryId = (string) DB::table('driving_categories')->where('code', 'B')->value('id');
            $instructor = app(StaffService::class)->create($actor['session_id'], [
                'email' => Str::uuid7().'@example.test',
                'first_name' => 'Bulk',
                'last_name' => 'Instructor',
                'staff_type_codes' => ['Instructor'],
                'category_ids' => [$categoryId],
                'location_ids' => [],
            ], (string) Str::uuid7());
            $slots = app(AvailabilitySlotService::class);
            $first = $slots->create($actor['session_id'], [
                'instructor_id' => $instructor['id'],
                'starts_at' => '2026-12-10T10:00:00+01:00',
                'ends_at' => '2026-12-10T11:00:00+01:00',
            ], (string) Str::uuid7());
            $second = $slots->create($actor['session_id'], [
                'instructor_id' => $instructor['id'],
                'starts_at' => '2026-12-10T12:00:00+01:00',
                'ends_at' => '2026-12-10T13:00:00+01:00',
            ], (string) Str::uuid7());
            [$sessionId, $cookie] = $this->loginStaff($actor['user_id']);
            $this->assertDatabaseHas('auth_sessions', [
                'id' => $sessionId,
                'organization_membership_id' => $actor['membership_id'],
                'revoked_at' => null,
            ]);
            $this->withUnencryptedCookie((string) config('session.cookie'), $cookie)->withCredentials();

            $items = [
                ['slot_id' => $first['id'], 'slot_version' => 1, 'driving_category_id' => $categoryId],
                ['slot_id' => $second['id'], 'slot_version' => 1, 'driving_category_id' => $categoryId],
            ];
            $preview = $this->postJson('/api/v1/availability-slots/learner-publications/preview-bulk', ['items' => $items])
                ->assertOk()
                ->assertHeader('Cache-Control', 'no-store, private')
                ->assertJsonPath('count', 2)
                ->assertJsonCount(2, 'items');
            $this->assertSame(0, DB::table('learner_slot_publications')->count());
            $this->postJson('/api/v1/availability-slots/learner-publications/preview-bulk', [
                'items' => [$items[0], $items[0]],
            ])->assertUnprocessable();
            $this->postJson('/api/v1/availability-slots/learner-publications/preview-bulk', [
                'items' => [$items[0], [...$items[1], 'unexpected' => true]],
            ])->assertUnprocessable();

            $key = (string) Str::uuid7();
            $published = $this->postJson('/api/v1/availability-slots/learner-publications/bulk', ['items' => $items], [
                'Idempotency-Key' => $key,
            ])->assertOk()
                ->assertHeader('Cache-Control', 'no-store, private')
                ->assertJsonPath('count', 2)
                ->assertJsonCount(2, 'publications');
            $snapshot = $published->json();
            $this->postJson('/api/v1/availability-slots/learner-publications/bulk', ['items' => $items], [
                'Idempotency-Key' => $key,
            ])->assertOk()->assertExactJson($snapshot);
            $this->assertSame(2, DB::table('learner_slot_publications')->count());
            $this->assertSame(2, DB::table('audit_logs')->where('action', 'availability.learner_publication.published')->count());

            $beforeAudit = DB::table('audit_logs')->count();
            $staleItems = [$items[0], [...$items[1], 'slot_version' => 99]];
            $this->postJson('/api/v1/availability-slots/learner-publications/bulk', ['items' => $staleItems], [
                'Idempotency-Key' => (string) Str::uuid7(),
            ])->assertConflict();
            $this->assertSame(2, DB::table('learner_slot_publications')->count());
            $this->assertSame($beforeAudit, DB::table('audit_logs')->count());

            $this->assertSame(0, DB::table('calendar_resource_claims')->count());
            $this->assertSame(0, DB::table('training_hour_ledger_entries')->count());
            config(['learner_booking.enabled' => false]);
            $this->postJson('/api/v1/availability-slots/learner-publications/preview-bulk', ['items' => $items])
                ->assertNotFound();
        } finally {
            config(['learner_booking.enabled' => false]);
            CarbonImmutable::setTestNow();
            DB::rollBack();
        }
    }

    /** @return array{string,string} */
    private function loginStaff(string $userId): array
    {
        $identifier = Str::uuid7().'@example.test';
        $password = str_repeat('x', 16);
        DB::table('users')->where('id', $userId)->update(['password_hash' => Hash::make($password)]);
        DB::table('auth_login_identifiers')->insert([
            'id' => (string) Str::uuid7(),
            'user_id' => $userId,
            'identifier_type' => 'email',
            'identifier_normalized' => $identifier,
            'is_primary_for_type' => true,
            'verified_at' => now(),
            'created_at' => now(),
            'revoked_at' => null,
        ]);

        $cookieName = (string) config('session.cookie');
        $this->withUnencryptedCookie($cookieName, '')->withCredentials();
        // The in-process test client reuses Laravel's singleton Store even with no cookie.
        // Clear its in-memory attributes and select a fresh ID without destroying the other session.
        app('session.store')->flush();
        app('session.store')->setId(Str::random(40));
        $login = $this->postJson('/api/v1/auth/login', [
            'identifier' => $identifier,
            'password' => $password,
        ])->assertOk();
        $cookie = $login->getCookie($cookieName, false);
        $this->assertNotNull($cookie);
        $this->withUnencryptedCookie($cookieName, (string) $cookie->getValue())->withCredentials();

        return [(string) $login->json('id'), (string) $cookie->getValue()];
    }

    /** @param callable():mixed $operation */
    private function assertDomainStatus(int $status, callable $operation): void
    {
        try {
            $operation();
        } catch (ResourceDomainException $exception) {
            $this->assertSame($status, $exception->httpStatus);

            return;
        }

        $this->fail('Expected publication command to be rejected.');
    }
}
