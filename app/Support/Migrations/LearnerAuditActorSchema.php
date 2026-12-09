<?php

namespace App\Support\Migrations;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

final class LearnerAuditActorSchema
{
    private const NODE = 'S5BOOK-CON-LEARNER-AUDIT-ACTOR';

    public static function validate(): void
    {
        ControlledMigrationContext::assertActive('validate', self::NODE);

        if (DB::connection()->getDriverName() !== 'pgsql' || DB::transactionLevel() < 1) {
            throw new LogicException('Learner audit validation requires a PostgreSQL transaction.');
        }

        DB::statement('LOCK TABLE student_learning_accounts, audit_logs IN ACCESS EXCLUSIVE MODE');

        $constraints = DB::selectOne(<<<'SQL'
SELECT COUNT(*) AS verified
FROM pg_constraint
WHERE convalidated
AND (
    (conrelid = 'audit_logs'::regclass
        AND conname = 'audit_scope_actor_entity_learner_v1' AND contype = 'c')
    OR (conrelid = 'audit_logs'::regclass
        AND conname = 'learner_audit_account_identity_fk' AND contype = 'f'
        AND confrelid = 'student_learning_accounts'::regclass
        AND confupdtype = 'r' AND confdeltype = 'r')
    OR (conrelid = 'student_learning_accounts'::regclass
        AND conname = 'learner_audit_account_identity_key' AND contype = 'u')
)
SQL);
        if ($constraints === null || (int) $constraints->verified !== 3
            || ! Schema::hasColumn('audit_logs', 'actor_learner_account_id')
            || DB::table('pg_constraint')->whereRaw("conrelid = 'audit_logs'::regclass")
                ->where('conname', 'audit_scope_actor_entity_closed')->exists()) {
            throw new LogicException('Learner audit schema validation failed.');
        }

        DB::statement(<<<'SQL'
ALTER TABLE audit_logs ADD CONSTRAINT learner_audit_current_probe CHECK (
    audit_policy_version >= 1
    AND audit_scope IN ('organization', 'platform_global')
    AND entity_reference_mode IN ('none', 'tenant_relational', 'global_relational', 'snapshot_only')
    AND (
        (audit_scope = 'organization' AND organization_id IS NOT NULL)
        OR (audit_scope = 'platform_global' AND organization_id IS NULL)
    )
    AND (
        (actor_kind = 'organization_membership' AND audit_scope = 'organization'
            AND actor_organization_membership_id IS NOT NULL AND actor_user_id IS NOT NULL
            AND actor_learner_account_id IS NULL)
        OR (actor_kind = 'global_user' AND audit_scope = 'platform_global'
            AND actor_organization_membership_id IS NULL AND actor_user_id IS NOT NULL
            AND actor_learner_account_id IS NULL)
        OR (actor_kind = 'system' AND actor_organization_membership_id IS NULL
            AND actor_user_id IS NULL AND actor_learner_account_id IS NULL)
        OR (actor_kind = 'learner' AND audit_scope = 'organization'
            AND actor_organization_membership_id IS NULL AND actor_user_id IS NOT NULL
            AND actor_learner_account_id IS NOT NULL)
    )
) NOT VALID
SQL);
        $exact = DB::selectOne(<<<'SQL'
SELECT CASE WHEN
    pg_get_expr(actual.conbin, actual.conrelid) = pg_get_expr(probe.conbin, probe.conrelid)
    AND fk.conkey = ARRAY[
        (SELECT attnum FROM pg_attribute WHERE attrelid = fk.conrelid AND attname = 'organization_id'),
        (SELECT attnum FROM pg_attribute WHERE attrelid = fk.conrelid AND attname = 'actor_learner_account_id'),
        (SELECT attnum FROM pg_attribute WHERE attrelid = fk.conrelid AND attname = 'actor_user_id')
    ]::smallint[]
    AND fk.confkey = ARRAY[
        (SELECT attnum FROM pg_attribute WHERE attrelid = fk.confrelid AND attname = 'organization_id'),
        (SELECT attnum FROM pg_attribute WHERE attrelid = fk.confrelid AND attname = 'id'),
        (SELECT attnum FROM pg_attribute WHERE attrelid = fk.confrelid AND attname = 'user_id')
    ]::smallint[]
    AND candidate.conkey = fk.confkey
    AND NOT fk.condeferrable AND NOT candidate.condeferrable
    AND fk.confmatchtype = 's'
    THEN 1 ELSE 0 END AS exact_match
FROM pg_constraint actual
JOIN pg_constraint probe ON probe.conrelid = actual.conrelid
JOIN pg_constraint fk ON fk.conrelid = actual.conrelid
JOIN pg_constraint candidate ON candidate.conrelid = fk.confrelid
WHERE actual.conrelid = 'audit_logs'::regclass
AND actual.conname = 'audit_scope_actor_entity_learner_v1'
AND probe.conname = 'learner_audit_current_probe'
AND fk.conname = 'learner_audit_account_identity_fk'
AND candidate.conname = 'learner_audit_account_identity_key'
SQL);
        if ($exact === null || (int) $exact->exact_match !== 1) {
            throw new LogicException('Learner audit constraint definitions do not match the expected contract.');
        }
        DB::statement('ALTER TABLE audit_logs DROP CONSTRAINT learner_audit_current_probe');
    }

