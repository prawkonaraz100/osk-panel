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
        ControlledMigrationContext::assertActive('expand', 'A14-TBL-GROUP-TRAINING');

        if (DB::connection()->getDriverName() !== 'pgsql') {
            throw new LogicException('A14-TBL-GROUP-TRAINING requires PostgreSQL.');
        }

        foreach ([
            'organizations',
            'course_enrollments',
            'training_hour_ledger_entries',
            'calendar_resource_claims',
        ] as $table) {
            if (! Schema::hasTable($table)) {
                throw new LogicException("A14-TBL-GROUP-TRAINING prerequisite {$table} is missing.");
            }
        }

        DB::transaction(static function (): void {
            DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS course_enrollments_org_id_unique ON course_enrollments (organization_id, id)');
            DB::statement(<<<'SQL'
CREATE TABLE IF NOT EXISTS group_training_sessions (
    id uuid PRIMARY KEY,
    organization_id uuid NOT NULL REFERENCES organizations(id),
    instructor_id uuid NOT NULL,
    starts_at timestamptz NOT NULL,
    ends_at timestamptz NOT NULL,
    duration_minutes integer NOT NULL,
    status varchar(24) NOT NULL DEFAULT 'planned',
    version integer NOT NULL DEFAULT 1,
    created_by_user_id uuid NOT NULL,
    created_at timestamptz NOT NULL,
    updated_at timestamptz NOT NULL,
    CONSTRAINT group_training_sessions_interval_check CHECK (ends_at > starts_at),
    CONSTRAINT group_training_sessions_duration_check CHECK (duration_minutes > 0),
    CONSTRAINT group_training_sessions_status_check CHECK (status IN ('planned', 'completed', 'cancelled')),
    CONSTRAINT group_training_sessions_version_check CHECK (version > 0),
    CONSTRAINT group_training_sessions_org_id_unique UNIQUE (organization_id, id)
)
SQL);

            DB::statement(<<<'SQL'
CREATE TABLE IF NOT EXISTS group_training_session_participants (
    id uuid PRIMARY KEY,
    organization_id uuid NOT NULL,
    group_training_session_id uuid NOT NULL,
    course_enrollment_id uuid NOT NULL,
    attendance_status varchar(24) NOT NULL DEFAULT 'pending',
    credited_minutes integer NOT NULL DEFAULT 0,
    version integer NOT NULL DEFAULT 1,
    created_at timestamptz NOT NULL,
    updated_at timestamptz NOT NULL,
    CONSTRAINT group_training_participants_session_fk
        FOREIGN KEY (organization_id, group_training_session_id)
        REFERENCES group_training_sessions (organization_id, id),
    CONSTRAINT group_training_participants_course_fk
        FOREIGN KEY (organization_id, course_enrollment_id)
        REFERENCES course_enrollments (organization_id, id),
    CONSTRAINT group_training_participants_org_id_unique UNIQUE (organization_id, id),
    CONSTRAINT group_training_participants_org_session_id_unique UNIQUE (organization_id, group_training_session_id, id),
    CONSTRAINT group_training_participants_session_course_unique
        UNIQUE (group_training_session_id, course_enrollment_id),
    CONSTRAINT group_training_participants_org_session_course_unique
        UNIQUE (organization_id, group_training_session_id, course_enrollment_id),
    CONSTRAINT group_training_participants_status_check
        CHECK (attendance_status IN ('pending', 'present', 'absent', 'excused')),
    CONSTRAINT group_training_participants_minutes_check
        CHECK (credited_minutes >= 0),
    CONSTRAINT group_training_participants_version_check
        CHECK (version > 0)
)
SQL);

            DB::statement('ALTER TABLE calendar_resource_claims DROP CONSTRAINT IF EXISTS calendar_claim_closed_shape');
            ConstraintWriteFence::install('A14-TBL-GROUP-TRAINING', [[
                'name' => 'calendar_claim_closed_shape',
                'table' => 'calendar_resource_claims',
                'columns' => ['claim_owner_kind', 'student_id', 'instructor_id', 'vehicle_id', 'location_id', 'starts_at', 'ends_at'],
                'predicate' => "src.ends_at > src.starts_at AND src.claim_owner_kind IN ('calendar_event','availability_slot_booking','training_session','group_training_session') AND num_nonnulls(src.student_id,src.instructor_id,src.vehicle_id,src.location_id) = 1",
            ]]);

            TriggerWriteFence::replaceReviewed(
                'A14-TBL-GROUP-TRAINING',
                CalendarResourceClaimsProjectionGuards::definitions(),
            );

            $calendarFinalStateGuards = array_values(array_filter(
                CalendarTriggerGuards::definitions(),
                static fn (array $guard): bool => $guard['name'] === 'calendar_schedule_claim_final_state',
            ));
            if (count($calendarFinalStateGuards) !== 1) {
                throw new LogicException('A14 could not resolve the reviewed calendar final-state guard.');
            }
            TriggerWriteFence::replaceReviewed('A14-TBL-GROUP-TRAINING', $calendarFinalStateGuards);
            TriggerWriteFence::install('A14-TBL-GROUP-TRAINING', GroupTrainingSessionFinalStateGuards::definitions());
            TriggerWriteFence::replaceReviewed('A14-TBL-GROUP-TRAINING', GroupTrainingLedgerEntryShapeGuards::definitions());
            TriggerWriteFence::install('A14-TBL-GROUP-TRAINING', GroupTrainingLedgerFinalStateGuards::definitions());

            DB::statement(<<<'SQL'
CREATE TABLE IF NOT EXISTS group_training_attendance_events (
    id uuid PRIMARY KEY,
    organization_id uuid NOT NULL,
    group_training_session_id uuid NOT NULL,
    participant_id uuid NOT NULL,
    event_type varchar(24) NOT NULL,
    previous_status varchar(24) NULL,
    new_status varchar(24) NOT NULL,
    previous_minutes integer NULL,
    new_minutes integer NOT NULL,
    reason text NOT NULL,
    actor_user_id uuid NOT NULL,
    created_at timestamptz NOT NULL,
    CONSTRAINT group_training_attendance_events_participant_fk
        FOREIGN KEY (organization_id, group_training_session_id, participant_id)
        REFERENCES group_training_session_participants (organization_id, group_training_session_id, id),
    CONSTRAINT group_training_attendance_events_type_check
        CHECK (event_type IN ('marked', 'corrected')),
    CONSTRAINT group_training_attendance_events_minutes_check
        CHECK (new_minutes >= 0),
    CONSTRAINT group_training_attendance_events_reason_check
        CHECK (length(trim(reason)) > 0)
)
SQL);

            DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION group_training_attendance_events_reject_mutation()
RETURNS trigger
LANGUAGE plpgsql
AS $a14$
BEGIN
    RAISE EXCEPTION 'group training attendance history is append-only';
END;
$a14$
SQL);
            DB::statement('DROP TRIGGER IF EXISTS group_training_attendance_events_immutable ON group_training_attendance_events');
            DB::statement(<<<'SQL'
CREATE TRIGGER group_training_attendance_events_immutable
BEFORE UPDATE OR DELETE ON group_training_attendance_events
FOR EACH ROW EXECUTE FUNCTION group_training_attendance_events_reject_mutation()
SQL);

            DB::statement('ALTER TABLE training_hour_ledger_entries ADD COLUMN IF NOT EXISTS group_training_session_id uuid NULL');
            DB::statement('ALTER TABLE training_hour_ledger_entries ALTER COLUMN training_session_id DROP NOT NULL');
            DB::statement(<<<'SQL'
DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint WHERE conname = 'training_hour_ledger_group_session_fk'
    ) THEN
        ALTER TABLE training_hour_ledger_entries
            ADD CONSTRAINT training_hour_ledger_group_session_fk
            FOREIGN KEY (organization_id, group_training_session_id)
            REFERENCES group_training_sessions (organization_id, id)
            NOT VALID;
    END IF;
END
$$
SQL);
            DB::statement(<<<'SQL'
DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint WHERE conname = 'training_hour_ledger_course_org_fk'
    ) THEN
        ALTER TABLE training_hour_ledger_entries
            ADD CONSTRAINT training_hour_ledger_course_org_fk
            FOREIGN KEY (organization_id, course_enrollment_id)
            REFERENCES course_enrollments (organization_id, id)
            NOT VALID;
    END IF;
