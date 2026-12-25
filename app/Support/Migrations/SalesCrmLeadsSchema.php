<?php

namespace App\Support\Migrations;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

final class SalesCrmLeadsSchema
{
    private const NODE = 'S5CRM-TBL-SALES-LEADS';

    public static function preflight(): void
    {
        self::assertContext('preflight');
        foreach (['sales_leads', 'sales_lead_tasks', 'sales_lead_task_history', 'sales_lead_contact_consents', 'sales_lead_lifecycle_events'] as $table) {
            if (Schema::hasTable($table)) {
                throw new LogicException("Sales CRM table {$table} already exists before the controlled expansion.");
            }
        }
        foreach (['organizations', 'organization_memberships', 'students', 'locations', 'driving_categories'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new LogicException("Sales CRM prerequisite table {$table} is missing.");
            }
        }
    }

    public static function expand(): void
    {
        self::assertContext('expand');

        // These candidate keys make tenant identity part of every composite foreign key.
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS organization_memberships_org_id_sales_crm_uidx ON organization_memberships (organization_id, id)');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS locations_org_id_sales_crm_uidx ON locations (organization_id, id)');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS students_org_id_sales_crm_uidx ON students (organization_id, id)');

        DB::statement(<<<'SQL'
            CREATE TABLE sales_leads (
                id uuid PRIMARY KEY,
                organization_id uuid NOT NULL REFERENCES organizations(id),
                first_name varchar(100) NOT NULL CHECK (length(trim(first_name)) > 0),
                last_name varchar(100) NOT NULL CHECK (length(trim(last_name)) > 0),
                phone_display varchar(40),
                phone_normalized varchar(40),
                email_display varchar(254),
                email_normalized varchar(254),
                preferred_contact_channel varchar(16) CHECK (preferred_contact_channel IN ('phone', 'email', 'sms')),
                requested_category_id uuid REFERENCES driving_categories(id),
                preferred_location_id uuid,
                source_code varchar(40),
                status varchar(24) NOT NULL DEFAULT 'new'
                    CHECK (status IN ('new', 'contacted', 'qualified', 'offer_sent', 'enrolled', 'lost', 'withdrawn')),
                assigned_membership_id uuid,
                next_follow_up_at timestamptz,
                lost_reason_code varchar(40),
                converted_student_id uuid,
                created_by_membership_id uuid NOT NULL,
                version integer NOT NULL DEFAULT 1 CHECK (version > 0),
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                archived_at timestamptz,
                CONSTRAINT sales_leads_org_id_unique UNIQUE (organization_id, id),
                CONSTRAINT sales_leads_contact_required CHECK (
                    (phone_display IS NOT NULL AND length(trim(phone_display)) > 0)
                    OR (email_display IS NOT NULL AND length(trim(email_display)) > 0)
                ),
                CONSTRAINT sales_leads_phone_pair CHECK (
                    (phone_display IS NULL AND phone_normalized IS NULL)
                    OR (phone_display IS NOT NULL AND phone_normalized IS NOT NULL AND length(trim(phone_normalized)) > 0)
                ),
                CONSTRAINT sales_leads_email_pair CHECK (
                    (email_display IS NULL AND email_normalized IS NULL)
                    OR (email_display IS NOT NULL AND email_normalized IS NOT NULL AND length(trim(email_normalized)) > 0)
                ),
                CONSTRAINT sales_leads_enrolled_binding CHECK (
                    (status = 'enrolled' AND converted_student_id IS NOT NULL)
                    OR (status <> 'enrolled' AND converted_student_id IS NULL)
                ),
                CONSTRAINT sales_leads_lost_reason CHECK (
                    (status = 'lost' AND lost_reason_code IS NOT NULL AND length(trim(lost_reason_code)) > 0)
                    OR (status <> 'lost' AND lost_reason_code IS NULL)
                ),
                CONSTRAINT sales_leads_creator_org_fk FOREIGN KEY (organization_id, created_by_membership_id)
                    REFERENCES organization_memberships (organization_id, id),
                CONSTRAINT sales_leads_assignee_org_fk FOREIGN KEY (organization_id, assigned_membership_id)
                    REFERENCES organization_memberships (organization_id, id),
                CONSTRAINT sales_leads_location_org_fk FOREIGN KEY (organization_id, preferred_location_id)
                    REFERENCES locations (organization_id, id),
                CONSTRAINT sales_leads_student_org_fk FOREIGN KEY (organization_id, converted_student_id)
                    REFERENCES students (organization_id, id)
            )
            SQL);

        DB::statement('CREATE INDEX sales_leads_org_status_created_idx ON sales_leads (organization_id, status, created_at DESC, id)');
        DB::statement('CREATE INDEX sales_leads_org_assignee_status_followup_idx ON sales_leads (organization_id, assigned_membership_id, status, next_follow_up_at)');
        DB::statement('CREATE INDEX sales_leads_org_followup_idx ON sales_leads (organization_id, next_follow_up_at, id)');
        DB::statement('CREATE INDEX sales_leads_org_phone_idx ON sales_leads (organization_id, phone_normalized) WHERE phone_normalized IS NOT NULL');
        DB::statement('CREATE INDEX sales_leads_org_email_idx ON sales_leads (organization_id, email_normalized) WHERE email_normalized IS NOT NULL');

