<?php

namespace App\\Support\\Migrations;

use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;
use LogicException;

final class SalesCrmSegmentsSchema
{
    private const NODE = 'S5CRM-SEGMENTS';

    public static function preflight(): void
    {
        self::assertContext('preflight');
        foreach ([
            'sales_crm_segments',
            'sales_crm_segment_members',
            'sales_lead_tags',
            'sales_lead_tag_assignments',
            'sales_crm_segment_action_batches',
        ] as $table) {
            if (Schema::hasTable($table)) {
                throw new LogicException("Sales CRM segments table {$table} already exists before controlled expansion.");
            }
        }
        foreach ([
            'sales_leads',
            'sales_lead_tasks',
            'sales_lead_lifecycle_events',
            'crm_record_notes',
            'organizations',
            'organization_memberships',
            'audit_action_policy_currents',
        ] as $table) {
            if (! Schema::hasTable($table)) {
                throw new LogicException("Sales CRM segments prerequisite table {$table} is missing.");
            }
        }
        if (DB::selectOne("SELECT 1 FROM pg_proc WHERE proname = 'sales_crm_append_only_guard'") === null) {
            throw new LogicException('Sales CRM append-only guard function is missing.');
        }
    }

    public static function expand(): void
    {
        self::assertContext('expand');
        DB::statement(<<<'SQL'
            CREATE TABLE sales_crm_segments (
                id uuid PRIMARY KEY,
                organization_id uuid NOT NULL REFERENCES organizations(id),
                owner_membership_id uuid NOT NULL,
                created_by_membership_id uuid NOT NULL,
                name varchar(80) NOT NULL CHECK (length(trim(name)) BETWEEN 1 AND 80),
                segment_type varchar(12) NOT NULL CHECK (segment_type IN ('dynamic', 'snapshot')),
                criteria jsonb,
                source_segment_id uuid,
                version integer NOT NULL DEFAULT 1 CHECK (version > 0),
                archived_at timestamptz,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT sales_crm_segments_org_id_unique UNIQUE (organization_id, id),
                CONSTRAINT sales_crm_segments_owner_fk FOREIGN KEY (organization_id, owner_membership_id)
                    REFERENCES organization_memberships (organization_id, id),
                CONSTRAINT sales_crm_segments_creator_fk FOREIGN KEY (organization_id, created_by_membership_id)
                    REFERENCES organization_memberships (organization_id, id),
                CONSTRAINT sales_crm_segments_source_fk FOREIGN KEY (organization_id, source_segment_id)
                    REFERENCES sales_crm_segments (organization_id, id),
                CONSTRAINT sales_crm_segments_type_payload CHECK (
                    (segment_type = 'dynamic' AND criteria IS NOT NULL AND source_segment_id IS NULL)
                    OR
                    (segment_type = 'snapshot' AND criteria IS NULL AND source_segment_id IS NOT NULL)
                ),
                CONSTRAINT sales_crm_segments_criteria_object CHECK (criteria IS NULL OR jsonb_typeof(criteria) = 'object')
            )
            SQL);
        DB::statement('CREATE UNIQUE INDEX sales_crm_segments_owner_name_uidx ON sales_crm_segments (organization_id, owner_membership_id, lower(name)) WHERE archived_at IS NULL');
        DB::statement('CREATE INDEX sales_crm_segments_owner_idx ON sales_crm_segments (organization_id, owner_membership_id, updated_at DESC, id)');
        DB::statement('CREATE INDEX sales_crm_segments_type_idx ON sales_crm_segments (organization_id, segment_type, archived_at, id)');

        DB::statement(<<<'SQL'
            CREATE TABLE sales_crm_segment_members (
                id uuid PRIMARY KEY,
                organization_id uuid NOT NULL,
                segment_id uuid NOT NULL,
                sales_lead_id uuid NOT NULL,
                lead_version_at_snapshot integer NOT NULL CHECK (lead_version_at_snapshot > 0),
                position integer NOT NULL CHECK (position BETWEEN 1 AND 50),
                captured_at timestamptz NOT NULL,
                CONSTRAINT sales_crm_segment_members_org_id_unique UNIQUE (organization_id, id),
                CONSTRAINT sales_crm_segment_members_segment_lead_uidx UNIQUE (organization_id, segment_id, sales_lead_id),
                CONSTRAINT sales_crm_segment_members_segment_fk FOREIGN KEY (organization_id, segment_id)
                    REFERENCES sales_crm_segments (organization_id, id),
                CONSTRAINT sales_crm_segment_members_lead_fk FOREIGN KEY (organization_id, sales_lead_id)
                    REFERENCES sales_leads (organization_id, id)
            )
            SQL);
        DB::statement('CREATE INDEX sales_crm_segment_members_order_idx ON sales_crm_segment_members (organization_id, segment_id, position, sales_lead_id)');
        DB::statement('CREATE TRIGGER sales_crm_segment_members_append_only BEFORE UPDATE OR DELETE ON sales_crm_segment_members FOR EACH ROW EXECUTE FUNCTION sales_crm_append_only_guard()');

        DB::statement(<<<'SQL'
            CREATE TABLE sales_lead_tags (
                id uuid PRIMARY KEY,
                organization_id uuid NOT NULL REFERENCES organizations(id),
                label varchar(40) NOT NULL CHECK (length(trim(label)) BETWEEN 1 AND 40),
                normalized_label varchar(40) NOT NULL CHECK (normalized_label = lower(trim(normalized_label)) AND length(normalized_label) BETWEEN 1 AND 40),
                created_by_membership_id uuid NOT NULL,
                archived_at timestamptz,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT sales_lead_tags_org_id_unique UNIQUE (organization_id, id),
                CONSTRAINT sales_lead_tags_creator_fk FOREIGN KEY (organization_id, created_by_membership_id)
                    REFERENCES organization_memberships (organization_id, id)
            )
            SQL);
        DB::statement('CREATE UNIQUE INDEX sales_lead_tags_org_label_uidx ON sales_lead_tags (organization_id, normalized_label) WHERE archived_at IS NULL');
        DB::statement('CREATE INDEX sales_lead_tags_org_active_idx ON sales_lead_tags (organization_id, archived_at, normalized_label)');

        DB::statement(<<<'SQL'
            CREATE TABLE sales_lead_tag_assignments (
                id uuid PRIMARY KEY,
                organization_id uuid NOT NULL,
                sales_lead_id uuid NOT NULL,
                tag_id uuid NOT NULL,
                assigned_by_membership_id uuid NOT NULL,
                created_at timestamptz NOT NULL,
                removed_by_membership_id uuid,
                removed_at timestamptz,
                CONSTRAINT sales_lead_tag_assignments_org_id_unique UNIQUE (organization_id, id),
                CONSTRAINT sales_lead_tag_assignments_lead_fk FOREIGN KEY (organization_id, sales_lead_id)
                    REFERENCES sales_leads (organization_id, id),
                CONSTRAINT sales_lead_tag_assignments_tag_fk FOREIGN KEY (organization_id, tag_id)
                    REFERENCES sales_lead_tags (organization_id, id),
                CONSTRAINT sales_lead_tag_assignments_assigner_fk FOREIGN KEY (organization_id, assigned_by_membership_id)
                    REFERENCES organization_memberships (organization_id, id),
                CONSTRAINT sales_lead_tag_assignments_remover_fk FOREIGN KEY (organization_id, removed_by_membership_id)
                    REFERENCES organization_memberships (organization_id, id),
                CONSTRAINT sales_lead_tag_assignments_removal_pair CHECK (
                    (removed_by_membership_id IS NULL AND removed_at IS NULL)
                    OR (removed_by_membership_id IS NOT NULL AND removed_at IS NOT NULL)
                )
            )
            SQL);
        DB::statement('CREATE UNIQUE INDEX sales_lead_tag_assignments_active_uidx ON sales_lead_tag_assignments (organization_id, sales_lead_id, tag_id) WHERE removed_at IS NULL');
        DB::statement('CREATE INDEX sales_lead_tag_assignments_lead_idx ON sales_lead_tag_assignments (organization_id, sales_lead_id, removed_at, tag_id)');
        DB::statement('CREATE INDEX sales_lead_tag_assignments_tag_idx ON sales_lead_tag_assignments (organization_id, tag_id, removed_at, sales_lead_id)');

        DB::statement(<<<'SQL'
            CREATE TABLE sales_crm_segment_action_batches (
                id uuid PRIMARY KEY,
                organization_id uuid NOT NULL,
                segment_id uuid NOT NULL,
                actor_membership_id uuid NOT NULL,
                action_type varchar(24) NOT NULL CHECK (action_type IN ('assign_owner', 'create_task', 'add_tag', 'remove_tag', 'append_note', 'transition_stage')),
                payload jsonb NOT NULL CHECK (jsonb_typeof(payload) = 'object'),
                lead_ids jsonb NOT NULL CHECK (jsonb_typeof(lead_ids) = 'array' AND jsonb_array_length(lead_ids) BETWEEN 1 AND 50),
                result jsonb NOT NULL CHECK (jsonb_typeof(result) = 'object'),
                idempotency_key uuid NOT NULL,
                request_id varchar(64) NOT NULL,
                executed_at timestamptz NOT NULL,
                CONSTRAINT sales_crm_segment_action_batches_org_id_unique UNIQUE (organization_id, id),
                CONSTRAINT sales_crm_segment_action_batches_idempotency_uidx UNIQUE (organization_id, idempotency_key),
                CONSTRAINT sales_crm_segment_action_batches_segment_fk FOREIGN KEY (organization_id, segment_id)
                    REFERENCES sales_crm_segments (organization_id, id),
                CONSTRAINT sales_crm_segment_action_batches_actor_fk FOREIGN KEY (organization_id, actor_membership_id)
                    REFERENCES organization_memberships (organization_id, id)
            )
            SQL);
        DB::statement('CREATE INDEX sales_crm_segment_action_batches_segment_idx ON sales_crm_segment_action_batches (organization_id, segment_id, executed_at DESC, id)');
        DB::statement('CREATE INDEX sales_crm_segment_action_batches_actor_idx ON sales_crm_segment_action_batches (organization_id, actor_membership_id, executed_at DESC, id)');
        DB::statement('CREATE TRIGGER sales_crm_segment_action_batches_append_only BEFORE UPDATE OR DELETE ON sales_crm_segment_action_batches FOR EACH ROW EXECUTE FUNCTION sales_crm_append_only_guard()');
    }

