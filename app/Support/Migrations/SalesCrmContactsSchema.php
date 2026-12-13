<?php

namespace App\Support\Migrations;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

final class SalesCrmContactsSchema
{
    private const NODE = 'S5CRM-TBL-SALES-CONTACTS';

    public static function preflight(): void
    {
        self::assertContext('preflight');
        if (! Schema::hasTable('sales_leads') || Schema::hasTable('sales_lead_contacts')) {
            throw new LogicException('Expected CRM leads without contact history.');
        }
    }

    public static function expand(): void
    {
        self::assertContext('expand');
        DB::statement(<<<'SQL'
            CREATE TABLE sales_lead_contacts (
                id uuid PRIMARY KEY,
                organization_id uuid NOT NULL,
                sales_lead_id uuid NOT NULL,
                actor_membership_id uuid NOT NULL,
                occurred_at timestamptz NOT NULL,
                channel text NOT NULL CHECK (channel IN ('phone','email','sms','office','other')),
                direction text NOT NULL CHECK (direction IN ('inbound','outbound')),
                outcome text NOT NULL CHECK (outcome IN ('reached','no_answer','message_left','declined','attempted')),
                follow_up_at timestamptz,
                corrects_id uuid,
                correction_reason text CHECK (correction_reason IN ('time','classification','follow_up','multiple')),
                recorded_at timestamptz NOT NULL,
                UNIQUE (organization_id, sales_lead_id, id),
                UNIQUE (corrects_id),
                CHECK ((corrects_id IS NULL) = (correction_reason IS NULL)),
                CHECK (corrects_id IS DISTINCT FROM id),
                CHECK (follow_up_at IS NULL OR follow_up_at > occurred_at),
                FOREIGN KEY (organization_id, sales_lead_id) REFERENCES sales_leads (organization_id, id),
                FOREIGN KEY (organization_id, actor_membership_id) REFERENCES organization_memberships (organization_id, id),
                FOREIGN KEY (organization_id, sales_lead_id, corrects_id)
                    REFERENCES sales_lead_contacts (organization_id, sales_lead_id, id)
            )
            SQL);
        DB::statement('CREATE INDEX sales_contact_history_idx ON sales_lead_contacts (organization_id, sales_lead_id, recorded_at DESC, id DESC)');
        DB::statement('CREATE TRIGGER sales_contacts_append_only BEFORE UPDATE OR DELETE ON sales_lead_contacts FOR EACH ROW EXECUTE FUNCTION sales_crm_append_only_guard()');
    }

    public static function validate(): void
    {
        self::assertContext('validate');
        if (! Schema::hasColumns('sales_lead_contacts', ['organization_id', 'sales_lead_id', 'actor_membership_id', 'corrects_id', 'outcome', 'follow_up_at'])
            || DB::selectOne("SELECT 1 FROM pg_trigger WHERE tgrelid = 'sales_lead_contacts'::regclass AND tgname = 'sales_contacts_append_only' AND tgenabled = 'O'") === null) {
            throw new LogicException('Incomplete CRM contact history schema.');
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