    public static function expand(): void
    {
        ControlledMigrationContext::assertActive('expand', self::NODE);

        if (DB::connection()->getDriverName() !== 'pgsql' || DB::transactionLevel() < 1) {
            throw new LogicException('Learner audit expansion requires a PostgreSQL transaction.');
        }

        DB::statement('LOCK TABLE student_learning_accounts, audit_logs IN ACCESS EXCLUSIVE MODE');

        if (Schema::hasColumn('audit_logs', 'actor_learner_account_id')) {
            throw new LogicException('Unexpected existing learner audit column; manual review required.');
        }

        self::assertLegacyMatrix();

        DB::statement('ALTER TABLE student_learning_accounts ADD CONSTRAINT learner_audit_account_identity_key UNIQUE (organization_id, id, user_id)');
        DB::statement('ALTER TABLE audit_logs ADD COLUMN actor_learner_account_id uuid NULL');
        DB::statement(<<<'SQL'
ALTER TABLE audit_logs ADD CONSTRAINT learner_audit_account_identity_fk
FOREIGN KEY (organization_id, actor_learner_account_id, actor_user_id)
REFERENCES student_learning_accounts (organization_id, id, user_id)
ON UPDATE RESTRICT ON DELETE RESTRICT
SQL);

        DB::statement(<<<'SQL'
ALTER TABLE audit_logs ADD CONSTRAINT audit_scope_actor_entity_learner_v1 CHECK (
    audit_policy_version >= 1
    AND audit_scope IN ('organization', 'platform_global')
    AND entity_reference_mode IN ('none', 'tenant_relational', 'global_relational', 'snapshot_only')
    AND (
        (audit_scope = 'organization' AND organization_id IS NOT NULL)
        OR (audit_scope = 'platform_global' AND organization_id IS NULL)
    )
    AND (
        (actor_kind = 'organization_membership' AND audit_scope = 'organization'
            AND actor_organization_membership_id IS NOT NULL AND actor_user_id IS NOT NULL
            AND actor_learner_account_id IS NULL)
        OR (actor_kind = 'global_user' AND audit_scope = 'platform_global'
            AND actor_organization_membership_id IS NULL AND actor_user_id IS NOT NULL
            AND actor_learner_account_id IS NULL)
        OR (actor_kind = 'system' AND actor_organization_membership_id IS NULL
            AND actor_user_id IS NULL AND actor_learner_account_id IS NULL)
        OR (actor_kind = 'learner' AND audit_scope = 'organization'
            AND actor_organization_membership_id IS NULL AND actor_user_id IS NOT NULL
            AND actor_learner_account_id IS NOT NULL)
    )
)
SQL);
        DB::statement('ALTER TABLE audit_logs DROP CONSTRAINT audit_scope_actor_entity_closed');
    }

    public static function preflight(): void
    {
        ControlledMigrationContext::assertActive('preflight', self::NODE);

        if (DB::connection()->getDriverName() !== 'pgsql' || DB::transactionLevel() < 1) {
            throw new LogicException('Learner audit preflight requires a PostgreSQL transaction.');
        }

        DB::statement('LOCK TABLE student_learning_accounts, audit_logs IN ACCESS EXCLUSIVE MODE');

        if (Schema::hasColumn('audit_logs', 'actor_learner_account_id')) {
            throw new LogicException('Unexpected existing learner audit column; manual review required.');
        }

        self::assertLegacyMatrix();
    }

    private static function assertLegacyMatrix(): void
    {
        // Compare PostgreSQL's parsed definition against the frozen predicate,
        // not merely actor names or a mutable constraint comment.
        DB::statement(<<<'SQL'
ALTER TABLE audit_logs ADD CONSTRAINT learner_audit_legacy_probe CHECK (
    audit_policy_version >= 1
    AND audit_scope IN ('organization', 'platform_global')
    AND actor_kind IN ('organization_membership', 'global_user', 'system')
    AND entity_reference_mode IN ('none', 'tenant_relational', 'global_relational', 'snapshot_only')
    AND ((audit_scope = 'organization' AND organization_id IS NOT NULL)
        OR (audit_scope = 'platform_global' AND organization_id IS NULL))
    AND ((actor_kind = 'organization_membership' AND actor_organization_membership_id IS NOT NULL
            AND actor_user_id IS NOT NULL AND audit_scope = 'organization')
        OR (actor_kind = 'global_user' AND actor_organization_membership_id IS NULL
            AND actor_user_id IS NOT NULL AND audit_scope = 'platform_global')
        OR (actor_kind = 'system' AND actor_organization_membership_id IS NULL AND actor_user_id IS NULL))
) NOT VALID
SQL);
        $match = DB::selectOne(<<<'SQL'
SELECT CASE WHEN legacy.convalidated AND legacy.contype = 'c'
    AND pg_get_expr(legacy.conbin, legacy.conrelid) = pg_get_expr(probe.conbin, probe.conrelid)
    THEN 1 ELSE 0 END AS exact_match
FROM pg_constraint legacy
JOIN pg_constraint probe ON probe.conrelid = legacy.conrelid
WHERE legacy.conrelid = 'audit_logs'::regclass
AND legacy.conname = 'audit_scope_actor_entity_closed'
AND probe.conname = 'learner_audit_legacy_probe'
SQL);
        if ($match === null || (int) $match->exact_match !== 1) {
            throw new LogicException('Expected exact validated legacy audit actor matrix is absent.');
        }
        DB::statement('ALTER TABLE audit_logs DROP CONSTRAINT learner_audit_legacy_probe');
    }

}