    public static function validate(): void
    {
        self::assertContext('validate');
        foreach ([
            'sales_crm_segments',
            'sales_crm_segment_members',
            'sales_lead_tags',
            'sales_lead_tag_assignments',
            'sales_crm_segment_action_batches',
        ] as $table) {
            if (! Schema::hasTable($table)) {
                throw new LogicException("Sales CRM segments table {$table} is missing.");
            }
        }
        foreach ([
            'sales_crm_segments_owner_name_uidx',
            'sales_crm_segments_owner_idx',
            'sales_crm_segments_type_idx',
            'sales_crm_segment_members_order_idx',
            'sales_lead_tags_org_label_uidx',
            'sales_lead_tags_org_active_idx',
            'sales_lead_tag_assignments_active_uidx',
            'sales_lead_tag_assignments_lead_idx',
            'sales_lead_tag_assignments_tag_idx',
            'sales_crm_segment_action_batches_idempotency_uidx',
            'sales_crm_segment_action_batches_segment_idx',
            'sales_crm_segment_action_batches_actor_idx',
        ] as $index) {
            if (DB::selectOne('SELECT 1 FROM pg_indexes WHERE schemaname = current_schema() AND indexname = ?', [$index]) === null) {
                throw new LogicException("Sales CRM segments index {$index} is missing.");
            }
        }
        foreach ([
            'sales_crm_segments_type_payload',
            'sales_crm_segments_owner_fk',
            'sales_crm_segments_creator_fk',
            'sales_crm_segments_source_fk',
            'sales_crm_segment_members_segment_fk',
            'sales_crm_segment_members_lead_fk',
            'sales_lead_tags_creator_fk',
            'sales_lead_tag_assignments_lead_fk',
            'sales_lead_tag_assignments_tag_fk',
            'sales_lead_tag_assignments_assigner_fk',
            'sales_lead_tag_assignments_remover_fk',
            'sales_lead_tag_assignments_removal_pair',
            'sales_crm_segment_action_batches_segment_fk',
            'sales_crm_segment_action_batches_actor_fk',
        ] as $constraint) {
            if (DB::selectOne('SELECT 1 FROM pg_constraint WHERE conname = ?', [$constraint]) === null) {
                throw new LogicException("Sales CRM segments constraint {$constraint} is missing.");
            }
        }
        foreach (['sales_crm_segment_members_append_only', 'sales_crm_segment_action_batches_append_only'] as $trigger) {
            if (DB::selectOne('SELECT 1 FROM pg_trigger WHERE tgname = ? AND NOT tgisinternal', [$trigger]) === null) {
                throw new LogicException("Sales CRM segments trigger {$trigger} is missing.");
            }
        }
    }

    private static function assertContext(string $phase): void
    {
        ControlledMigrationContext::assertActive($phase, self::NODE);
        if (DB::connection()->getDriverName() !== 'pgsql' || DB::transactionLevel() < 1
            || ! Schema::hasTable('organizations') || ! Schema::hasTable('organization_memberships')) {
            throw new LogicException('Sales CRM segments migration requires PostgreSQL transaction and tenant identity tables.');
        }
    }
}
