<?php

namespace App\Support\Migrations;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

final class CrmRecordNotesSchema
{
    private const NODE = 'S5CRM-TBL-RECORD-NOTES';

    public static function preflight(): void
    {
        ControlledMigrationContext::assertActive('preflight', self::NODE);
        if (DB::connection()->getDriverName() !== 'pgsql' || DB::transactionLevel() < 1) {
            throw new LogicException('CRM notes migration requires PostgreSQL transaction.');
        }
        foreach (['sales_leads', 'students', 'course_enrollments', 'file_assets', 'organizations', 'organization_memberships'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new LogicException("CRM notes prerequisite {$table} is missing.");
            }
        }
        foreach (['crm_record_notes', 'crm_record_note_events', 'crm_record_attachments', 'crm_record_attachment_events'] as $table) {
            if (Schema::hasTable($table)) {
                throw new LogicException("CRM notes table {$table} already exists before controlled expansion.");
            }
        }
    }

    public static function expand(): void
    {
        ControlledMigrationContext::assertActive('expand', self::NODE);
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS organization_memberships_org_id_crm_notes_uidx ON organization_memberships (organization_id,id)');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS file_assets_org_id_crm_attach_uidx ON file_assets (organization_id,id)');
        DB::statement(<<<'SQL'
CREATE TABLE crm_record_notes (
 id uuid PRIMARY KEY,
 organization_id uuid NOT NULL REFERENCES organizations(id),
 entity_type varchar(32) NOT NULL CHECK (entity_type IN ('sales_lead','student','course_enrollment')),
 record_id uuid NOT NULL,
 body text NOT NULL CHECK (length(trim(body)) BETWEEN 1 AND 5000),
 created_by_membership_id uuid NOT NULL,
 created_at timestamptz NOT NULL,
 redacted_at timestamptz NULL,
 redacted_by_membership_id uuid NULL,
 redaction_reason varchar(200) NULL,
 CONSTRAINT crm_record_notes_org_id_unique UNIQUE (organization_id,id),
 CONSTRAINT crm_record_notes_creator_fk FOREIGN KEY (organization_id,created_by_membership_id) REFERENCES organization_memberships(organization_id,id),
 CONSTRAINT crm_record_notes_redactor_fk FOREIGN KEY (organization_id,redacted_by_membership_id) REFERENCES organization_memberships(organization_id,id),
 CONSTRAINT crm_record_notes_redaction CHECK (
  (redacted_at IS NULL AND redacted_by_membership_id IS NULL AND redaction_reason IS NULL)
  OR (redacted_at IS NOT NULL AND redacted_by_membership_id IS NOT NULL AND redaction_reason IS NOT NULL AND body='[Treść zanonimizowana]')
 )
)
SQL);
        DB::statement('CREATE INDEX crm_record_notes_parent_idx ON crm_record_notes (organization_id,entity_type,record_id,created_at,id)');
        DB::statement(<<<'SQL'
CREATE TABLE crm_record_note_events (
 id uuid PRIMARY KEY, organization_id uuid NOT NULL REFERENCES organizations(id),
 note_id uuid NOT NULL, event_type varchar(16) NOT NULL CHECK (event_type IN ('created','redacted')),
 actor_membership_id uuid NOT NULL, request_id varchar(128) NOT NULL, occurred_at timestamptz NOT NULL,
 CONSTRAINT crm_record_note_events_note_fk FOREIGN KEY (organization_id,note_id) REFERENCES crm_record_notes(organization_id,id),
 CONSTRAINT crm_record_note_events_actor_fk FOREIGN KEY (organization_id,actor_membership_id) REFERENCES organization_memberships(organization_id,id)
)
SQL);
        DB::statement(<<<'SQL'
CREATE TABLE crm_record_attachments (
 id uuid PRIMARY KEY, organization_id uuid NOT NULL REFERENCES organizations(id),
 entity_type varchar(32) NOT NULL CHECK (entity_type IN ('sales_lead','student','course_enrollment')),
 record_id uuid NOT NULL, file_asset_id uuid NOT NULL UNIQUE,
 created_by_membership_id uuid NOT NULL, created_at timestamptz NOT NULL,
 deleted_at timestamptz NULL, deleted_by_membership_id uuid NULL,
 CONSTRAINT crm_record_attachments_org_id_unique UNIQUE (organization_id,id),
 CONSTRAINT crm_record_attachments_asset_tenant_fk FOREIGN KEY (organization_id,file_asset_id) REFERENCES file_assets(organization_id,id),
 CONSTRAINT crm_record_attachments_creator_fk FOREIGN KEY (organization_id,created_by_membership_id) REFERENCES organization_memberships(organization_id,id),
 CONSTRAINT crm_record_attachments_deleter_fk FOREIGN KEY (organization_id,deleted_by_membership_id) REFERENCES organization_memberships(organization_id,id)
)
SQL);
        DB::statement('CREATE INDEX crm_record_attachments_parent_idx ON crm_record_attachments (organization_id,entity_type,record_id,created_at,id) WHERE deleted_at IS NULL');
        DB::statement(<<<'SQL'
CREATE TABLE crm_record_attachment_events (
 id uuid PRIMARY KEY, organization_id uuid NOT NULL REFERENCES organizations(id),
 attachment_id uuid NOT NULL, event_type varchar(16) NOT NULL CHECK (event_type IN ('created','deleted')),
 actor_membership_id uuid NOT NULL, request_id varchar(128) NOT NULL, occurred_at timestamptz NOT NULL,
 CONSTRAINT crm_record_attachment_events_attachment_fk FOREIGN KEY (organization_id,attachment_id) REFERENCES crm_record_attachments(organization_id,id),
 CONSTRAINT crm_record_attachment_events_actor_fk FOREIGN KEY (organization_id,actor_membership_id) REFERENCES organization_memberships(organization_id,id)
)
SQL);
        DB::statement(<<<'SQL'
CREATE FUNCTION crm_record_notes_redaction_only() RETURNS trigger LANGUAGE plpgsql AS $
BEGIN
 IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'CRM record notes cannot be deleted'; END IF;
 IF OLD.redacted_at IS NOT NULL OR NEW.redacted_at IS NULL
   OR NEW.body <> '[Treść zanonimizowana]'
   OR NEW.redacted_by_membership_id IS NULL OR NEW.redaction_reason IS NULL
   OR NEW.id <> OLD.id OR NEW.organization_id <> OLD.organization_id
   OR NEW.entity_type <> OLD.entity_type OR NEW.record_id <> OLD.record_id
   OR NEW.created_by_membership_id <> OLD.created_by_membership_id
   OR NEW.created_at <> OLD.created_at THEN
   RAISE EXCEPTION 'CRM record notes are append-only; only one redaction transition is allowed';
 END IF;
 RETURN NEW;
END; $;
SQL);
        DB::statement('CREATE TRIGGER crm_record_notes_redaction_only BEFORE UPDATE OR DELETE ON crm_record_notes FOR EACH ROW EXECUTE FUNCTION crm_record_notes_redaction_only()');
        DB::statement(<<<'SQL'
CREATE FUNCTION crm_record_attachments_immutable_parent() RETURNS trigger LANGUAGE plpgsql AS $
BEGIN
 IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'CRM record attachments cannot be deleted from metadata'; END IF;
 IF NEW.id <> OLD.id OR NEW.organization_id <> OLD.organization_id OR NEW.entity_type <> OLD.entity_type
   OR NEW.record_id <> OLD.record_id OR NEW.file_asset_id <> OLD.file_asset_id
   OR NEW.created_by_membership_id <> OLD.created_by_membership_id OR NEW.created_at <> OLD.created_at
   OR OLD.deleted_at IS NOT NULL OR NEW.deleted_at IS NULL OR NEW.deleted_by_membership_id IS NULL THEN
   RAISE EXCEPTION 'CRM attachment parent metadata is immutable; only one audited delete transition is allowed';
 END IF;
 RETURN NEW;
END; $;
SQL);
        DB::statement('CREATE TRIGGER crm_record_attachments_immutable_parent BEFORE UPDATE OR DELETE ON crm_record_attachments FOR EACH ROW EXECUTE FUNCTION crm_record_attachments_immutable_parent()');
        DB::statement("CREATE FUNCTION crm_record_note_events_immutable() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RAISE EXCEPTION ''CRM record note events are append-only''; END;'");
        DB::statement('CREATE TRIGGER crm_record_note_events_append_only BEFORE UPDATE OR DELETE ON crm_record_note_events FOR EACH ROW EXECUTE FUNCTION crm_record_note_events_immutable()');
        DB::statement("CREATE FUNCTION crm_record_attachment_events_immutable() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RAISE EXCEPTION ''CRM record attachment events are append-only''; END;'");
        DB::statement('CREATE TRIGGER crm_record_attachment_events_append_only BEFORE UPDATE OR DELETE ON crm_record_attachment_events FOR EACH ROW EXECUTE FUNCTION crm_record_attachment_events_immutable()');
    }

    public static function validate(): void
    {
        ControlledMigrationContext::assertActive('validate', self::NODE);
        foreach (['crm_record_notes', 'crm_record_note_events', 'crm_record_attachments', 'crm_record_attachment_events'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new LogicException("CRM notes postcondition failed: {$table}.");
            }
        }
        foreach (['crm_record_notes_parent_idx', 'crm_record_attachments_parent_idx', 'file_assets_org_id_crm_attach_uidx'] as $index) {
            if (DB::selectOne('SELECT 1 FROM pg_indexes WHERE indexname = ?', [$index]) === null) {
                throw new LogicException("CRM notes index {$index} missing.");
            }
        }
        foreach (['crm_record_notes_redaction_only', 'crm_record_note_events_append_only', 'crm_record_attachments_immutable_parent', 'crm_record_attachment_events_append_only'] as $trigger) {
            if (DB::selectOne('SELECT 1 FROM pg_trigger WHERE tgname = ? AND NOT tgisinternal', [$trigger]) === null) {
                throw new LogicException("CRM notes immutable trigger {$trigger} missing.");
            }
        }
    }
}
