<?php

namespace Tests\Feature;

use App\Modules\ResourcesCore\StaffService;
use App\Support\Migrations\Stage5CalendarWorktimeMigrationPlan;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class CalendarWorktimeSchemaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FoundationSchema::reset();
        FoundationSchema::ensureCalendarWorktimeMigrated();
    }

    public function test_stage5_worktime_plan_runs_registered_phases_and_enforces_tenant_interval_constraints(): void
    {
        $plan = app(Stage5CalendarWorktimeMigrationPlan::class);
        $plan->validate();
        $this->assertSame(1, $plan->nodeCount());
        $this->assertSame(1, $plan->implementedNodeCount());
        $this->assertSame(3, $plan->implementedStepCount());
        $this->assertArrayHasKey('migration:stage5:calendar-worktime:controlled', Artisan::all());

        foreach (['preflight', 'expand', 'validate'] as $phase) {
            $exit = Artisan::call('migration:stage5:calendar-worktime:controlled', [
                '--phase' => $phase,
                '--plan' => Stage5CalendarWorktimeMigrationPlan::PLAN_IDENTITY,
                '--execution' => Stage5CalendarWorktimeMigrationPlan::EXECUTION_IDENTITY,
                '--force' => true,
            ]);
            $this->assertSame(0, $exit, Artisan::output());
        }

        $this->assertTrue(Schema::hasTable('work_time_entries'));
        foreach ([
            '2026_12_20_000010_preflight_calendar_worktime',
            '2026_12_20_000020_expand_calendar_worktime',
            '2026_12_20_000030_validate_calendar_worktime',
        ] as $migration) {
            $this->assertTrue(DB::table('migrations')->where('migration', $migration)->exists());
        }

        $actor = FoundationSchema::actor();
        $staff = $this->createInstructor($actor, 'Jan', 'Pracownik');
        $otherStaff = $this->createInstructor($actor, 'Anna', 'Druga');
        $foreign = FoundationSchema::actor();
        $foreignStaff = $this->createInstructor($foreign, 'Obcy', 'Pracownik');

        $this->insertEntry($actor, $staff['id'], '2026-12-19T08:00:00+01:00', '2026-12-19T16:00:00+01:00', 30);

        try {
            $this->insertEntry($actor, $staff['id'], '2026-12-19T09:00:00+01:00', '2026-12-19T17:00:00+01:00', 15);
            $this->fail('Overlapping active work-time intervals for the same staff member must be rejected.');
        } catch (QueryException $exception) {
            $this->assertSame('23P01', $exception->errorInfo[0] ?? null);
        }

        // A different staff profile may have the same working interval.
        $this->insertEntry($actor, $otherStaff['id'], '2026-12-19T08:00:00+01:00', '2026-12-19T16:00:00+01:00', 30);

        // A voided record is retained but no longer blocks a corrected replacement.
        DB::table('work_time_entries')
            ->where('organization_id', $actor['organization_id'])
            ->where('staff_profile_id', $staff['id'])
            ->where('status', 'recorded')
            ->update([
                'status' => 'voided',
                'voided_at' => now(),
                'voided_by_membership_id' => $actor['membership_id'],
                'updated_at' => now(),
            ]);
        $this->insertEntry($actor, $staff['id'], '2026-12-19T08:00:00+01:00', '2026-12-19T16:00:00+01:00', 30);

        try {
            $this->insertEntry($actor, $staff['id'], '2026-12-19T17:00:00+01:00', '2026-12-19T17:10:00+01:00', 11);
            $this->fail('Break minutes greater than elapsed minutes must be rejected.');
        } catch (QueryException $exception) {
            $this->assertSame('23514', $exception->errorInfo[0] ?? null);
        }

        try {
            $this->insertEntry($actor, $foreignStaff['id'], '2026-12-19T08:00:00+01:00', '2026-12-19T09:00:00+01:00', 0);
            $this->fail('Cross-tenant staff references must be rejected.');
        } catch (QueryException $exception) {
            $this->assertSame('23503', $exception->errorInfo[0] ?? null);
        }
    }

    /**
     * @param  array{organization_id:string,user_id:string,membership_id:string,session_id:string}  $actor
     * @return array<string,mixed>
     */
    private function createInstructor(array $actor, string $firstName, string $lastName): array
    {
        return app(StaffService::class)->create(
            $actor['session_id'],
            [
                'email' => 'worktime.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
                'first_name' => $firstName,
                'last_name' => $lastName,
                'staff_type_codes' => ['Instructor'],
                'category_ids' => [],
                'location_ids' => [],
            ],
            (string) Str::uuid7(),
        );
    }

    /**
     * @param  array{organization_id:string,user_id:string,membership_id:string,session_id:string}  $actor
     */
    private function insertEntry(
        array $actor,
        string $staffProfileId,
        string $startsAt,
        string $endsAt,
        int $breakMinutes,
        string $status = 'recorded',
    ): void {
        DB::table('work_time_entries')->insert([
            'id' => (string) Str::uuid7(),
            'organization_id' => $actor['organization_id'],
            'staff_profile_id' => $staffProfileId,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'break_minutes' => $breakMinutes,
            'status' => $status,
            'version' => 1,
            'created_by_membership_id' => $actor['membership_id'],
            'updated_by_membership_id' => $actor['membership_id'],
            'voided_by_membership_id' => $status === 'voided' ? $actor['membership_id'] : null,
            'created_at' => now(),
            'updated_at' => now(),
            'voided_at' => $status === 'voided' ? now() : null,
        ]);
    }
}
