<?php

use App\Support\Migrations\ConstraintWriteFence;
use App\Support\Migrations\ControlledMigrationContext;
use App\Support\Migrations\ProjectionGuards\CalendarResourceClaimsProjectionGuards;
use App\Support\Migrations\TriggerGuards\CalendarTriggerGuards;
use App\Support\Migrations\TriggerGuards\GroupTrainingLedgerEntryShapeGuards;
use App\Support\Migrations\TriggerGuards\GroupTrainingLedgerFinalStateGuards;
use App\Support\Migrations\TriggerGuards\GroupTrainingSessionFinalStateGuards;
use App\Support\Migrations\TriggerWriteFence;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        ControlledMigrationContext::assertActive('validate', 'A14-TBL-GROUP-TRAINING');
        if (DB::connection()->getDriverName() !== 'pgsql') {
            throw new LogicException('A14 group attendance validation requires PostgreSQL.');
        }
        foreach (['calendar_resource_claims', 'training_hour_ledger_entries', 'group_training_sessions', 'group_training_session_participants', 'group_training_attendance_events'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new LogicException("A14 group attendance table {$table} is missing.");
            }
        }
        ConstraintWriteFence::validate('A14-TBL-GROUP-TRAINING', [[
            'name' => 'calendar_claim_closed_shape',
            'table' => 'calendar_resource_claims',
            'columns' => ['claim_owner_kind', 'student_id', 'instructor_id', 'vehicle_id', 'location_id', 'starts_at', 'ends_at'],
            'predicate' => "src.ends_at > src.starts_at AND src.claim_owner_kind IN ('calendar_event','availability_slot_booking','training_session','group_training_session') AND num_nonnulls(src.student_id,src.instructor_id,src.vehicle_id,src.location_id) = 1",
        ]]);
        TriggerWriteFence::assertInstalled('A14-TBL-GROUP-TRAINING', CalendarResourceClaimsProjectionGuards::definitions());
        $calendarFinalStateGuards = array_values(array_filter(
            CalendarTriggerGuards::definitions(),
            static fn (array $guard): bool => $guard['name'] === 'calendar_schedule_claim_final_state',
        ));
        if (count($calendarFinalStateGuards) !== 1) {
            throw new LogicException('A14 calendar final-state guard validation definition is missing.');
        }
        TriggerWriteFence::assertInstalled('A14-TBL-GROUP-TRAINING', $calendarFinalStateGuards);
        TriggerWriteFence::assertInstalled('A14-TBL-GROUP-TRAINING', GroupTrainingSessionFinalStateGuards::definitions());
        TriggerWriteFence::assertInstalled('A14-TBL-GROUP-TRAINING', GroupTrainingLedgerEntryShapeGuards::definitions());
        TriggerWriteFence::assertInstalled('A14-TBL-GROUP-TRAINING', GroupTrainingLedgerFinalStateGuards::definitions());
        DB::statement('ALTER TABLE training_hour_ledger_entries VALIDATE CONSTRAINT training_hour_ledger_group_session_fk');
        DB::statement('ALTER TABLE training_hour_ledger_entries VALIDATE CONSTRAINT training_hour_ledger_course_org_fk');
        DB::statement('ALTER TABLE training_hour_ledger_entries VALIDATE CONSTRAINT training_hour_ledger_group_participant_fk');
        DB::statement('ALTER TABLE group_training_attendance_events VALIDATE CONSTRAINT group_training_attendance_events_participant_fk');
        DB::statement('ALTER TABLE training_hour_ledger_entries VALIDATE CONSTRAINT training_hour_ledger_source_xor_check');
        $indexes = DB::select("SELECT indexname FROM pg_indexes WHERE schemaname = current_schema() AND indexname IN ('training_hour_ledger_group_credit_unique', 'group_training_sessions_org_starts_idx', 'group_training_participants_org_course_idx', 'group_training_attendance_events_org_session_idx')");
        if (count($indexes) !== 4) {
            throw new LogicException('A14 group attendance required indexes are incomplete.');
        }

        $trigger = DB::selectOne("SELECT COUNT(*) AS aggregate FROM pg_trigger WHERE tgname = 'group_training_attendance_events_immutable' AND NOT tgisinternal");
        if ((int) ($trigger->aggregate ?? 0) !== 1) {
            throw new LogicException('A14 append-only attendance history trigger is missing.');
        }
    }

    public function down(): void
    {
        throw new LogicException('Automatic destructive down is forbidden for A14 validation.');
    }
};
