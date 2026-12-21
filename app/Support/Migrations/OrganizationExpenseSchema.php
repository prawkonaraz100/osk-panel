<?php

namespace App\Support\Migrations;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

final class OrganizationExpenseSchema
{
    private const NODE = 'S5EXP-TBL-ORGANIZATION-EXPENSES';

    public static function preflight(): void
    {
        self::assertContext('preflight');
        if (Schema::hasTable('organization_expenses')) {
            throw new LogicException('Expense table already exists before migration.');
        }
    }

    public static function validate(): void
    {
        self::assertContext('validate');
        DB::statement('LOCK TABLE organization_expenses IN ACCESS EXCLUSIVE MODE');
        if (DB::selectOne("SELECT 1 FROM pg_trigger WHERE tgrelid = 'organization_expenses'::regclass AND tgname = 'organization_expenses_preserve_history_trigger' AND tgenabled = 'O'") === null
            || DB::selectOne("SELECT 1 FROM pg_constraint WHERE conrelid = 'organization_expenses'::regclass AND conname = 'organization_expenses_cancellation_complete' AND convalidated") === null) {
            throw new LogicException('Expense history protection is missing.');
        }
    }

    private static function assertContext(string $phase): void
    {
        ControlledMigrationContext::assertActive($phase, self::NODE);
        if (DB::connection()->getDriverName() !== 'pgsql' || DB::transactionLevel() < 1
            || ! Schema::hasTable('organizations') || ! Schema::hasTable('users')) {
            throw new LogicException('Expense migration requires PostgreSQL transaction and identity tables.');
        }
    }

    public static function expand(): void
    {
        self::assertContext('expand');

        DB::statement(<<<'SQL'
            CREATE TABLE organization_expenses (
                id uuid PRIMARY KEY,
                organization_id uuid NOT NULL REFERENCES organizations(id),
                course_enrollment_id uuid REFERENCES course_enrollments(id),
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
        DB::statement('CREATE INDEX organization_expenses_org_date_idx ON organization_expenses (organization_id, incurred_on, id) WHERE cancelled_at IS NULL;
        DB::statement('CREATE INDEX organization_expenses_course_idx ON organization_expenses (organization_id, course_enrollment_id, incurred_on) WHERE cancelled_at IS NULL AND course_enrollment_id IS NOT NULL');');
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
