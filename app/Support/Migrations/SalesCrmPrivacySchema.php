<?php

namespace App\Support\Migrations;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

final class SalesCrmPrivacySchema
{
    private const NODE = 'S5CRM-PRIVACY';

    public static function preflight(): void
    {
        self::assertContext('preflight');
        foreach (['sales_crm_privacy_policies', 'sales_lead_privacy_holds', 'sales_lead_privacy_hold_events'] as $table) {
            if (Schema::hasTable($table)) {
                throw new LogicException("Sales CRM privacy table {$table} already exists before controlled expansion.");
            }
        }
        foreach (['sales_leads', 'sales_lead_tasks', 'sales_lead_contact_consents', 'organizations', 'organization_memberships'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new LogicException("Sales CRM privacy prerequisite table {$table} is missing.");
            }
        }
        foreach (['anonymized_at', 'anonymized_by_membership_id', 'anonymization_reason_code', 'anonymization_policy_version', 'archive_reason_code'] as $column) {
            if (Schema::hasColumn('sales_leads', $column)) {
                throw new LogicException("Sales CRM privacy column {$column} already exists before controlled expansion.");
            }
        }
    }

    public static function expand(): void
    {
        self::assertContext('expand');
        DB::statement(<<<'SQL'
            CREATE TABLE sales_crm_privacy_policies (
                organization_id uuid PRIMARY KEY REFERENCES organizations(id),
                retention_months smallint,
                policy_reference varchar(160),
                policy_version integer NOT NULL DEFAULT 1 CHECK (policy_version > 0),
                effective_at timestamptz,
                updated_by_membership_id uuid,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT sales_crm_privacy_retention_range CHECK (retention_months IS NULL OR retention_months BETWEEN 1 AND 120),
                CONSTRAINT sales_crm_privacy_policy_complete CHECK (
                    (retention_months IS NULL AND policy_reference IS NULL AND effective_at IS NULL)
                    OR
                    (retention_months IS NOT NULL AND policy_reference IS NOT NULL AND length(trim(policy_reference)) > 0 AND effective_at IS NOT NULL)
                ),
                CONSTRAINT sales_crm_privacy_policy_actor_fk FOREIGN KEY (organization_id, updated_by_membership_id)
                    REFERENCES organization_memberships (organization_id, id)
            )
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE sales_lead_privacy_holds (
                id uuid PRIMARY KEY,
                organization_id uuid NOT NULL REFERENCES organizations(id),
                sales_lead_id uuid NOT NULL,
                hold_code varchar(32) NOT NULL CHECK (hold_code IN ('legal_hold', 'dispute', 'investigation', 'other')),
                reason varchar(500) NOT NULL CHECK (length(trim(reason)) > 0),
                created_by_membership_id uuid NOT NULL,
                created_at timestamptz NOT NULL,
                released_by_membership_id uuid,
                released_at timestamptz,
                CONSTRAINT sales_lead_privacy_holds_org_id_unique UNIQUE (organization_id, id),
                CONSTRAINT sales_lead_privacy_holds_lead_fk FOREIGN KEY (organization_id, sales_lead_id)
                    REFERENCES sales_leads (organization_id, id),
                CONSTRAINT sales_lead_privacy_holds_creator_fk FOREIGN KEY (organization_id, created_by_membership_id)
                    REFERENCES organization_memberships (organization_id, id),
                CONSTRAINT sales_lead_privacy_holds_releaser_fk FOREIGN KEY (organization_id, released_by_membership_id)
                    REFERENCES organization_memberships (organization_id, id),
                CONSTRAINT sales_lead_privacy_holds_release_pair CHECK (
                    (released_by_membership_id IS NULL AND released_at IS NULL)
                    OR (released_by_membership_id IS NOT NULL AND released_at IS NOT NULL)
                )
            )
            SQL);
        DB::statement('CREATE UNIQUE INDEX sales_lead_privacy_holds_active_uidx ON sales_lead_privacy_holds (organization_id, sales_lead_id) WHERE released_at IS NULL');
        DB::statement('CREATE INDEX sales_lead_privacy_holds_lead_idx ON sales_lead_privacy_holds (organization_id, sales_lead_id, created_at DESC)');
        DB::statement(<<<'SQL'
            CREATE TABLE sales_lead_privacy_hold_events (
                id uuid PRIMARY KEY,
                organization_id uuid NOT NULL,
                hold_id uuid NOT NULL,
                event_type varchar(16) NOT NULL CHECK (event_type IN ('created', 'released')),
                actor_membership_id uuid NOT NULL,
                reason_code varchar(40) NOT NULL,
                request_id varchar(64) NOT NULL,
                occurred_at timestamptz NOT NULL,
                CONSTRAINT sales_lead_privacy_hold_events_hold_fk FOREIGN KEY (organization_id, hold_id)
                    REFERENCES sales_lead_privacy_holds (organization_id, id),
                CONSTRAINT sales_lead_privacy_hold_events_actor_fk FOREIGN KEY (organization_id, actor_membership_id)
                    REFERENCES organization_memberships (organization_id, id)
            )
            SQL);
        DB::statement('CREATE INDEX sales_lead_privacy_hold_events_history_idx ON sales_lead_privacy_hold_events (organization_id, hold_id, occurred_at, id)');
        DB::statement('CREATE TRIGGER sales_lead_privacy_hold_events_append_only BEFORE UPDATE OR DELETE ON sales_lead_privacy_hold_events FOR EACH ROW EXECUTE FUNCTION sales_crm_append_only_guard()');

        DB::statement(<<<'SQL'
            ALTER TABLE sales_leads
                ADD COLUMN archive_reason_code varchar(40),
                ADD COLUMN anonymized_at timestamptz,
                ADD COLUMN anonymized_by_membership_id uuid,
                ADD COLUMN anonymization_reason_code varchar(40),
                ADD COLUMN anonymization_policy_version integer
            SQL);
        DB::statement('ALTER TABLE sales_leads DROP CONSTRAINT sales_leads_contact_required');
        DB::statement(<<<'SQL'
            ALTER TABLE sales_leads
                ADD CONSTRAINT sales_leads_contact_required CHECK (
                    anonymized_at IS NOT NULL
                    OR ((phone_display IS NOT NULL AND length(trim(phone_display)) > 0)
                    OR (email_display IS NOT NULL AND length(trim(email_display)) > 0))
                ),
                ADD CONSTRAINT sales_leads_anonymization_state CHECK (
                    (anonymized_at IS NULL
                        AND anonymized_by_membership_id IS NULL
                        AND anonymization_reason_code IS NULL
                        AND anonymization_policy_version IS NULL)
                    OR
                    (anonymized_at IS NOT NULL
                        AND archived_at IS NOT NULL
                        AND anonymized_by_membership_id IS NOT NULL
                        AND anonymization_reason_code IS NOT NULL
                        AND anonymization_policy_version IS NOT NULL
                        AND first_name = '[Zanonimizowano]'
                        AND last_name = '[Zanonimizowano]'
                        AND phone_display IS NULL
                        AND phone_normalized IS NULL
                        AND email_display IS NULL
                        AND email_normalized IS NULL
                        AND preferred_contact_channel IS NULL
                        AND preferred_location_id IS NULL
                        AND source_code IS NULL
                        AND next_follow_up_at IS NULL)
                ),
                ADD CONSTRAINT sales_leads_anonymizer_org_fk FOREIGN KEY (organization_id, anonymized_by_membership_id)
                    REFERENCES organization_memberships (organization_id, id)
            SQL);
        DB::statement('CREATE INDEX sales_leads_org_archived_idx ON sales_leads (organization_id, archived_at, id) WHERE archived_at IS NOT NULL');
    }

