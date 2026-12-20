<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS staff_profiles_org_id_worktime_uidx ON staff_profiles (organization_id, id)');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS organization_memberships_org_id_worktime_uidx ON organization_memberships (organization_id, id)');
        DB::statement(<<<'SQL'
            CREATE TABLE work_time_entries (
                id uuid PRIMARY KEY,
                organization_id uuid NOT NULL REFERENCES organizations(id),
                staff_profile_id uuid NOT NULL,
                membership_id uuid NOT NULL,
                starts_at timestamptz NOT NULL,
                ends_at timestamptz,
                status varchar(16) NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'submitted', 'approved', 'rejected')),
                note varchar(500),
                version integer NOT NULL DEFAULT 1 CHECK (version > 0),
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT work_time_entries_positive CHECK (ends_at IS NULL OR ends_at > starts_at),
                CONSTRAINT work_time_entries_org_id_unique UNIQUE (organization_id, id),
                CONSTRAINT work_time_entries_staff_org_fk FOREIGN KEY (organization_id, staff_profile_id) REFERENCES staff_profiles (organization_id, id),
                CONSTRAINT work_time_entries_membership_org_fk FOREIGN KEY (organization_id, membership_id) REFERENCES organization_memberships (organization_id, id)
            )
        SQL);
        DB::statement('CREATE INDEX work_time_entries_org_start_idx ON work_time_entries (organization_id, starts_at DESC, id)');
        DB::statement('CREATE INDEX work_time_entries_staff_start_idx ON work_time_entries (organization_id, staff_profile_id, starts_at DESC, id)');
        DB::statement("CREATE UNIQUE INDEX work_time_entries_one_active_per_staff_uidx ON work_time_entries (organization_id, staff_profile_id) WHERE status IN ('open', 'submitted')");
        DB::statement(<<<'SQL'
            CREATE TABLE work_time_breaks (
                id uuid PRIMARY KEY,
                organization_id uuid NOT NULL REFERENCES organizations(id),
                work_time_entry_id uuid NOT NULL,
                starts_at timestamptz NOT NULL,
                ends_at timestamptz,
                created_at timestamptz NOT NULL,
                CONSTRAINT work_time_breaks_positive CHECK (ends_at IS NULL OR ends_at > starts_at),
                CONSTRAINT work_time_breaks_entry_org_fk FOREIGN KEY (organization_id, work_time_entry_id) REFERENCES work_time_entries (organization_id, id)
            )
        SQL);
        DB::statement('CREATE INDEX work_time_breaks_entry_start_idx ON work_time_breaks (organization_id, work_time_entry_id, starts_at)');
        DB::statement('CREATE UNIQUE INDEX work_time_breaks_one_active_uidx ON work_time_breaks (organization_id, work_time_entry_id) WHERE ends_at IS NULL');
        DB::statement(<<<'SQL'
            CREATE TABLE work_time_correction_events (
                id uuid PRIMARY KEY,
                organization_id uuid NOT NULL REFERENCES organizations(id),
                work_time_entry_id uuid NOT NULL,
                event_type varchar(24) NOT NULL CHECK (event_type IN ('created', 'break_started', 'break_ended', 'submitted', 'approved', 'rejected', 'corrected')),
                before_payload jsonb,
                after_payload jsonb NOT NULL,
                reason varchar(500),
                request_id uuid NOT NULL,
                created_at timestamptz NOT NULL,
                CONSTRAINT work_time_correction_events_entry_org_fk FOREIGN KEY (organization_id, work_time_entry_id) REFERENCES work_time_entries (organization_id, id),
                CONSTRAINT work_time_correction_events_request_unique UNIQUE (organization_id, request_id)
            )
        SQL);
        DB::statement('CREATE INDEX work_time_correction_events_entry_created_idx ON work_time_correction_events (organization_id, work_time_entry_id, created_at, id)');
        DB::statement(<<<'SQL'
            CREATE FUNCTION reject_work_time_correction_event_mutation() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'work_time_correction_events is append-only';
            END;
            $$ LANGUAGE plpgsql
        SQL);
        DB::statement('CREATE TRIGGER work_time_correction_events_immutable BEFORE UPDATE OR DELETE ON work_time_correction_events FOR EACH ROW EXECUTE FUNCTION reject_work_time_correction_event_mutation()');
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS work_time_correction_events');
        DB::statement('DROP FUNCTION IF EXISTS reject_work_time_correction_event_mutation()');
        DB::statement('DROP TABLE IF EXISTS work_time_breaks');
        DB::statement('DROP TABLE IF EXISTS work_time_entries');
    }
};
