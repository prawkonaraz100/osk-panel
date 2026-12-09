<?php

namespace Tests\Feature;

use App\Modules\CalendarTraining\AvailabilitySlotService;
use App\Modules\CalendarTraining\LearnerSlotPublicationService;
use App\Modules\ResourcesCore\ResourceDomainException;
use App\Modules\ResourcesCore\StaffService;
use App\Support\Migrations\Stage5LearnerSlotPublicationMigrationPlan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class LearnerSlotPublicationCoreTest extends TestCase
{
    public function test_publish_replay_edit_replace_and_exact_withdrawal_are_atomic_and_audited(): void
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
