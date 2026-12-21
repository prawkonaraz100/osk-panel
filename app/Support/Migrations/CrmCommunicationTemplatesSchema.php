<?php

namespace App\Support\Migrations;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

final class CrmCommunicationTemplatesSchema
{
    private const NODE = 'S5CRM-TBL-COMMUNICATION-TEMPLATES';

    public static function preflight(): void
    {
        ControlledMigrationContext::assertActive('preflight', self::NODE);
        if (DB::connection()->getDriverName() !== 'pgsql' || DB::transactionLevel() < 1) {
            throw new LogicException('CRM communication templates require a PostgreSQL transaction.');
        }
        foreach (['organizations', 'organization_memberships', 'organization_feature_access', 'sales_leads'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new LogicException("CRM communication templates prerequisite {$table} is missing.");
            }
        }
        foreach (['crm_communication_templates', 'crm_communication_template_events'] as $table) {
            if (Schema::hasTable($table)) {
                throw new LogicException("CRM communication templates table {$table} already exists.");
            }
        }
    }

    public static function expand(): void
    {
        ControlledMigrationContext::assertActive('expand', self::NODE);
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS organization_memberships_org_id_crm_templates_uidx ON organization_memberships (organization_id,id)');
        DB::statement(<<<'SQL'
CREATE TABLE crm_communication_templates (
 id uuid PRIMARY KEY,
 organization_id uuid NOT NULL REFERENCES organizations(id),
 name varchar(120) NOT NULL,
 channel varchar(16) NOT NULL CHECK (channel IN ('email','sms','phone','other')),
 subject varchar(200) NULL,
 body text NOT NULL CHECK (length(trim(body)) BETWEEN 1 AND 10000),
 placeholders jsonb NOT NULL DEFAULT '[]'::jsonb,
 version integer NOT NULL DEFAULT 1 CHECK (version > 0),
 created_by_membership_id uuid NOT NULL,
 updated_by_membership_id uuid NOT NULL,
 created_at timestamptz NOT NULL,
 updated_at timestamptz NOT NULL,
 archived_at timestamptz NULL,
 archived_by_membership_id uuid NULL,
 CONSTRAINT crm_communication_templates_org_id_unique UNIQUE (organization_id,id),
 CONSTRAINT crm_communication_templates_creator_fk FOREIGN KEY (organization_id,created_by_membership_id) REFERENCES organization_memberships(organization_id,id),
 CONSTRAINT crm_communication_templates_updater_fk FOREIGN KEY (organization_id,updated_by_membership_id) REFERENCES organization_memberships(organization_id,id),
 CONSTRAINT crm_communication_templates_archiver_fk FOREIGN KEY (organization_id,archived_by_membership_id) REFERENCES organization_memberships(organization_id,id),
 CONSTRAINT crm_communication_templates_subject_check CHECK ((channel='email') OR subject IS NULL)
)
SQL);
        DB::statement('CREATE UNIQUE INDEX crm_communication_templates_active_name_uidx ON crm_communication_templates (organization_id,lower(name)) WHERE archived_at IS NULL');
        DB::statement('CREATE INDEX crm_communication_templates_org_updated_idx ON crm_communication_templates (organization_id,updated_at DESC,id)');
        DB::statement(<<<'SQL'
CREATE TABLE crm_communication_template_events (
 id uuid PRIMARY KEY,
 organization_id uuid NOT NULL REFERENCES organizations(id),
 template_id uuid NOT NULL,
 event_type varchar(16) NOT NULL CHECK (event_type IN ('created','updated','archived')),
 actor_membership_id uuid NOT NULL,
 template_version integer NOT NULL CHECK (template_version > 0),
 changed_fields jsonb NOT NULL,
 occurred_at timestamptz NOT NULL,
 CONSTRAINT crm_communication_template_events_template_fk FOREIGN KEY (organization_id,template_id) REFERENCES crm_communication_templates(organization_id,id),
 CONSTRAINT crm_communication_template_events_actor_fk FOREIGN KEY (organization_id,actor_membership_id) REFERENCES organization_memberships(organization_id,id)
)
SQL);
        DB::statement('CREATE INDEX crm_communication_template_events_history_idx ON crm_communication_template_events (organization_id,template_id,occurred_at,id)');
        DB::statement("CREATE FUNCTION crm_communication_template_events_immutable() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RAISE EXCEPTION ''CRM communication template events are append-only''; END;'");
        DB::statement('CREATE TRIGGER crm_communication_template_events_append_only BEFORE UPDATE OR DELETE ON crm_communication_template_events FOR EACH ROW EXECUTE FUNCTION crm_communication_template_events_immutable()');
    }

    public static function validate(): void
    {
        ControlledMigrationContext::assertActive('validate', self::NODE);
        foreach (['crm_communication_templates', 'crm_communication_template_events'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new LogicException("CRM communication templates postcondition failed: {$table}.");
            }
        }
        foreach (['crm_communication_templates_active_name_uidx', 'crm_communication_templates_org_updated_idx', 'crm_communication_template_events_history_idx'] as $index) {
            if (DB::selectOne('SELECT 1 FROM pg_indexes WHERE indexname = ?', [$index]) === null) {
                throw new LogicException("CRM communication templates index {$index} missing.");
            }
        }
        if (DB::selectOne("SELECT 1 FROM pg_trigger WHERE tgname='crm_communication_template_events_append_only' AND NOT tgisinternal") === null) {
            throw new LogicException('CRM communication template immutable event trigger missing.');
        }
    }
}
