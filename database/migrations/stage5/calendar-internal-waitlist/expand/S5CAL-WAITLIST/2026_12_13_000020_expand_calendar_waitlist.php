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

        try {

            if (DB::connection()->getDriverName() !== 'pgsql' || Schema::hasTable('calendar_waitlist_entries') || Schema::hasTable('calendar_waitlist_events')) {
                throw new LogicException('Calendar waitlist expand requires PostgreSQL and absent target tables.');
            }

            DB::statement(<<<'SQL'
    CREATE TABLE calendar_waitlist_entries (
        id uuid NOT NULL,
        organization_id uuid NOT NULL,
        student_id uuid NOT NULL,
        driving_category_id uuid NOT NULL,
        preferred_from timestamptz NULL,
        preferred_until timestamptz NULL,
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
        CONSTRAINT calendar_waitlist_entries_status_check CHECK (status IN ('waiting','offered','fulfilled','cancelled')),
        CONSTRAINT calendar_waitlist_entries_position_check CHECK (position > 0),
        CONSTRAINT calendar_waitlist_entries_preference_check CHECK (preferred_until IS NULL OR preferred_from IS NULL OR preferred_until > preferred_from),
        CONSTRAINT calendar_waitlist_entries_assignment_check CHECK (
          (status = 'offered' AND assigned_slot_id IS NOT NULL AND assigned_by_membership_id IS NOT NULL AND assigned_at IS NOT NULL)
          OR (status <> 'offered' AND assigned_slot_id IS NULL AND assigned_by_membership_id IS NULL AND assigned_at IS NULL)
        ),
        CONSTRAINT calendar_waitlist_entries_closed_check CHECK (
          (status IN ('fulfilled','cancelled') AND closed_at IS NOT NULL)
          OR (status IN ('waiting','offered') AND closed_at IS NULL)
        )
    )
    SQL);
            DB::statement('CREATE INDEX calendar_waitlist_fifo_idx ON calendar_waitlist_entries (organization_id, status, position, created_at, id)');
            DB::statement('CREATE UNIQUE INDEX calendar_waitlist_active_student_idx ON calendar_waitlist_entries (organization_id, student_id) WHERE status IN (\'waiting\', \'offered\')');

            DB::statement(<<<'SQL'
    CREATE TABLE calendar_waitlist_events (
        id uuid NOT NULL PRIMARY KEY,
        organization_id uuid NOT NULL,
        waitlist_entry_id uuid NOT NULL,
        actor_membership_id uuid NOT NULL,
        event_type varchar(24) NOT NULL,
        before_state jsonb NOT NULL,
        after_state jsonb NOT NULL,
        request_id varchar(128) NOT NULL,
        occurred_at timestamptz NOT NULL,
        CONSTRAINT calendar_waitlist_events_entry_fk FOREIGN KEY (organization_id, waitlist_entry_id)
            REFERENCES calendar_waitlist_entries (organization_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT calendar_waitlist_events_actor_fk FOREIGN KEY (actor_membership_id)
            REFERENCES organization_memberships (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
        CONSTRAINT calendar_waitlist_events_type_check CHECK (event_type IN ('created','updated','offered','fulfilled','cancelled','reopened'))
    )
    SQL);
            DB::statement('CREATE INDEX calendar_waitlist_events_history_idx ON calendar_waitlist_events (organization_id, waitlist_entry_id, occurred_at, id)');

            DB::unprepared(<<<'SQL'
    CREATE FUNCTION calendar_waitlist_events_immutable_guard() RETURNS trigger
    LANGUAGE plpgsql AS $$
    BEGIN
        RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'calendar waitlist event history is append-only';
    END;
    $$;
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
    LANGUAGE plpgsql AS $
    BEGIN
        IF NOT EXISTS (
            SELECT 1 FROM students
            WHERE id = NEW.student_id AND organization_id = NEW.organization_id
        ) THEN
            RAISE EXCEPTION USING ERRCODE = '23503', MESSAGE = 'calendar waitlist student must belong to entry organization';
        END IF;
        IF NOT EXISTS (
            SELECT 1 FROM organization_memberships
            WHERE id = NEW.created_by_membership_id AND organization_id = NEW.organization_id
        ) THEN
            RAISE EXCEPTION USING ERRCODE = '23503', MESSAGE = 'calendar waitlist creator must belong to entry organization';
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
    $;
    CREATE TRIGGER calendar_waitlist_entries_tenant_guard
    BEFORE INSERT OR UPDATE ON calendar_waitlist_entries
    FOR EACH ROW EXECUTE FUNCTION calendar_waitlist_entries_tenant_guard()
    SQL);

            DB::unprepared(<<<'SQL'
    CREATE FUNCTION calendar_waitlist_events_tenant_guard() RETURNS trigger
    LANGUAGE plpgsql AS $
    BEGIN
        IF NOT EXISTS (
            SELECT 1 FROM organization_memberships
            WHERE id = NEW.actor_membership_id AND organization_id = NEW.organization_id
        ) THEN
            RAISE EXCEPTION USING ERRCODE = '23503', MESSAGE = 'calendar waitlist event actor must belong to event organization';
        END IF;

        RETURN NEW;
    END;
    $;
    CREATE TRIGGER calendar_waitlist_events_tenant_guard
    BEFORE INSERT ON calendar_waitlist_events
    FOR EACH ROW EXECUTE FUNCTION calendar_waitlist_events_tenant_guard()
    SQL);

            if (! Schema::hasTable('calendar_waitlist_entries') || ! Schema::hasTable('calendar_waitlist_events')) {
                throw new LogicException('Calendar waitlist expand postcondition failed.');
            }
        } catch (Throwable $exception) {
            fwrite(STDERR, 'Stage-5 calendar waitlist expand root cause: '.$exception->getMessage().PHP_EOL);
            throw $exception;
        }

    public function down(): void
    {
        throw new LogicException('Automatic destructive down is forbidden for calendar waitlist.');
    }
};
