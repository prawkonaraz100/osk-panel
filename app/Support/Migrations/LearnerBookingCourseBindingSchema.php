<?php

namespace App\Support\Migrations;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

final class LearnerBookingCourseBindingSchema
{
    private const NODE = 'S5BOOK-TBL-LEARNER-BOOKING-COURSE-BINDINGS';

    public static function preflight(): void
    {
        self::lockBaseline('preflight');
        self::assertAbsent();
    }

    public static function expand(): void
    {
        self::lockBaseline('expand');
        self::assertAbsent();

        DB::statement('ALTER TABLE course_enrollments ADD CONSTRAINT learner_binding_course_identity_key UNIQUE (organization_id, student_id, id)');
        DB::statement('ALTER TABLE learner_slot_publications ADD CONSTRAINT learner_binding_publication_identity_key UNIQUE (organization_id, availability_slot_id, id)');
        DB::statement(<<<'SQL'
CREATE TABLE learner_booking_course_bindings (
    organization_id uuid NOT NULL,
    availability_slot_id uuid NOT NULL,
    student_id uuid NOT NULL,
    course_enrollment_id uuid NOT NULL,
    publication_id uuid NOT NULL,
    created_at timestamptz NOT NULL,
    CONSTRAINT learner_booking_course_bindings_pkey PRIMARY KEY (availability_slot_id),
    CONSTRAINT learner_binding_slot_fk FOREIGN KEY (organization_id, availability_slot_id)
        REFERENCES availability_slots (organization_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT learner_binding_course_fk FOREIGN KEY (organization_id, student_id, course_enrollment_id)
        REFERENCES course_enrollments (organization_id, student_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT learner_binding_publication_fk FOREIGN KEY (organization_id, availability_slot_id, publication_id)
        REFERENCES learner_slot_publications (organization_id, availability_slot_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
)
SQL);
        DB::unprepared(<<<'SQL'
CREATE FUNCTION learner_booking_binding_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP <> 'INSERT' THEN
        RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'learner booking binding is immutable';
    END IF;
    IF NOT EXISTS (
        SELECT 1 FROM availability_slots s
        JOIN course_enrollments c
          ON c.organization_id = s.organization_id AND c.id = NEW.course_enrollment_id
        JOIN learner_slot_publications p
          ON p.organization_id = s.organization_id AND p.availability_slot_id = s.id
          AND p.id = NEW.publication_id
        WHERE s.organization_id = NEW.organization_id AND s.id = NEW.availability_slot_id
          AND s.status = 'booked' AND s.booked_student_id = NEW.student_id
          AND s.training_session_id IS NULL
          AND c.student_id = NEW.student_id AND c.completed_at IS NULL
          AND c.interrupted_at IS NULL AND c.cancelled_at IS NULL
          AND p.driving_category_id = c.driving_category_id
          AND p.withdrawn_at IS NULL AND p.slot_version = s.version - 1
    ) THEN
        RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'learner booking binding does not match current booking';
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER learner_booking_binding_guard
BEFORE INSERT OR UPDATE OR DELETE ON learner_booking_course_bindings
FOR EACH ROW EXECUTE FUNCTION learner_booking_binding_guard()
SQL);
        DB::statement('CREATE TRIGGER learner_booking_binding_no_truncate BEFORE TRUNCATE ON learner_booking_course_bindings FOR EACH STATEMENT EXECUTE FUNCTION learner_booking_binding_guard()');
    }

    public static function validate(): void
    {
        self::lockBaseline('validate');
        if (! Schema::hasTable('learner_booking_course_bindings')) {
            throw new LogicException('Learner booking binding table is missing.');
        }

        DB::statement('LOCK TABLE learner_booking_course_bindings IN ACCESS EXCLUSIVE MODE');
        foreach ([
            'learner_booking_course_bindings_pkey',
            'learner_binding_slot_fk',
            'learner_binding_course_fk',
            'learner_binding_publication_fk',
        ] as $constraint) {
            $exists = DB::selectOne(
                "SELECT 1 AS present FROM pg_constraint WHERE conrelid = 'learner_booking_course_bindings'::regclass AND conname = ? AND convalidated",
                [$constraint],
            );
            if ($exists === null) {
                throw new LogicException('Learner booking binding constraint missing or invalid: '.$constraint);
            }
        }
        foreach (['learner_booking_binding_guard', 'learner_booking_binding_no_truncate'] as $trigger) {
            if (DB::selectOne(
                "SELECT 1 AS present FROM pg_trigger WHERE tgrelid = 'learner_booking_course_bindings'::regclass AND tgname = ? AND tgenabled = 'O' AND NOT tgisinternal",
                [$trigger],
            ) === null) {
                throw new LogicException('Learner booking binding trigger missing or disabled: '.$trigger);
            }
        }
    }

    private static function lockBaseline(string $phase): void
    {
        ControlledMigrationContext::assertActive($phase, self::NODE);
        if (DB::connection()->getDriverName() !== 'pgsql' || DB::transactionLevel() < 1
            || ! Schema::hasTable('learner_slot_publications')
            || ! Schema::hasColumn('audit_logs', 'actor_learner_account_id')) {
            throw new LogicException('Learner booking binding requires PostgreSQL transaction and prior learner extensions.');
        }

        DB::statement('LOCK TABLE availability_slots, course_enrollments, learner_slot_publications IN ACCESS EXCLUSIVE MODE');
    }

    private static function assertAbsent(): void
    {
        if (Schema::hasTable('learner_booking_course_bindings') || DB::selectOne(
            "SELECT 1 AS present FROM pg_constraint WHERE (conrelid = 'course_enrollments'::regclass AND conname = 'learner_binding_course_identity_key') OR (conrelid = 'learner_slot_publications'::regclass AND conname = 'learner_binding_publication_identity_key')",
        ) !== null || DB::selectOne("SELECT to_regprocedure('learner_booking_binding_guard()') AS guard")->guard !== null) {
            throw new LogicException('Unexpected existing learner booking binding objects; manual review required.');
        }
    }
}