    public static function validate(): void
    {
        self::assertContext('validate');
        if (! Schema::hasTable('sales_crm_privacy_policies') || ! Schema::hasTable('sales_lead_privacy_holds') || ! Schema::hasTable('sales_lead_privacy_hold_events')
            || ! Schema::hasColumns('sales_leads', ['archive_reason_code', 'anonymized_at', 'anonymized_by_membership_id', 'anonymization_reason_code', 'anonymization_policy_version'])) {
            throw new LogicException('Sales CRM privacy schema is incomplete.');
        }
        foreach (['sales_lead_privacy_holds_active_uidx', 'sales_lead_privacy_holds_lead_idx', 'sales_lead_privacy_hold_events_history_idx', 'sales_leads_org_archived_idx'] as $index) {
            if (DB::selectOne('SELECT 1 FROM pg_indexes WHERE schemaname = current_schema() AND indexname = ?', [$index]) === null) {
                throw new LogicException("Sales CRM privacy index {$index} is missing.");
            }
        }
        foreach (['sales_leads_anonymization_state', 'sales_leads_anonymizer_org_fk', 'sales_crm_privacy_policy_complete', 'sales_lead_privacy_hold_events_hold_fk', 'sales_lead_privacy_hold_events_actor_fk'] as $constraint) {
            if (DB::selectOne('SELECT 1 FROM pg_constraint WHERE conname = ?', [$constraint]) === null) {
                throw new LogicException("Sales CRM privacy constraint {$constraint} is missing.");
            }
        }
    }

    private static function assertContext(string $phase): void
    {
        ControlledMigrationContext::assertActive($phase, self::NODE);
        if (DB::connection()->getDriverName() !== 'pgsql' || DB::transactionLevel() < 1
            || ! Schema::hasTable('organizations') || ! Schema::hasTable('organization_memberships')) {
            throw new LogicException('Sales CRM privacy migration requires PostgreSQL transaction and tenant identity tables.');
        }
    }
}
