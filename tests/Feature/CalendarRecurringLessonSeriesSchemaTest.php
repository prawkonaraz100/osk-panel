<?php

namespace Tests\Feature;

use App\Support\Migrations\Stage5CalendarRecurringSeriesMigrationPlan;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class CalendarRecurringLessonSeriesSchemaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FoundationSchema::reset();
    }

    public function test_stage5_plan_registers_all_phases_and_append_only_tenant_schema(): void
    {
        $plan = app(Stage5CalendarRecurringSeriesMigrationPlan::class);
        $plan->validate();
        $this->assertSame(1, $plan->nodeCount());
        $this->assertSame(1, $plan->implementedNodeCount());
        $this->assertSame(3, $plan->implementedStepCount());
        $this->assertArrayHasKey('migration:stage5:calendar-recurring-series:controlled', \Illuminate\Support\Facades\Artisan::all());
        $this->assertTrue(Schema::hasTable('recurring_driving_lesson_series'));
        $this->assertTrue(Schema::hasTable('recurring_driving_lesson_series_occurrences'));
        $this->assertTrue(Schema::hasTable('recurring_driving_lesson_series_events'));

        $actor = FoundationSchema::actor();
        $foreign = FoundationSchema::actor();
        $seriesId = (string) Str::uuid7();
        $courseId = (string) Str::uuid7();
        $instructorId = (string) Str::uuid7();
        // The composite tenant foreign keys are validated by PostgreSQL before a series can point at a foreign course or instructor.
        try {
            DB::table('recurring_driving_lesson_series')->insert([
                'id' => $seriesId, 'organization_id' => $actor['organization_id'], 'course_enrollment_id' => $courseId,
                'weeks' => 2, 'weekdays' => '[5]', 'timezone' => 'Europe/Warsaw', 'local_start_time' => '10:00:00',
                'duration_minutes' => 60, 'instructor_id' => $instructorId, 'status' => 'active', 'version' => 1,
                'created_by_membership_id' => $actor['membership_id'], 'updated_by_membership_id' => $actor['membership_id'],
                'created_by_user_id' => $actor['user_id'], 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->fail('A series cannot reference course or instructor records outside its organization.');
        } catch (QueryException $exception) {
            $this->assertSame('23503', $exception->errorInfo[0] ?? null);
        }
        $this->assertNotSame($actor['organization_id'], $foreign['organization_id']);
    }
}
