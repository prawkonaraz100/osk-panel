<?php

namespace App\Support\Migrations;

use Illuminate\Support\Facades\DB;
use LogicException;

final class OrganizationExpenseSchema
{
    public static function expand(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            throw new LogicException('Organization expenses require PostgreSQL.');
        }

        DB::statement(<<<'SQL'
            CREATE TABLE organization_expenses (
                id uuid PRIMARY KEY,
                organization_id uuid NOT NULL REFERENCES organizations(id),
                category varchar(32) NOT NULL CHECK (category IN ('fuel', 'vehicle_service', 'payroll', 'leasing', 'insurance', 'rent', 'marketing', 'other')),
                description varchar(255) NOT NULL CHECK (length(trim(description)) > 0),
                amount_minor bigint NOT NULL CHECK (amount_minor BETWEEN 1 AND 2147483647),
                currency char(3) NOT NULL DEFAULT 'PLN' CHECK (currency = 'PLN'),
                incurred_on date NOT NULL,
                created_by_user_id uuid NOT NULL REFERENCES users(id),
                created_at timestamptz NOT NULL,
                cancelled_at timestamptz,
                cancelled_by_user_id uuid REFERENCES users(id),
                cancellation_reason varchar(255),
                CONSTRAINT organization_expenses_cancellation_complete CHECK (
                    (cancelled_at IS NULL AND cancelled_by_user_id IS NULL AND cancellation_reason IS NULL)
                    OR (cancelled_at IS NOT NULL AND cancelled_by_user_id IS NOT NULL
                        AND cancellation_reason IS NOT NULL AND length(trim(cancellation_reason)) > 0
                        AND cancelled_at >= created_at)
                )
            )
            SQL);
        DB::statement('CREATE INDEX organization_expenses_org_date_idx ON organization_expenses (organization_id, incurred_on, id) WHERE cancelled_at IS NULL');
        DB::statement(<<<'SQL'
            CREATE FUNCTION organization_expenses_preserve_history() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Expense history cannot be deleted' USING ERRCODE = '23514';
                END IF;
                IF OLD.cancelled_at IS NOT NULL OR NEW.cancelled_at IS NULL
                    OR (to_jsonb(NEW) - ARRAY['cancelled_at', 'cancelled_by_user_id', 'cancellation_reason'])
                    IS DISTINCT FROM
                    (to_jsonb(OLD) - ARRAY['cancelled_at', 'cancelled_by_user_id', 'cancellation_reason']) THEN
                    RAISE EXCEPTION 'Expense history is immutable except for first cancellation' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$
            SQL);
        DB::statement('CREATE TRIGGER organization_expenses_preserve_history_trigger BEFORE UPDATE OR DELETE ON organization_expenses FOR EACH ROW EXECUTE FUNCTION organization_expenses_preserve_history()');
    }
}
