<?php

namespace Tests\Feature;

use App\Modules\CalendarTraining\AvailabilitySlotService;
use App\Support\Migrations\Stage5LearnerSlotPublicationMigrationPlan;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class Stage5LearnerSlotPublicationMigrationTest extends TestCase
{
    public function test_controlled_schema_preserves_private_legacy_slots_and_tenant_bound_history(): void
    {
        FoundationSchema::ensureMigrated();
        DB::beginTransaction();

        try {
            FoundationSchema::reset();
            $first = FoundationSchema::actor();
            $second = FoundationSchema::actor();
            FoundationSchema::grant($first['membership_id'], 'calendar.publish_student_slots', ['organization']);
            $slot = app(AvailabilitySlotService::class)->create($first['session_id'], [
                'starts_at' => '2026-12-10T10:00:00+01:00',
                'ends_at' => '2026-12-10T11:00:00+01:00',
            ], (string) Str::uuid7());

            $plan = app(Stage5LearnerSlotPublicationMigrationPlan::class);
            $plan->validate();
            $this->assertSame(1, $plan->nodeCount());
            $this->assertSame(3, $plan->implementedStepCount());
            $this->assertFalse(Schema::hasTable('learner_slot_publications'));

            foreach (['preflight', 'expand', 'validate'] as $phase) {
                $exit = Artisan::call('migration:stage5:learner-slot-publication:controlled', [
                    '--plan' => $plan->identity(),
                    '--execution' => $plan->executionIdentity(),
                    '--phase' => $phase,
                    '--force' => true,
                ]);
                $this->assertSame(0, $exit, Artisan::output());
            }

            $this->assertSame(0, DB::table('learner_slot_publications')->count());
            $this->assertSame(1, DB::table('availability_slots')->count());
            $categoryId = (string) DB::table('driving_categories')->where('code', 'B')->value('id');
            $row = [
                'id' => (string) Str::uuid7(),
                'organization_id' => $first['organization_id'],
                'availability_slot_id' => $slot['id'],
                'slot_version' => 1,
                'driving_category_id' => $categoryId,
                'published_by_membership_id' => $first['membership_id'],
                'published_at' => '2026-12-09T10:00:00+01:00',
            ];
            $this->assertRejected(fn () => DB::table('learner_slot_publications')->insert([
                ...$row,
                'organization_id' => $second['organization_id'],
                'published_by_membership_id' => $second['membership_id'],
            ]));
            $this->assertRejected(fn () => DB::table('learner_slot_publications')->insert([
                ...$row,
                'published_by_membership_id' => $second['membership_id'],
            ]));
            $this->assertRejected(fn () => DB::table('learner_slot_publications')->insert([...$row, 'slot_version' => 0]));
            DB::table('learner_slot_publications')->insert($row);
            $this->assertRejected(fn () => DB::table('learner_slot_publications')->insert([...$row, 'id' => (string) Str::uuid7()]));
            $this->assertRejected(fn () => DB::table('learner_slot_publications')->where('id', $row['id'])->update(['slot_version' => 2]));
            $this->assertRejected(fn () => DB::table('learner_slot_publications')->where('id', $row['id'])->delete());
            $this->assertRejected(fn () => DB::table('learner_slot_publications')->where('id', $row['id'])->update([
                'withdrawn_at' => '2026-12-09T11:00:00+01:00',
                'withdrawn_by_membership_id' => $second['membership_id'],
            ]));
            DB::table('learner_slot_publications')->where('id', $row['id'])->update([
                'withdrawn_at' => '2026-12-09T11:00:00+01:00',
                'withdrawn_by_membership_id' => $first['membership_id'],
            ]);
            $this->assertRejected(fn () => DB::table('learner_slot_publications')->where('id', $row['id'])->update([
                'withdrawn_at' => null,
                'withdrawn_by_membership_id' => null,
            ]));
            DB::table('learner_slot_publications')->insert([
                ...$row,
                'id' => (string) Str::uuid7(),
                'published_at' => '2026-12-09T12:00:00+01:00',
            ]);
            $this->assertSame(2, DB::table('learner_slot_publications')->count());
            $this->assertSame(1, DB::table('learner_slot_publications')->whereNull('withdrawn_at')->count());
            $this->assertSame(0, DB::table('calendar_resource_claims')->count());
            $this->assertSame(0, DB::table('training_hour_ledger_entries')->count());
        } finally {
            DB::rollBack();
        }
    }

    /** @param callable():mixed $operation */
    private function assertRejected(callable $operation): void
    {
        try {
            DB::transaction($operation);
        } catch (QueryException $exception) {
            $this->assertContains((string) $exception->getCode(), ['23503', '23505', '23514']);

            return;
        }

        $this->fail('Invalid learner slot publication must be rejected.');
    }
}
