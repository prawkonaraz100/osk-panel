<?php

use App\Support\Migrations\ControlledMigrationContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        ControlledMigrationContext::assertActive('expand', 'S5CAL-WAITLIST');

        if (DB::connection()->getDriverName() !== 'pgsql' || Schema::hasTable('calendar_waitlist_entries') || Schema::hasTable('calendar_waitlist_events') || Schema::hasTable('calendar_waitlist_settings') || Schema::hasTable('calendar_cancelled_lesson_offers') || Schema::hasTable('calendar_waitlist_consent_evidence')) {
            throw new LogicException('Calendar waitlist expand requires PostgreSQL and absent target tables.');
        }

        DB::statement(<<<'SQL'
CREATE TABLE calendar_waitlist_entries (
    id uuid NOT NULL,
    organization_id uuid NOT NULL,
    student_id uuid NULL,
    driving_category_id uuid NOT NULL,
    preferred_from timestamptz NULL,
    preferred_until timestamptz NULL,
    preferred_instructor_id uuid NULL REFERENCES staff_profiles (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    preferred_vehicle_id uuid NULL REFERENCES vehicles (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    contact_anonymized_at timestamptz NULL,
    retention_legal_hold boolean NOT NULL DEFAULT false,
    retention_legal_hold_reason varchar(1000) NULL,
    retention_legal_hold_set_at timestamptz NULL,
    retention_legal_hold_set_by_membership_id uuid NULL REFERENCES organization_memberships (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    retention_legal_hold_cleared_at timestamptz NULL,
    offer_expires_at timestamptz NULL,
    status varchar(16) NOT NULL DEFAULT 'waiting',
    position bigint NOT NULL,
    note varchar(1000) NULL,
    assigned_slot_id uuid NULL,
    assigned_by_membership_id uuid NULL,
    assigned_at timestamptz NULL,
    created_by_membership_id uuid NOT NULL,
    created_at timestamptz NOT NULL,
    updated_at timestamptz NOT NULL,
    closed_at timestamptz NULL,
    CONSTRAINT calendar_waitlist_entries_pkey PRIMARY KEY (id),
    CONSTRAINT calendar_waitlist_entries_org_id_id_unique UNIQUE (organization_id, id),
    CONSTRAINT calendar_waitlist_entries_category_fk FOREIGN KEY (driving_category_id)
        REFERENCES driving_categories (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT calendar_waitlist_entries_student_fk FOREIGN KEY (student_id)
        REFERENCES students (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT calendar_waitlist_entries_creator_fk FOREIGN KEY (created_by_membership_id)
        REFERENCES organization_memberships (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT calendar_waitlist_entries_assigner_fk FOREIGN KEY (assigned_by_membership_id)
        REFERENCES organization_memberships (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT calendar_waitlist_entries_slot_fk FOREIGN KEY (assigned_slot_id)
        REFERENCES availability_slots (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT calendar_waitlist_entries_status_check CHECK (status IN ('waiting','offered','accepted','rejected','expired','fulfilled','cancelled')),
    CONSTRAINT calendar_waitlist_entries_contact_anonymization_check CHECK (
        (student_id IS NOT NULL AND contact_anonymized_at IS NULL)
        OR (student_id IS NULL AND contact_anonymized_at IS NOT NULL AND note IS NULL AND status IN ('accepted','rejected','fulfilled','cancelled','expired'))
    ),
    CONSTRAINT calendar_waitlist_entries_retention_hold_check CHECK (
        (retention_legal_hold = false AND (
            (retention_legal_hold_reason IS NULL AND retention_legal_hold_set_at IS NULL AND retention_legal_hold_set_by_membership_id IS NULL AND retention_legal_hold_cleared_at IS NULL)
            OR (retention_legal_hold_reason IS NULL AND retention_legal_hold_set_at IS NULL AND retention_legal_hold_set_by_membership_id IS NULL AND retention_legal_hold_cleared_at IS NOT NULL)
            OR (length(trim(retention_legal_hold_reason)) > 0 AND retention_legal_hold_set_at IS NOT NULL AND retention_legal_hold_set_by_membership_id IS NOT NULL AND retention_legal_hold_cleared_at IS NOT NULL)
        ))
        OR (retention_legal_hold = true AND length(trim(retention_legal_hold_reason)) > 0 AND retention_legal_hold_set_at IS NOT NULL AND retention_legal_hold_set_by_membership_id IS NOT NULL AND retention_legal_hold_cleared_at IS NULL)
    ),
    CONSTRAINT calendar_waitlist_entries_position_check CHECK (position > 0),
    CONSTRAINT calendar_waitlist_entries_preference_check CHECK (preferred_until IS NULL OR preferred_from IS NULL OR preferred_until > preferred_from),
    CONSTRAINT calendar_waitlist_entries_assignment_check CHECK (
      (status = 'offered' AND assigned_slot_id IS NOT NULL AND assigned_by_membership_id IS NOT NULL AND assigned_at IS NOT NULL AND offer_expires_at IS NOT NULL)
      OR (status <> 'offered' AND assigned_slot_id IS NULL AND assigned_by_membership_id IS NULL AND assigned_at IS NULL AND offer_expires_at IS NULL)
    ),
    CONSTRAINT calendar_waitlist_entries_closed_check CHECK (
      (status IN ('accepted','rejected','fulfilled','cancelled') AND closed_at IS NOT NULL)
      OR (status IN ('waiting','offered','expired') AND closed_at IS NULL)
    )
)
SQL);
        DB::statement('CREATE INDEX calendar_waitlist_fifo_idx ON calendar_waitlist_entries (organization_id, status, position, created_at, id)');
        DB::statement('CREATE UNIQUE INDEX calendar_waitlist_active_student_idx ON calendar_waitlist_entries (organization_id, student_id) WHERE status IN (\'waiting\', \'offered\')');

        DB::statement(<<<'SQL'
CREATE TABLE calendar_waitlist_consent_evidence (
    id uuid PRIMARY KEY,
    organization_id uuid NOT NULL,
    waitlist_entry_id uuid NOT NULL,
    evidence_type varchar(24) NOT NULL,
    evidence_reference varchar(255) NULL,
    text_version varchar(64) NULL,
    event_at timestamptz NOT NULL,
    captured_by_membership_id uuid NULL REFERENCES organization_memberships (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    redacted_at timestamptz NULL,
    created_at timestamptz NOT NULL,
    updated_at timestamptz NOT NULL,
    CONSTRAINT calendar_waitlist_consent_evidence_entry_fk FOREIGN KEY (organization_id, waitlist_entry_id)
        REFERENCES calendar_waitlist_entries (organization_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT calendar_waitlist_consent_evidence_shape_check CHECK (
        (redacted_at IS NULL AND evidence_type IN ('signed_form','paper_form','recorded_verbal','other') AND length(trim(evidence_reference)) > 0 AND length(trim(text_version)) > 0 AND captured_by_membership_id IS NOT NULL)
        OR (redacted_at IS NOT NULL AND evidence_type = 'redacted' AND evidence_reference IS NULL AND text_version IS NULL AND captured_by_membership_id IS NULL)
    )
)
SQL);
        DB::statement('CREATE UNIQUE INDEX calendar_waitlist_consent_evidence_entry_idx ON calendar_waitlist_consent_evidence (organization_id, waitlist_entry_id)');
        DB::unprepared(<<<'SQL'
CREATE FUNCTION calendar_waitlist_consent_evidence_tenant_guard() RETURNS trigger
LANGUAGE plpgsql AS $consent_guard$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM calendar_waitlist_entries WHERE id = NEW.waitlist_entry_id AND organization_id = NEW.organization_id) THEN
        RAISE EXCEPTION USING ERRCODE = '23503', MESSAGE = 'waitlist consent evidence must belong to entry organization';
    END IF;
    IF NEW.captured_by_membership_id IS NOT NULL AND NOT EXISTS (
        SELECT 1 FROM organization_memberships WHERE id = NEW.captured_by_membership_id AND organization_id = NEW.organization_id
    ) THEN
        RAISE EXCEPTION USING ERRCODE = '23503', MESSAGE = 'waitlist consent evidence actor must belong to organization';
    END IF;
    RETURN NEW;
END;
$consent_guard$;
CREATE TRIGGER calendar_waitlist_consent_evidence_tenant_guard
BEFORE INSERT OR UPDATE ON calendar_waitlist_consent_evidence
FOR EACH ROW EXECUTE FUNCTION calendar_waitlist_consent_evidence_tenant_guard()
SQL);
        DB::unprepared(<<<'SQL'
CREATE FUNCTION calendar_waitlist_consent_evidence_redaction_guard() RETURNS trigger
LANGUAGE plpgsql AS $consent_redaction$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'waitlist consent evidence may only be redacted after its retention period';
    END IF;
    IF current_setting('app.retention_executor', true) IS DISTINCT FROM 'on'
       OR OLD.redacted_at IS NOT NULL OR NEW.redacted_at IS NULL
       OR NEW.redacted_at < OLD.event_at + interval '36 months' OR NEW.redacted_at > clock_timestamp()
       OR EXISTS (
           SELECT 1 FROM calendar_waitlist_entries
           WHERE id = OLD.waitlist_entry_id AND organization_id = OLD.organization_id AND retention_legal_hold = true
       )
       OR ROW(NEW.id, NEW.organization_id, NEW.waitlist_entry_id, NEW.event_at, NEW.created_at)
          IS DISTINCT FROM
          ROW(OLD.id, OLD.organization_id, OLD.waitlist_entry_id, OLD.event_at, OLD.created_at)
       OR NEW.evidence_type <> 'redacted' OR NEW.evidence_reference IS NOT NULL
       OR NEW.text_version IS NOT NULL OR NEW.captured_by_membership_id IS NOT NULL THEN
        RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'waitlist consent evidence permits one-way retention redaction only';
    END IF;
    RETURN NEW;
END;
$consent_redaction$;
CREATE TRIGGER calendar_waitlist_consent_evidence_redaction_guard
BEFORE UPDATE OR DELETE ON calendar_waitlist_consent_evidence
FOR EACH ROW EXECUTE FUNCTION calendar_waitlist_consent_evidence_redaction_guard()
SQL);

        DB::statement(<<<'SQL'
CREATE TABLE calendar_waitlist_events (
    id uuid NOT NULL PRIMARY KEY,
    organization_id uuid NOT NULL,
    waitlist_entry_id uuid NOT NULL,
    actor_kind varchar(24) NOT NULL DEFAULT 'organization_membership',
    actor_membership_id uuid NULL,
    actor_system_key varchar(64) NULL,
    event_type varchar(32) NOT NULL,
    before_state jsonb NOT NULL,
    after_state jsonb NOT NULL,
    request_id varchar(128) NOT NULL,
    occurred_at timestamptz NOT NULL,
    redacted_at timestamptz NULL,
    CONSTRAINT calendar_waitlist_events_entry_fk FOREIGN KEY (organization_id, waitlist_entry_id)
        REFERENCES calendar_waitlist_entries (organization_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT calendar_waitlist_events_actor_fk FOREIGN KEY (actor_membership_id)
        REFERENCES organization_memberships (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT calendar_waitlist_events_actor_check CHECK (
        (actor_kind = 'organization_membership' AND actor_membership_id IS NOT NULL AND actor_system_key IS NULL AND redacted_at IS NULL)
        OR (actor_kind = 'system' AND actor_membership_id IS NULL AND actor_system_key IN ('calendar_waitlist_expiry','calendar_waitlist_retention') AND redacted_at IS NULL)
        OR (actor_kind = 'redacted' AND actor_membership_id IS NULL AND actor_system_key IS NULL AND redacted_at IS NOT NULL)
    ),
    CONSTRAINT calendar_waitlist_events_type_check CHECK (event_type IN ('created','updated','offered','accepted','rejected','expired','fulfilled','cancelled','reopened','lesson_offer_created','lesson_offer_accepted','lesson_offer_rejected','lesson_offer_expired','retention_hold_placed','retention_hold_released','contact_anonymized','consent_evidence_anonymized','audit_evidence_redacted'))
)
SQL);
        DB::statement(<<<'SQL'
CREATE TABLE calendar_waitlist_settings (
    organization_id uuid NOT NULL PRIMARY KEY REFERENCES organizations (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    offer_ttl_minutes integer NOT NULL DEFAULT 120,
    updated_by_membership_id uuid NOT NULL REFERENCES organization_memberships (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    created_at timestamptz NOT NULL,
    updated_at timestamptz NOT NULL,
    CONSTRAINT calendar_waitlist_settings_ttl_check CHECK (offer_ttl_minutes BETWEEN 15 AND 1440)
)
SQL);
        DB::unprepared(<<<'SQL'
CREATE FUNCTION calendar_waitlist_settings_tenant_guard() RETURNS trigger
LANGUAGE plpgsql AS $waitlist_settings_guard$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM organization_memberships WHERE id = NEW.updated_by_membership_id AND organization_id = NEW.organization_id) THEN
        RAISE EXCEPTION USING ERRCODE = '23503', MESSAGE = 'waitlist setting actor must belong to organization';
    END IF;
    RETURN NEW;
END;
$waitlist_settings_guard$;
CREATE TRIGGER calendar_waitlist_settings_tenant_guard
BEFORE INSERT OR UPDATE ON calendar_waitlist_settings
FOR EACH ROW EXECUTE FUNCTION calendar_waitlist_settings_tenant_guard()
SQL);

        DB::statement('CREATE INDEX calendar_waitlist_events_history_idx ON calendar_waitlist_events (organization_id, waitlist_entry_id, occurred_at, id)');

        DB::unprepared(<<<'SQL'
CREATE FUNCTION calendar_waitlist_events_immutable_guard() RETURNS trigger
LANGUAGE plpgsql AS $waitlist_event_redaction$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'calendar waitlist event history may not be deleted';
    END IF;
    IF current_setting('app.retention_executor', true) IS DISTINCT FROM 'on'
       OR OLD.redacted_at IS NOT NULL OR NEW.redacted_at IS NULL
       OR NEW.redacted_at < OLD.occurred_at + interval '36 months' OR NEW.redacted_at > clock_timestamp()
       OR EXISTS (
           SELECT 1 FROM calendar_waitlist_entries
           WHERE id = OLD.waitlist_entry_id AND organization_id = OLD.organization_id AND retention_legal_hold = true
       )
       OR ROW(NEW.id, NEW.organization_id, NEW.waitlist_entry_id, NEW.event_type, NEW.request_id, NEW.occurred_at)
          IS DISTINCT FROM
          ROW(OLD.id, OLD.organization_id, OLD.waitlist_entry_id, OLD.event_type, OLD.request_id, OLD.occurred_at)
       OR NEW.actor_kind <> 'redacted' OR NEW.actor_membership_id IS NOT NULL OR NEW.actor_system_key IS NOT NULL
       OR NEW.before_state <> '{"redacted":true}'::jsonb OR NEW.after_state <> '{"redacted":true}'::jsonb THEN
        RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'calendar waitlist event history permits one-way 36-month redaction only';
    END IF;
    RETURN NEW;
END;
$waitlist_event_redaction$;
CREATE TRIGGER calendar_waitlist_events_immutable
BEFORE UPDATE OR DELETE ON calendar_waitlist_events
FOR EACH ROW EXECUTE FUNCTION calendar_waitlist_events_immutable_guard()
SQL);

        DB::unprepared(<<<'SQL'
CREATE FUNCTION calendar_waitlist_entries_delete_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'calendar waitlist entries must be cancelled, not deleted';
END;
$$;
CREATE TRIGGER calendar_waitlist_entries_no_delete
BEFORE DELETE ON calendar_waitlist_entries
FOR EACH ROW EXECUTE FUNCTION calendar_waitlist_entries_delete_guard()
SQL);

        DB::unprepared(<<<'SQL'
CREATE FUNCTION calendar_waitlist_entries_tenant_guard() RETURNS trigger
LANGUAGE plpgsql AS $waitlist_guard$
DECLARE
    latest_relationship_end timestamptz;
BEGIN
    IF NEW.student_id IS NOT NULL AND NOT EXISTS (
        SELECT 1 FROM students
        WHERE id = NEW.student_id AND organization_id = NEW.organization_id
    ) THEN
        RAISE EXCEPTION USING ERRCODE = '23503', MESSAGE = 'calendar waitlist student must belong to entry organization';
    END IF;
    IF NEW.student_id IS NULL AND NEW.contact_anonymized_at IS NULL THEN
        RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'waitlist student may be detached only by retention anonymization';
    END IF;
    IF TG_OP = 'UPDATE' AND OLD.contact_anonymized_at IS NULL AND NEW.contact_anonymized_at IS NOT NULL THEN
        IF current_setting('app.retention_executor', true) IS DISTINCT FROM 'on' OR OLD.retention_legal_hold THEN
            RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'waitlist contact anonymization requires privileged executor and no legal hold';
        END IF;
        IF OLD.student_id IS NULL OR OLD.closed_at IS NULL
           OR OLD.status NOT IN ('accepted','rejected','fulfilled','cancelled','expired') THEN
            RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'waitlist contact retention requires a terminal closed entry';
        END IF;
        IF EXISTS (
            SELECT 1 FROM course_enrollments
            WHERE organization_id = OLD.organization_id AND student_id = OLD.student_id
              AND completed_at IS NULL AND interrupted_at IS NULL AND cancelled_at IS NULL
        ) OR EXISTS (
            SELECT 1 FROM calendar_cancelled_lesson_offers
            WHERE organization_id = OLD.organization_id AND waitlist_entry_id = OLD.id AND status = 'offered'
        ) THEN
            RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'active waitlist relationships block contact retention';
        END IF;
        SELECT MAX(GREATEST(
            COALESCE(completed_at, '-infinity'::timestamptz),
            COALESCE(interrupted_at, '-infinity'::timestamptz),
            COALESCE(cancelled_at, '-infinity'::timestamptz)
        ))
        INTO latest_relationship_end
        FROM course_enrollments
        WHERE organization_id = OLD.organization_id AND student_id = OLD.student_id;
        IF NEW.contact_anonymized_at > clock_timestamp()
           OR NEW.contact_anonymized_at < GREATEST(OLD.closed_at, COALESCE(latest_relationship_end, OLD.closed_at)) + interval '30 days' THEN
            RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'waitlist contact retention requires 30 days after the final relationship end';
        END IF;
    END IF;
    IF NOT EXISTS (
        SELECT 1 FROM organization_memberships
        WHERE id = NEW.created_by_membership_id AND organization_id = NEW.organization_id
    ) THEN
        RAISE EXCEPTION USING ERRCODE = '23503', MESSAGE = 'calendar waitlist creator must belong to entry organization';
    END IF;
    IF NEW.preferred_instructor_id IS NOT NULL AND NOT EXISTS (
        SELECT 1 FROM staff_profiles WHERE id = NEW.preferred_instructor_id AND organization_id = NEW.organization_id AND archived_at IS NULL
    ) THEN
        RAISE EXCEPTION USING ERRCODE = '23503', MESSAGE = 'preferred instructor must belong to entry organization';
    END IF;
    IF NEW.preferred_vehicle_id IS NOT NULL AND NOT EXISTS (
        SELECT 1 FROM vehicles WHERE id = NEW.preferred_vehicle_id AND organization_id = NEW.organization_id AND archived_at IS NULL
    ) THEN
        RAISE EXCEPTION USING ERRCODE = '23503', MESSAGE = 'preferred vehicle must belong to entry organization';
    END IF;
    IF NEW.retention_legal_hold_set_by_membership_id IS NOT NULL AND NOT EXISTS (
        SELECT 1 FROM organization_memberships WHERE id = NEW.retention_legal_hold_set_by_membership_id AND organization_id = NEW.organization_id
    ) THEN
        RAISE EXCEPTION USING ERRCODE = '23503', MESSAGE = 'waitlist legal hold actor must belong to entry organization';
    END IF;
    IF NEW.assigned_by_membership_id IS NOT NULL AND NOT EXISTS (
        SELECT 1 FROM organization_memberships
        WHERE id = NEW.assigned_by_membership_id AND organization_id = NEW.organization_id
    ) THEN
        RAISE EXCEPTION USING ERRCODE = '23503', MESSAGE = 'calendar waitlist assigner must belong to entry organization';
    END IF;
    IF NEW.assigned_slot_id IS NOT NULL AND NOT EXISTS (
        SELECT 1 FROM availability_slots
        WHERE id = NEW.assigned_slot_id AND organization_id = NEW.organization_id
    ) THEN
        RAISE EXCEPTION USING ERRCODE = '23503', MESSAGE = 'calendar waitlist slot must belong to entry organization';
    END IF;

    RETURN NEW;
END;
$waitlist_guard$;
CREATE TRIGGER calendar_waitlist_entries_tenant_guard
BEFORE INSERT OR UPDATE ON calendar_waitlist_entries
FOR EACH ROW EXECUTE FUNCTION calendar_waitlist_entries_tenant_guard()
SQL);

        DB::unprepared(<<<'SQL'
CREATE FUNCTION calendar_waitlist_events_tenant_guard() RETURNS trigger
LANGUAGE plpgsql AS $waitlist_guard$
BEGIN
    IF NEW.actor_kind = 'organization_membership' THEN
        IF NEW.actor_membership_id IS NULL OR NEW.actor_system_key IS NOT NULL OR NOT EXISTS (
            SELECT 1 FROM organization_memberships
            WHERE id = NEW.actor_membership_id AND organization_id = NEW.organization_id
        ) THEN
            RAISE EXCEPTION USING ERRCODE = '23503', MESSAGE = 'calendar waitlist membership actor must belong to event organization';
        END IF;
    ELSIF NEW.actor_kind = 'system' THEN
        IF NEW.actor_membership_id IS NOT NULL OR NEW.actor_system_key NOT IN ('calendar_waitlist_expiry','calendar_waitlist_retention') THEN
            RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'calendar waitlist system actor is not authorized';
        END IF;
    ELSE
        RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'calendar waitlist event actor kind is invalid';
    END IF;

    RETURN NEW;
END;
$waitlist_guard$;
CREATE TRIGGER calendar_waitlist_events_tenant_guard
BEFORE INSERT ON calendar_waitlist_events
FOR EACH ROW EXECUTE FUNCTION calendar_waitlist_events_tenant_guard()
SQL);

        DB::statement(<<<'SQL'
CREATE TABLE calendar_cancelled_lesson_offers (
    id uuid NOT NULL PRIMARY KEY,
    organization_id uuid NOT NULL,
    waitlist_entry_id uuid NOT NULL,
    training_session_id uuid NOT NULL REFERENCES training_sessions (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    course_enrollment_id uuid NULL,
    student_id uuid NULL,
    source_session_version bigint NOT NULL,
    starts_at timestamptz NOT NULL,
    ends_at timestamptz NOT NULL,
    instructor_id uuid NOT NULL,
    vehicle_id uuid NULL,
    location_id uuid NULL,
    status varchar(16) NOT NULL,
    offered_by_membership_id uuid NOT NULL REFERENCES organization_memberships (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    offered_at timestamptz NOT NULL,
    expires_at timestamptz NOT NULL,
    responded_by_membership_id uuid NULL REFERENCES organization_memberships (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    responded_actor_kind varchar(24) NOT NULL DEFAULT 'organization_membership',
    responded_system_key varchar(64) NULL,
    responded_at timestamptz NULL,
    created_at timestamptz NOT NULL,
    updated_at timestamptz NOT NULL,
    CONSTRAINT calendar_cancelled_lesson_offers_entry_fk FOREIGN KEY (organization_id, waitlist_entry_id)
        REFERENCES calendar_waitlist_entries (organization_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT calendar_cancelled_lesson_offers_status_check CHECK (status IN ('offered','accepted','rejected','expired')),
    CONSTRAINT calendar_cancelled_lesson_offers_interval_check CHECK (ends_at > starts_at),
    CONSTRAINT calendar_cancelled_lesson_offers_expiry_check CHECK (expires_at > offered_at),
    CONSTRAINT calendar_cancelled_lesson_offers_response_check CHECK (
      (status = 'offered' AND responded_by_membership_id IS NULL AND responded_actor_kind = 'organization_membership' AND responded_system_key IS NULL AND responded_at IS NULL)
      OR (status <> 'offered' AND responded_at IS NOT NULL AND (
          (responded_actor_kind = 'organization_membership' AND responded_by_membership_id IS NOT NULL AND responded_system_key IS NULL)
          OR (responded_actor_kind = 'system' AND responded_by_membership_id IS NULL AND responded_system_key = 'calendar_waitlist_expiry')
      ))
    )
)
SQL);
        DB::statement("CREATE UNIQUE INDEX calendar_cancelled_lesson_offers_active_entry_idx ON calendar_cancelled_lesson_offers (organization_id, waitlist_entry_id) WHERE status = 'offered'");
        DB::statement("CREATE UNIQUE INDEX calendar_cancelled_lesson_offers_active_lesson_idx ON calendar_cancelled_lesson_offers (organization_id, training_session_id) WHERE status = 'offered'");
        DB::statement('CREATE INDEX calendar_cancelled_lesson_offers_expiry_idx ON calendar_cancelled_lesson_offers (organization_id, status, expires_at)');
        DB::unprepared(<<<'SQL'
CREATE FUNCTION calendar_cancelled_lesson_offers_tenant_guard() RETURNS trigger
LANGUAGE plpgsql AS $offer_guard$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM training_sessions WHERE id = NEW.training_session_id AND organization_id = NEW.organization_id) THEN
        RAISE EXCEPTION USING ERRCODE = '23503', MESSAGE = 'cancelled lesson source must belong to offer organization';
    END IF;
    IF NEW.student_id IS NOT NULL AND NEW.course_enrollment_id IS NOT NULL THEN
        IF NOT EXISTS (SELECT 1 FROM calendar_waitlist_entries WHERE id = NEW.waitlist_entry_id AND organization_id = NEW.organization_id AND student_id = NEW.student_id) THEN
            RAISE EXCEPTION USING ERRCODE = '23503', MESSAGE = 'waitlist entry must belong to offer organization and student';
        END IF;
        IF NOT EXISTS (SELECT 1 FROM course_enrollments WHERE id = NEW.course_enrollment_id AND organization_id = NEW.organization_id AND student_id = NEW.student_id) THEN
            RAISE EXCEPTION USING ERRCODE = '23503', MESSAGE = 'candidate course must belong to offer organization and student';
        END IF;
    ELSIF current_setting('app.retention_executor', true) IS DISTINCT FROM 'on'
       OR NEW.student_id IS NOT NULL OR NEW.course_enrollment_id IS NOT NULL OR NOT EXISTS (
        SELECT 1 FROM calendar_waitlist_entries
        WHERE id = NEW.waitlist_entry_id AND organization_id = NEW.organization_id
          AND student_id IS NULL AND contact_anonymized_at IS NOT NULL AND retention_legal_hold = false
    ) THEN
        RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'cancelled lesson offer contact may be cleared only by waitlist retention';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM organization_memberships WHERE id = NEW.offered_by_membership_id AND organization_id = NEW.organization_id) THEN
        RAISE EXCEPTION USING ERRCODE = '23503', MESSAGE = 'offer actor must belong to offer organization';
    END IF;
    IF NEW.responded_actor_kind = 'organization_membership' THEN
        IF NEW.responded_system_key IS NOT NULL OR (NEW.responded_by_membership_id IS NOT NULL AND NOT EXISTS (
            SELECT 1 FROM organization_memberships WHERE id = NEW.responded_by_membership_id AND organization_id = NEW.organization_id
        )) THEN
            RAISE EXCEPTION USING ERRCODE = '23503', MESSAGE = 'offer responder must belong to offer organization';
        END IF;
    ELSIF NEW.responded_actor_kind = 'system' THEN
        IF NEW.responded_by_membership_id IS NOT NULL OR NEW.responded_system_key <> 'calendar_waitlist_expiry' THEN
            RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'cancelled lesson offer system responder is not authorized';
        END IF;
    ELSE
        RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'cancelled lesson offer responder kind is invalid';
    END IF;
    RETURN NEW;
END;
$offer_guard$;
CREATE TRIGGER calendar_cancelled_lesson_offers_tenant_guard
BEFORE INSERT OR UPDATE ON calendar_cancelled_lesson_offers
FOR EACH ROW EXECUTE FUNCTION calendar_cancelled_lesson_offers_tenant_guard()
SQL);

        DB::unprepared(<<<'SQL'
CREATE FUNCTION calendar_cancelled_lesson_offers_transition_guard() RETURNS trigger
LANGUAGE plpgsql AS $offer_transition$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'cancelled lesson offers are retained as immutable lifecycle records';
    END IF;
    IF current_setting('app.retention_executor', true) = 'on'
       AND OLD.status IN ('accepted','rejected','expired')
       AND OLD.student_id IS NOT NULL AND NEW.student_id IS NULL
       AND OLD.course_enrollment_id IS NOT NULL AND NEW.course_enrollment_id IS NULL
       AND ROW(NEW.organization_id, NEW.waitlist_entry_id, NEW.training_session_id, NEW.source_session_version,
               NEW.starts_at, NEW.ends_at, NEW.instructor_id, NEW.vehicle_id, NEW.location_id,
               NEW.offered_by_membership_id, NEW.offered_at, NEW.expires_at, NEW.created_at)
           IS NOT DISTINCT FROM
           ROW(OLD.organization_id, OLD.waitlist_entry_id, OLD.training_session_id, OLD.source_session_version,
               OLD.starts_at, OLD.ends_at, OLD.instructor_id, OLD.vehicle_id, OLD.location_id,
               OLD.offered_by_membership_id, OLD.offered_at, OLD.expires_at, OLD.created_at)
       AND EXISTS (
           SELECT 1 FROM calendar_waitlist_entries
           WHERE id = NEW.waitlist_entry_id AND organization_id = NEW.organization_id
             AND student_id IS NULL AND contact_anonymized_at IS NOT NULL
       ) THEN
        RETURN NEW;
    END IF;
    IF ROW(NEW.organization_id, NEW.waitlist_entry_id, NEW.training_session_id, NEW.course_enrollment_id,
           NEW.student_id, NEW.source_session_version, NEW.starts_at, NEW.ends_at, NEW.instructor_id,
           NEW.vehicle_id, NEW.location_id, NEW.offered_by_membership_id, NEW.offered_at, NEW.expires_at, NEW.created_at)
       IS DISTINCT FROM
       ROW(OLD.organization_id, OLD.waitlist_entry_id, OLD.training_session_id, OLD.course_enrollment_id,
           OLD.student_id, OLD.source_session_version, OLD.starts_at, OLD.ends_at, OLD.instructor_id,
           OLD.vehicle_id, OLD.location_id, OLD.offered_by_membership_id, OLD.offered_at, OLD.expires_at, OLD.created_at) THEN
        RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'cancelled lesson offer source snapshot is immutable';
    END IF;
    IF OLD.status <> 'offered' OR NEW.status NOT IN ('accepted','rejected','expired') THEN
        RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'invalid cancelled lesson offer state transition';
    END IF;
    RETURN NEW;
END;
$offer_transition$;
CREATE TRIGGER calendar_cancelled_lesson_offers_transition_guard
BEFORE UPDATE OR DELETE ON calendar_cancelled_lesson_offers
FOR EACH ROW EXECUTE FUNCTION calendar_cancelled_lesson_offers_transition_guard()
SQL);

        if (! Schema::hasTable('calendar_waitlist_entries') || ! Schema::hasTable('calendar_waitlist_events') || ! Schema::hasTable('calendar_cancelled_lesson_offers') || ! Schema::hasTable('calendar_waitlist_consent_evidence')) {
            throw new LogicException('Calendar waitlist expand postcondition failed.');
        }
    }

    public function down(): void
    {
        throw new LogicException('Automatic destructive down is forbidden for calendar waitlist.');
    }
};
