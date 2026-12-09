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

        $old = DB::selectOne(<<<'SQL'
SELECT convalidated, contype, pg_get_constraintdef(oid) AS definition
FROM pg_constraint
WHERE conrelid = 'audit_logs'::regclass
AND conname = 'audit_scope_actor_entity_closed'
SQL);

        if ($old === null || ! $old->convalidated || $old->contype !== 'c'
            || ! str_contains((string) $old->definition, 'organization_membership')
            || ! str_contains((string) $old->definition, 'global_user')
            || ! str_contains((string) $old->definition, 'system')
            || str_contains((string) $old->definition, 'learner')) {
            throw new LogicException('Expected validated legacy audit actor matrix is absent.');
        }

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