        DB::statement(<<<'SQL'
            CREATE TABLE sales_lead_tasks (
                id uuid PRIMARY KEY,
                organization_id uuid NOT NULL REFERENCES organizations(id),
                sales_lead_id uuid,
                student_id uuid,
                title varchar(160) NOT NULL CHECK (length(trim(title)) > 0),
                due_at timestamptz NOT NULL,
                priority smallint NOT NULL DEFAULT 2 CHECK (priority BETWEEN 1 AND 3),
                status varchar(16) NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'snoozed', 'completed', 'cancelled')),
                assigned_membership_id uuid,
                created_by_membership_id uuid NOT NULL,
                completed_at timestamptz,
                version integer NOT NULL DEFAULT 1 CHECK (version > 0),
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT sales_lead_tasks_org_id_unique UNIQUE (organization_id, id),
                CONSTRAINT sales_lead_tasks_lead_org_fk FOREIGN KEY (organization_id, sales_lead_id)
                    REFERENCES sales_leads (organization_id, id),
                CONSTRAINT sales_lead_tasks_student_org_fk FOREIGN KEY (organization_id, student_id)
                    REFERENCES students (organization_id, id),
                CONSTRAINT sales_lead_tasks_subject CHECK (sales_lead_id IS NOT NULL OR student_id IS NOT NULL),
                CONSTRAINT sales_lead_tasks_assignee_org_fk FOREIGN KEY (organization_id, assigned_membership_id)
                    REFERENCES organization_memberships (organization_id, id),
                CONSTRAINT sales_lead_tasks_creator_org_fk FOREIGN KEY (organization_id, created_by_membership_id)
                    REFERENCES organization_memberships (organization_id, id),
                CONSTRAINT sales_lead_tasks_completion CHECK (
                    (status = 'completed' AND completed_at IS NOT NULL)
                    OR (status <> 'completed' AND completed_at IS NULL)
                )
            )
            SQL);
        DB::statement('CREATE INDEX sales_lead_tasks_org_status_due_idx ON sales_lead_tasks (organization_id, status, due_at, id)');
        DB::statement('CREATE INDEX sales_lead_tasks_org_lead_status_due_idx ON sales_lead_tasks (organization_id, sales_lead_id, status, due_at)');
        DB::statement('CREATE INDEX sales_lead_tasks_org_assignee_status_due_idx ON sales_lead_tasks (organization_id, assigned_membership_id, status, due_at)');
        DB::statement('CREATE INDEX sales_lead_tasks_org_priority_due_idx ON sales_lead_tasks (organization_id, status, priority DESC, due_at, id)');
        DB::statement(<<<'SQL'
            CREATE TABLE sales_lead_task_history (
                id uuid PRIMARY KEY,
                organization_id uuid NOT NULL REFERENCES organizations(id),
                task_id uuid NOT NULL,
                event_type varchar(24) NOT NULL CHECK (event_type IN ('created', 'completed', 'snoozed', 'cancelled')),
                from_status varchar(16),
                to_status varchar(16) NOT NULL,
                previous_due_at timestamptz,
                due_at timestamptz,
                priority smallint NOT NULL CHECK (priority BETWEEN 1 AND 3),
                actor_membership_id uuid NOT NULL,
                reason varchar(240),
                request_id varchar(64) NOT NULL,
                task_version integer NOT NULL CHECK (task_version > 0),
                occurred_at timestamptz NOT NULL,
                CONSTRAINT sales_lead_task_history_task_org_fk FOREIGN KEY (organization_id, task_id)
                    REFERENCES sales_lead_tasks (organization_id, id),
                CONSTRAINT sales_lead_task_history_actor_org_fk FOREIGN KEY (organization_id, actor_membership_id)
                    REFERENCES organization_memberships (organization_id, id)
            )
            SQL);
        DB::statement('CREATE INDEX sales_lead_task_history_org_task_time_idx ON sales_lead_task_history (organization_id, task_id, occurred_at, id)');

        DB::statement(<<<'SQL'
            CREATE TABLE sales_lead_contact_consents (
                id uuid PRIMARY KEY,
                organization_id uuid NOT NULL REFERENCES organizations(id),
                sales_lead_id uuid NOT NULL,
                purpose_code varchar(40) NOT NULL,
                channel_code varchar(16) NOT NULL CHECK (channel_code IN ('phone', 'email', 'sms')),
                status varchar(16) NOT NULL CHECK (status IN ('granted', 'revoked')),
                wording_version varchar(64) NOT NULL,
                source_code varchar(40) NOT NULL,
                evidence_recorded_at timestamptz NOT NULL,
                actor_membership_id uuid,
                revoked_at timestamptz,
                CONSTRAINT sales_lead_contact_consents_lead_org_fk FOREIGN KEY (organization_id, sales_lead_id)
                    REFERENCES sales_leads (organization_id, id),
                CONSTRAINT sales_lead_contact_consents_actor_org_fk FOREIGN KEY (organization_id, actor_membership_id)
                    REFERENCES organization_memberships (organization_id, id),
                CONSTRAINT sales_lead_contact_consents_revocation CHECK (
                    (status = 'granted' AND revoked_at IS NULL)
                    OR (status = 'revoked' AND revoked_at IS NOT NULL)
                )
            )
            SQL);
        DB::statement('CREATE INDEX sales_lead_consents_org_lead_purpose_idx ON sales_lead_contact_consents (organization_id, sales_lead_id, purpose_code, channel_code, evidence_recorded_at)');

        DB::statement(<<<'SQL'
            CREATE TABLE sales_lead_lifecycle_events (
                id uuid PRIMARY KEY,
                organization_id uuid NOT NULL REFERENCES organizations(id),
                sales_lead_id uuid NOT NULL,
                event_type varchar(40) NOT NULL,
                from_status varchar(24),
                to_status varchar(24),
                actor_membership_id uuid NOT NULL,
                reason_code varchar(40),
                request_id varchar(64) NOT NULL,
                occurred_at timestamptz NOT NULL,
                CONSTRAINT sales_lead_lifecycle_events_lead_org_fk FOREIGN KEY (organization_id, sales_lead_id)
                    REFERENCES sales_leads (organization_id, id),
                CONSTRAINT sales_lead_lifecycle_events_actor_org_fk FOREIGN KEY (organization_id, actor_membership_id)
                    REFERENCES organization_memberships (organization_id, id)
            )
            SQL);
        DB::statement('CREATE INDEX sales_lead_events_org_lead_time_idx ON sales_lead_lifecycle_events (organization_id, sales_lead_id, occurred_at, id)');

        DB::statement(<<<'SQL'
            CREATE FUNCTION sales_crm_append_only_guard() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Sales CRM evidence is append-only' USING ERRCODE = '23514';
            END;
            $$
            SQL);
        DB::statement('CREATE TRIGGER sales_lead_consents_append_only BEFORE UPDATE OR DELETE ON sales_lead_contact_consents FOR EACH ROW EXECUTE FUNCTION sales_crm_append_only_guard()');
        DB::statement('CREATE TRIGGER sales_lead_events_append_only BEFORE UPDATE OR DELETE ON sales_lead_lifecycle_events FOR EACH ROW EXECUTE FUNCTION sales_crm_append_only_guard()');
        DB::statement('CREATE TRIGGER sales_lead_task_history_append_only BEFORE UPDATE OR DELETE ON sales_lead_task_history FOR EACH ROW EXECUTE FUNCTION sales_crm_append_only_guard()');
    }

    public static function validate(): void
    {
        self::assertContext('validate');
        foreach (['sales_leads', 'sales_lead_tasks', 'sales_lead_contact_consents', 'sales_lead_lifecycle_events'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new LogicException("Sales CRM table {$table} is missing after expansion.");
            }
        }
        foreach ([
            'sales_leads_org_status_created_idx',
            'sales_leads_org_assignee_status_followup_idx',
            'sales_leads_org_followup_idx',
            'sales_leads_org_phone_idx',
            'sales_leads_org_email_idx',
            'sales_lead_tasks_org_status_due_idx',
            'sales_lead_tasks_org_lead_status_due_idx',
            'sales_lead_tasks_org_assignee_status_due_idx',
            'sales_lead_tasks_org_priority_due_idx',
            'sales_lead_task_history_org_task_time_idx',
            'sales_lead_consents_org_lead_purpose_idx',
            'sales_lead_events_org_lead_time_idx',
        ] as $index) {
            if (DB::selectOne('SELECT 1 FROM pg_indexes WHERE schemaname = current_schema() AND indexname = ?', [$index]) === null) {
                throw new LogicException("Sales CRM index {$index} is missing.");
            }
        }
        foreach (['sales_lead_consents_append_only', 'sales_lead_events_append_only', 'sales_lead_task_history_append_only'] as $trigger) {
            if (DB::selectOne('SELECT 1 FROM pg_trigger WHERE tgrelid = ?::regclass AND tgname = ? AND tgenabled = \'O\'', [
                $trigger === 'sales_lead_consents_append_only' ? 'sales_lead_contact_consents' : ($trigger === 'sales_lead_events_append_only' ? 'sales_lead_lifecycle_events' : 'sales_lead_task_history'),
                $trigger,
            ]) === null) {
                throw new LogicException("Sales CRM append-only trigger {$trigger} is missing.");
            }
        }
    }

    private static function assertContext(string $phase): void
    {
        ControlledMigrationContext::assertActive($phase, self::NODE);
        if (DB::connection()->getDriverName() !== 'pgsql' || DB::transactionLevel() < 1
            || ! Schema::hasTable('organizations') || ! Schema::hasTable('organization_memberships')) {
            throw new LogicException('Sales CRM migration requires PostgreSQL transaction and tenant identity tables.');
        }
    }
}
