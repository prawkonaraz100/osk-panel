<?php

namespace App\Support\Migrations;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

final class LearnerAuditActorSchema
{
    private const NODE = 'S5BOOK-CON-LEARNER-AUDIT-ACTOR';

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
}