END
$$
SQL);
            DB::statement(<<<'SQL'
DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint WHERE conname = 'training_hour_ledger_group_participant_fk'
    ) THEN
        ALTER TABLE training_hour_ledger_entries
            ADD CONSTRAINT training_hour_ledger_group_participant_fk
            FOREIGN KEY (organization_id, group_training_session_id, course_enrollment_id)
            REFERENCES group_training_session_participants (organization_id, group_training_session_id, course_enrollment_id)
            NOT VALID;
    END IF;
END
$$
SQL);
            DB::statement(<<<'SQL'
DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint WHERE conname = 'training_hour_ledger_source_xor_check'
    ) THEN
        ALTER TABLE training_hour_ledger_entries
            ADD CONSTRAINT training_hour_ledger_source_xor_check
            CHECK (
                NOT (training_session_id IS NOT NULL AND group_training_session_id IS NOT NULL)
                AND (
                    entry_type <> 'credit'
                    OR training_session_id IS NOT NULL
                    OR group_training_session_id IS NOT NULL
                )
            ) NOT VALID;
    END IF;
END
$$
SQL);
            DB::statement(<<<'SQL'
CREATE UNIQUE INDEX IF NOT EXISTS training_hour_ledger_group_credit_unique
ON training_hour_ledger_entries (group_training_session_id, course_enrollment_id)
WHERE group_training_session_id IS NOT NULL AND entry_type = 'credit'
SQL);
            DB::statement('CREATE INDEX IF NOT EXISTS group_training_sessions_org_starts_idx ON group_training_sessions (organization_id, starts_at)');
            DB::statement('CREATE INDEX IF NOT EXISTS group_training_participants_org_course_idx ON group_training_session_participants (organization_id, course_enrollment_id)');
            DB::statement('CREATE INDEX IF NOT EXISTS group_training_attendance_events_org_session_idx ON group_training_attendance_events (organization_id, group_training_session_id, created_at)');
        });

        foreach ([
            'group_training_sessions',
            'group_training_session_participants',
            'group_training_attendance_events',
        ] as $table) {
            if (! Schema::hasTable($table)) {
                throw new LogicException("A14-TBL-GROUP-TRAINING postcondition failed for {$table}.");
            }
        }
    }

    public function down(): void
    {
        throw new LogicException('Automatic destructive down is forbidden for A14 group attendance.');
    }
};
