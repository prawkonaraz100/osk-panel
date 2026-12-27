<?php

namespace App\Support\Migrations;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

final class RecurringLessonSeriesSchema
{
    private const NODE = 'S5CAL-RECURRING-SERIES';

    public static function preflight(): void
    {
        self::assertContext('preflight');
        foreach (['organizations', 'organization_memberships', 'course_enrollments', 'training_sessions', 'training_session_attendance', 'calendar_resource_claims', 'staff_profiles', 'vehicles', 'locations'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new LogicException("Recurring lesson series prerequisite table {$table} is missing.");
            }
        }
        if (Schema::hasTable('recurring_driving_lesson_series') || Schema::hasTable('recurring_driving_lesson_series_occurrences')
            || Schema::hasTable('recurring_driving_lesson_series_events')) {
            throw new LogicException('Recurring lesson series tables already exist before controlled expansion.');
        }
    }

    public static function expand(): void
    {
        self::assertContext('expand');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS organization_memberships_org_id_recurring_series_uidx ON organization_memberships (organization_id, id)');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS course_enrollments_org_id_recurring_series_uidx ON course_enrollments (organization_id, id)');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS training_sessions_org_id_recurring_series_uidx ON training_sessions (organization_id, id)');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS training_sessions_org_id_id_course_recurring_series_uidx ON training_sessions (organization_id, id, course_enrollment_id)');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS staff_profiles_org_id_recurring_series_uidx ON staff_profiles (organization_id, id)');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS vehicles_org_id_recurring_series_uidx ON vehicles (organization_id, id)');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS locations_org_id_recurring_series_uidx ON locations (organization_id, id)');

        DB::statement(<<<'SQL'
            CREATE TABLE recurring_driving_lesson_series (
                id uuid PRIMARY KEY,
                organization_id uuid NOT NULL REFERENCES organizations(id) ON DELETE RESTRICT,
                course_enrollment_id uuid NOT NULL,
                weeks smallint NOT NULL CHECK (weeks BETWEEN 2 AND 12),
                weekdays jsonb NOT NULL CHECK (jsonb_typeof(weekdays) = 'array' AND jsonb_array_length(weekdays) BETWEEN 1 AND 7),
                timezone varchar(64) NOT NULL,
                local_start_time time NOT NULL,
                duration_minutes smallint NOT NULL CHECK (duration_minutes BETWEEN 15 AND 240),
                instructor_id uuid NOT NULL,
                vehicle_id uuid,
                location_id uuid,
                display_name varchar(255),
                status varchar(12) NOT NULL CHECK (status IN ('active', 'closed')),
                version integer NOT NULL CHECK (version > 0),
                created_by_membership_id uuid NOT NULL,
                updated_by_membership_id uuid NOT NULL,
                created_by_user_id uuid NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT recurring_driving_lesson_series_org_id_unique UNIQUE (organization_id, id),
                CONSTRAINT recurring_driving_lesson_series_org_id_course_unique UNIQUE (organization_id, id, course_enrollment_id),
                CONSTRAINT recurring_driving_lesson_series_org_course_fk FOREIGN KEY (organization_id, course_enrollment_id)
                    REFERENCES course_enrollments (organization_id, id) ON DELETE RESTRICT,
                CONSTRAINT recurring_driving_lesson_series_org_instructor_fk FOREIGN KEY (organization_id, instructor_id)
                    REFERENCES staff_profiles (organization_id, id) ON DELETE RESTRICT,
                CONSTRAINT recurring_driving_lesson_series_org_vehicle_fk FOREIGN KEY (organization_id, vehicle_id)
                    REFERENCES vehicles (organization_id, id) ON DELETE RESTRICT,
                CONSTRAINT recurring_driving_lesson_series_org_location_fk FOREIGN KEY (organization_id, location_id)
                    REFERENCES locations (organization_id, id) ON DELETE RESTRICT,
                CONSTRAINT recurring_driving_lesson_series_org_created_by_fk FOREIGN KEY (organization_id, created_by_membership_id)
                    REFERENCES organization_memberships (organization_id, id) ON DELETE RESTRICT,
                CONSTRAINT recurring_driving_lesson_series_org_updated_by_fk FOREIGN KEY (organization_id, updated_by_membership_id)
                    REFERENCES organization_memberships (organization_id, id) ON DELETE RESTRICT
            )
        SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE recurring_driving_lesson_series_occurrences (
                organization_id uuid NOT NULL,
                series_id uuid NOT NULL,
                course_enrollment_id uuid NOT NULL,
                training_session_id uuid NOT NULL,
                occurrence_date date NOT NULL,
                created_at timestamptz NOT NULL,
                CONSTRAINT recurring_driving_lesson_series_occurrences_pk PRIMARY KEY (organization_id, series_id, training_session_id),
                CONSTRAINT recurring_driving_lesson_series_occurrences_date_unique UNIQUE (organization_id, series_id, occurrence_date, training_session_id),
                CONSTRAINT recurring_driving_lesson_series_occurrences_session_unique UNIQUE (organization_id, training_session_id),
                CONSTRAINT recurring_driving_lesson_series_occurrences_series_fk FOREIGN KEY (organization_id, series_id, course_enrollment_id)
                    REFERENCES recurring_driving_lesson_series (organization_id, id, course_enrollment_id) ON DELETE RESTRICT,
                CONSTRAINT recurring_driving_lesson_series_occurrences_session_fk FOREIGN KEY (organization_id, training_session_id, course_enrollment_id)
                    REFERENCES training_sessions (organization_id, id, course_enrollment_id) ON DELETE RESTRICT
            )
        SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE recurring_driving_lesson_series_events (
                id uuid PRIMARY KEY,
                organization_id uuid NOT NULL,
                series_id uuid NOT NULL,
                training_session_id uuid,
                actor_membership_id uuid NOT NULL,
                actor_user_id uuid NOT NULL,
                event_type varchar(32) NOT NULL CHECK (event_type IN ('series_created', 'occurrence_created', 'occurrence_rescheduled', 'series_rescheduled', 'occurrence_cancelled', 'series_occurrences_cancelled')),
                request_id varchar(128) NOT NULL,
                reason varchar(1000),
                before_state jsonb,
                after_state jsonb,
                created_at timestamptz NOT NULL,
                CONSTRAINT recurring_driving_lesson_series_events_org_series_fk FOREIGN KEY (organization_id, series_id)
                    REFERENCES recurring_driving_lesson_series (organization_id, id) ON DELETE RESTRICT,
                CONSTRAINT recurring_driving_lesson_series_events_org_session_fk FOREIGN KEY (organization_id, training_session_id)
                    REFERENCES training_sessions (organization_id, id) ON DELETE RESTRICT,
                CONSTRAINT recurring_driving_lesson_series_events_org_actor_fk FOREIGN KEY (organization_id, actor_membership_id)
                    REFERENCES organization_memberships (organization_id, id) ON DELETE RESTRICT
            )
        SQL);
        DB::statement('CREATE INDEX recurring_driving_lesson_series_org_created_idx ON recurring_driving_lesson_series (organization_id, created_at DESC)');
        DB::statement('CREATE INDEX recurring_driving_lesson_series_occurrences_series_idx ON recurring_driving_lesson_series_occurrences (organization_id, series_id, occurrence_date)');
        DB::statement('CREATE INDEX recurring_driving_lesson_series_events_series_idx ON recurring_driving_lesson_series_events (organization_id, series_id, created_at)');
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_recurring_driving_lesson_series_occurrence_mutation()
            RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Recurring lesson series occurrence membership is immutable' USING ERRCODE = '55000';
            END;
            $$
        SQL);
        DB::statement(<<<'SQL'
            CREATE TRIGGER recurring_driving_lesson_series_occurrences_immutable
            BEFORE UPDATE OR DELETE ON recurring_driving_lesson_series_occurrences
            FOR EACH ROW EXECUTE FUNCTION prevent_recurring_driving_lesson_series_occurrence_mutation()
        SQL);
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_recurring_driving_lesson_series_event_mutation()
            RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Recurring lesson series events are append-only' USING ERRCODE = '55000';
            END;
            $$
        SQL);
        DB::statement(<<<'SQL'
            CREATE TRIGGER recurring_driving_lesson_series_events_append_only
            BEFORE UPDATE OR DELETE ON recurring_driving_lesson_series_events
            FOR EACH ROW EXECUTE FUNCTION prevent_recurring_driving_lesson_series_event_mutation()
        SQL);
    }

    public static function validate(): void
    {
        self::assertContext('validate');
        foreach ([
            'recurring_driving_lesson_series' => ['id', 'organization_id', 'course_enrollment_id', 'timezone', 'version', 'created_by_membership_id'],
            'recurring_driving_lesson_series_occurrences' => ['organization_id', 'series_id', 'course_enrollment_id', 'training_session_id', 'occurrence_date'],
            'recurring_driving_lesson_series_events' => ['id', 'organization_id', 'series_id', 'training_session_id', 'event_type', 'actor_membership_id', 'request_id', 'before_state', 'after_state'],
        ] as $table => $columns) {
            if (! Schema::hasTable($table)) {
                throw new LogicException("Controlled recurring series migration did not create {$table}.");
            }
            foreach ($columns as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    throw new LogicException("Controlled recurring series schema is missing {$table}.{$column}.");
                }
            }
        }
        $constraints = DB::table('pg_constraint')->whereRaw("conrelid IN ('recurring_driving_lesson_series'::regclass, 'recurring_driving_lesson_series_occurrences'::regclass, 'recurring_driving_lesson_series_events'::regclass)")
            ->pluck('conname')->map(static fn ($name): string => (string) $name)->all();
        foreach ([
            'recurring_driving_lesson_series_org_id_unique', 'recurring_driving_lesson_series_org_id_course_unique', 'recurring_driving_lesson_series_org_course_fk',
            'recurring_driving_lesson_series_org_instructor_fk', 'recurring_driving_lesson_series_org_vehicle_fk',
            'recurring_driving_lesson_series_org_location_fk', 'recurring_driving_lesson_series_org_created_by_fk',
            'recurring_driving_lesson_series_org_updated_by_fk', 'recurring_driving_lesson_series_occurrences_pk', 'recurring_driving_lesson_series_occurrences_date_unique',
            'recurring_driving_lesson_series_occurrences_session_unique', 'recurring_driving_lesson_series_occurrences_series_fk',
            'recurring_driving_lesson_series_occurrences_session_fk', 'recurring_driving_lesson_series_events_org_series_fk',
            'recurring_driving_lesson_series_events_org_session_fk', 'recurring_driving_lesson_series_events_org_actor_fk',
        ] as $constraint) {
            if (! in_array($constraint, $constraints, true)) {
                throw new LogicException("Controlled recurring series schema is missing constraint {$constraint}.");
            }
        }
        if (DB::selectOne("SELECT 1 FROM pg_indexes WHERE schemaname = current_schema() AND tablename = 'training_sessions' AND indexname = 'training_sessions_org_id_id_course_recurring_series_uidx'") === null) {
            throw new LogicException('Canonical TrainingSession course-scope index is missing.');
        }
        if (DB::selectOne("SELECT 1 FROM pg_trigger WHERE tgname = 'recurring_driving_lesson_series_occurrences_immutable' AND NOT tgisinternal") === null) {
            throw new LogicException('Recurring lesson series occurrence membership trigger is missing.');
        }
        if (DB::selectOne("SELECT 1 FROM pg_trigger WHERE tgname = 'recurring_driving_lesson_series_events_append_only' AND NOT tgisinternal") === null) {
            throw new LogicException('Recurring lesson series event append-only trigger is missing.');
        }
    }

    private static function assertContext(string $phase): void
    {
        ControlledMigrationContext::assertActive($phase, self::NODE);
        if (DB::connection()->getDriverName() !== 'pgsql' || DB::transactionLevel() < 1
            || ! Schema::hasTable('organizations') || ! Schema::hasTable('organization_memberships')) {
            throw new LogicException('Recurring lesson series migration requires PostgreSQL transaction and tenant identity tables.');
        }
    }
}
