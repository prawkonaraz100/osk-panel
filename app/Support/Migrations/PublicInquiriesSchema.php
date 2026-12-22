<?php

namespace App\Support\Migrations;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

final class PublicInquiriesSchema
{
    private const NODE = 'S5CRM-TBL-PUBLIC-INQUIRIES';

    public static function preflight(): void
    {
        ControlledMigrationContext::assertActive('preflight', self::NODE);
        if (DB::connection()->getDriverName() !== 'pgsql' || DB::transactionLevel() < 1) {
            throw new LogicException('Public inquiries migration requires a PostgreSQL transaction.');
        }
        foreach (['organizations', 'organization_memberships', 'sales_leads'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new LogicException("Public inquiries prerequisite {$table} is missing.");
            }
        }
        foreach (['public_inquiry_access', 'public_inquiries', 'public_inquiry_events'] as $table) {
            if (Schema::hasTable($table)) {
                throw new LogicException("Public inquiries table {$table} already exists before controlled expansion.");
            }
        }
    }

    public static function expand(): void
    {
        ControlledMigrationContext::assertActive('expand', self::NODE);
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS organization_memberships_org_id_public_inquiries_uidx ON organization_memberships (organization_id,id)');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS sales_leads_org_id_public_inquiries_uidx ON sales_leads (organization_id,id)');
        DB::statement(<<<'SQL'
CREATE TABLE public_inquiry_access (
 organization_id uuid PRIMARY KEY REFERENCES organizations(id),
 token_hash char(64) UNIQUE,
 enabled boolean NOT NULL DEFAULT false,
 created_by_membership_id uuid NOT NULL,
 created_at timestamptz NOT NULL,
 updated_at timestamptz NOT NULL,
 CONSTRAINT public_inquiry_access_creator_fk FOREIGN KEY (organization_id,created_by_membership_id)
   REFERENCES organization_memberships(organization_id,id)
)
SQL);
        DB::statement(<<<'SQL'
CREATE TABLE public_inquiries (
 id uuid PRIMARY KEY,
 organization_id uuid NOT NULL REFERENCES organizations(id),
 first_name varchar(80) NOT NULL CHECK (length(trim(first_name)) > 0),
 last_name varchar(80) NOT NULL CHECK (length(trim(last_name)) > 0),
 phone_display varchar(40),
 phone_normalized varchar(40),
 email_display varchar(254),
 email_normalized varchar(254),
 message varchar(2000),
 consent_at timestamptz NOT NULL,
 payload_hash char(64) NOT NULL,
 idempotency_key varchar(128) NOT NULL,
 status varchar(16) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','accepted','rejected')),
 received_at timestamptz NOT NULL,
 reviewed_at timestamptz,
 reviewed_by_membership_id uuid,
 rejection_reason varchar(200),
 converted_lead_id uuid,
 CONSTRAINT public_inquiries_org_id_unique UNIQUE (organization_id,id),
 CONSTRAINT public_inquiries_idempotency_unique UNIQUE (organization_id,idempotency_key),
 CONSTRAINT public_inquiries_contact_required CHECK (
   (phone_display IS NOT NULL AND length(trim(phone_display)) > 0)
   OR (email_display IS NOT NULL AND length(trim(email_display)) > 0)
 ),
 CONSTRAINT public_inquiries_phone_pair CHECK (
   (phone_display IS NULL AND phone_normalized IS NULL)
   OR (phone_display IS NOT NULL AND phone_normalized IS NOT NULL AND length(trim(phone_normalized)) > 0)
 ),
 CONSTRAINT public_inquiries_email_pair CHECK (
   (email_display IS NULL AND email_normalized IS NULL)
   OR (email_display IS NOT NULL AND email_normalized IS NOT NULL AND length(trim(email_normalized)) > 0)
 ),
 CONSTRAINT public_inquiries_reviewer_fk FOREIGN KEY (organization_id,reviewed_by_membership_id)
   REFERENCES organization_memberships(organization_id,id),
 CONSTRAINT public_inquiries_lead_fk FOREIGN KEY (organization_id,converted_lead_id)
   REFERENCES sales_leads(organization_id,id),
 CONSTRAINT public_inquiries_review_state CHECK (
   (status='pending' AND reviewed_at IS NULL AND reviewed_by_membership_id IS NULL AND rejection_reason IS NULL AND converted_lead_id IS NULL)
   OR (status='accepted' AND reviewed_at IS NOT NULL AND reviewed_by_membership_id IS NOT NULL AND rejection_reason IS NULL AND converted_lead_id IS NOT NULL)
   OR (status='rejected' AND reviewed_at IS NOT NULL AND reviewed_by_membership_id IS NOT NULL AND rejection_reason IS NOT NULL AND length(trim(rejection_reason)) > 0 AND converted_lead_id IS NULL)
 )
)
SQL);
        DB::statement('CREATE INDEX public_inquiries_queue_idx ON public_inquiries (organization_id,status,received_at DESC,id)');
        DB::statement(<<<'SQL'
CREATE TABLE public_inquiry_events (
 id uuid PRIMARY KEY,
 organization_id uuid NOT NULL REFERENCES organizations(id),
 public_inquiry_id uuid NOT NULL,
 event_type varchar(16) NOT NULL CHECK (event_type IN ('submitted','accepted','rejected')),
 actor_membership_id uuid,
 request_id varchar(128) NOT NULL,
 occurred_at timestamptz NOT NULL,
 CONSTRAINT public_inquiry_events_inquiry_fk FOREIGN KEY (organization_id,public_inquiry_id)
   REFERENCES public_inquiries(organization_id,id),
 CONSTRAINT public_inquiry_events_actor_fk FOREIGN KEY (organization_id,actor_membership_id)
   REFERENCES organization_memberships(organization_id,id),
 CONSTRAINT public_inquiry_events_actor_state CHECK (
   (event_type='submitted' AND actor_membership_id IS NULL)
   OR (event_type IN ('accepted','rejected') AND actor_membership_id IS NOT NULL)
 )
)
SQL);
        DB::statement(<<<'SQL'
CREATE FUNCTION public_inquiry_events_immutable() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 RAISE EXCEPTION 'Public inquiry events are append-only';
END;
$$
SQL);
        DB::statement('CREATE TRIGGER public_inquiry_events_immutable_trigger BEFORE UPDATE OR DELETE ON public_inquiry_events FOR EACH ROW EXECUTE FUNCTION public_inquiry_events_immutable()');
    }

    public static function validate(): void
    {
        ControlledMigrationContext::assertActive('validate', self::NODE);
        foreach (['public_inquiry_access', 'public_inquiries', 'public_inquiry_events'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new LogicException("Public inquiries table {$table} is missing.");
            }
        }
        foreach (['token_hash', 'enabled', 'created_by_membership_id'] as $column) {
            if (! Schema::hasColumn('public_inquiry_access', $column)) {
                throw new LogicException("Public inquiry access column {$column} is missing.");
            }
        }
        foreach (['first_name', 'last_name', 'consent_at', 'payload_hash', 'idempotency_key', 'status', 'reviewed_by_membership_id', 'converted_lead_id'] as $column) {
            if (! Schema::hasColumn('public_inquiries', $column)) {
                throw new LogicException("Public inquiry column {$column} is missing.");
            }
        }
        $trigger = DB::table('pg_trigger')->where('tgname', 'public_inquiry_events_immutable_trigger')->exists();
        if (! $trigger) {
            throw new LogicException('Public inquiry append-only event trigger is missing.');
        }
    }
}
