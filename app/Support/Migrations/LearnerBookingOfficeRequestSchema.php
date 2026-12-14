<?php

namespace App\Support\Migrations;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

final class LearnerBookingOfficeRequestSchema
{
    private const NODE = 'S5BOOK-TBL-LEARNER-BOOKING-REQUESTS';

    public static function preflight(): void
    {
        self::guard('preflight');
        foreach (['learner_booking_requests', 'learner_booking_request_events'] as $table) {
            if (Schema::hasTable($table)) {
                throw new LogicException('Unexpected existing learner booking request table; manual review required: '.$table);
            }
        }
    }

    public static function expand(): void
    {
        self::guard('expand');
        foreach (['learner_booking_requests', 'learner_booking_request_events'] as $table) {
            if (Schema::hasTable($table)) {
                throw new LogicException('Unexpected existing learner booking request table; manual review required: '.$table);
            }
        }
        DB::statement(<<<'SQL'
CREATE TABLE learner_booking_requests (
    id uuid NOT NULL,
    organization_id uuid NOT NULL,
    student_id uuid NOT NULL,
    course_enrollment_id uuid NOT NULL,
    availability_slot_id uuid NOT NULL,
    publication_id uuid NOT NULL,
    slot_version bigint NOT NULL CHECK (slot_version > 0),
    status varchar(16) NOT NULL CHECK (status IN ('pending','approved','rejected','withdrawn','conflict')),
    version bigint NOT NULL DEFAULT 1 CHECK (version > 0),
    idempotency_key uuid NOT NULL,
    submitted_by_user_id uuid NOT NULL,
    submitted_by_learner_account_id uuid NOT NULL,
    decided_by_membership_id uuid NULL,
    decision_reason varchar(500) NULL,
    created_at timestamptz NOT NULL,
    updated_at timestamptz NOT NULL,
    decided_at timestamptz NULL,
    CONSTRAINT learner_booking_requests_pkey PRIMARY KEY (id),
    CONSTRAINT learner_booking_requests_org_id_key UNIQUE (organization_id, id),
    CONSTRAINT learner_booking_requests_idempotency_key UNIQUE (organization_id, idempotency_key),
    CONSTRAINT learner_booking_requests_course_fk FOREIGN KEY (organization_id, student_id, course_enrollment_id) REFERENCES course_enrollments (organization_id, student_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT learner_booking_requests_slot_fk FOREIGN KEY (organization_id, availability_slot_id) REFERENCES availability_slots (organization_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT learner_booking_requests_publication_fk FOREIGN KEY (organization_id, availability_slot_id, publication_id) REFERENCES learner_slot_publications (organization_id, availability_slot_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT learner_booking_requests_submitter_fk FOREIGN KEY (organization_id, submitted_by_learner_account_id, submitted_by_user_id) REFERENCES student_learning_accounts (organization_id, id, user_id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT learner_booking_requests_decider_fk FOREIGN KEY (organization_id, decided_by_membership_id) REFERENCES organization_memberships (organization_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
)
SQL);
        DB::statement("CREATE UNIQUE INDEX learner_booking_requests_pending_student_slot_key ON learner_booking_requests (organization_id, student_id, availability_slot_id) WHERE status = 'pending'");
        DB::statement(<<<'SQL'
CREATE TABLE learner_booking_request_events (
    id uuid NOT NULL,
    organization_id uuid NOT NULL,
    request_id uuid NOT NULL,
    sequence bigint NOT NULL CHECK (sequence > 0),
    from_status varchar(16) NULL CHECK (from_status IS NULL OR from_status IN ('pending','approved','rejected','withdrawn','conflict')),
    to_status varchar(16) NOT NULL CHECK (to_status IN ('pending','approved','rejected','withdrawn','conflict')),
    request_version_before bigint NULL,
    request_version_after bigint NOT NULL CHECK (request_version_after > 0),
    actor_kind varchar(32) NOT NULL CHECK (actor_kind IN ('learner','organization_membership')),
    actor_user_id uuid NOT NULL,
    actor_membership_id uuid NULL,
    reason varchar(500) NULL,
    occurred_at timestamptz NOT NULL,
    CONSTRAINT learner_booking_request_events_pkey PRIMARY KEY (id),
    CONSTRAINT learner_booking_request_events_sequence_key UNIQUE (organization_id, request_id, sequence),
    CONSTRAINT learner_booking_request_events_request_fk FOREIGN KEY (organization_id, request_id) REFERENCES learner_booking_requests (organization_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT learner_booking_request_events_actor_membership_fk FOREIGN KEY (organization_id, actor_membership_id) REFERENCES organization_memberships (organization_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT learner_booking_request_events_actor_check CHECK ((actor_kind = 'learner' AND actor_membership_id IS NULL) OR (actor_kind = 'organization_membership' AND actor_membership_id IS NOT NULL))
)
SQL);
        DB::unprepared(<<<'SQL'
CREATE FUNCTION learner_booking_request_events_append_only() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'learner booking request history is append-only';
END;
$$;
CREATE TRIGGER learner_booking_request_events_immutable BEFORE UPDATE OR DELETE ON learner_booking_request_events FOR EACH ROW EXECUTE FUNCTION learner_booking_request_events_append_only();
CREATE TRIGGER learner_booking_request_events_no_truncate BEFORE TRUNCATE ON learner_booking_request_events FOR EACH STATEMENT EXECUTE FUNCTION learner_booking_request_events_append_only();
SQL);
    }

    public static function validate(): void
    {
        self::guard('validate');
        DB::statement('LOCK TABLE learner_booking_requests, learner_booking_request_events IN ACCESS EXCLUSIVE MODE');
        $actorKindLength = DB::selectOne("SELECT character_maximum_length FROM information_schema.columns WHERE table_schema=current_schema() AND table_name='learner_booking_request_events' AND column_name='actor_kind'");
        if ((int) ($actorKindLength->character_maximum_length ?? 0) !== 32) {
            throw new LogicException('Learner booking request event actor_kind must support the full organization membership discriminator.');
        }
        foreach (['learner_booking_requests_pkey', 'learner_booking_requests_org_id_key', 'learner_booking_requests_idempotency_key', 'learner_booking_requests_course_fk', 'learner_booking_requests_slot_fk', 'learner_booking_requests_publication_fk', 'learner_booking_requests_submitter_fk', 'learner_booking_requests_decider_fk'] as $constraint) {
            if (DB::selectOne("SELECT 1 FROM pg_constraint WHERE conrelid='learner_booking_requests'::regclass AND conname=? AND convalidated", [$constraint]) === null) {
                throw new LogicException('Learner booking request constraint missing or invalid: '.$constraint);
            }
        }
        foreach (['learner_booking_request_events_pkey', 'learner_booking_request_events_sequence_key', 'learner_booking_request_events_request_fk', 'learner_booking_request_events_actor_membership_fk'] as $constraint) {
            if (DB::selectOne("SELECT 1 FROM pg_constraint WHERE conrelid='learner_booking_request_events'::regclass AND conname=? AND convalidated", [$constraint]) === null) {
                throw new LogicException('Learner booking request event constraint missing or invalid: '.$constraint);
            }
        }
        foreach (['learner_booking_request_events_immutable', 'learner_booking_request_events_no_truncate'] as $trigger) {
            if (DB::selectOne("SELECT 1 FROM pg_trigger WHERE tgrelid='learner_booking_request_events'::regclass AND tgname=? AND tgenabled='O' AND NOT tgisinternal", [$trigger]) === null) {
                throw new LogicException('Learner booking request history trigger missing or disabled: '.$trigger);
            }
        }
    }

    private static function guard(string $phase): void
    {
        ControlledMigrationContext::assertActive($phase, self::NODE);
        if (DB::connection()->getDriverName() !== 'pgsql' || DB::transactionLevel() < 1 || ! Schema::hasTable('availability_slots') || ! Schema::hasTable('learner_slot_publications') || ! Schema::hasTable('learner_booking_course_bindings')) {
            throw new LogicException('Learner booking requests require PostgreSQL transaction and prior learner extensions.');
        }
    }
}
