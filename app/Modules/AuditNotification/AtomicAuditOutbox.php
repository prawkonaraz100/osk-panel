<?php

namespace App\Modules\AuditNotification;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;

final class AtomicAuditOutbox
{
    /** @var array<string, list<string>> */
    private const ALLOWED_KEYS = [
        'foundation.authorization.v1' => [
            'membership_id', 'permission', 'granted', 'scopes', 'version', 'authorization_version',
            'from_owner_membership_id', 'to_owner_membership_id',
        ],
        'foundation.settings.v1' => ['fields', 'version'],
        'sales.crm.privacy.v1' => [
            'policy_version', 'retention_enabled', 'retention_months', 'archived', 'reason_code',
            'version', 'marketing_consent', 'channel', 'wording_version', 'active_hold',
            'hold_code', 'anonymized',
        ],
        'resources.lifecycle.v1' => ['fields', 'state', 'document_type', 'membership_id', 'archived', 'has_login_account'],
        'worktime.lifecycle.v1' => ['fields', 'state', 'version'],
    ];

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     * @return array{audit_log_id:string,domain_event_id:string,outbox_message_id:string}
     */
    public function recordOrganizationEvent(
        string $organizationId,
        string $actorMembershipId,
        string $actorUserId,
        string $action,
        string $entityType,
        string $entityId,
        string $requestId,
        ?array $before,
        ?array $after,
        ?string $reason = null,
    ): array {
        return $this->record('organization', $organizationId, 'organization_membership', $actorMembershipId, $actorUserId, $action, $entityType, $entityId, $requestId, $before, $after, $reason);
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     * @return array{audit_log_id:string,domain_event_id:string,outbox_message_id:string}
     */
    public function recordOrganizationSystemEvent(
        string $organizationId,
        string $action,
        string $entityType,
        string $entityId,
        string $requestId,
        ?array $before,
        ?array $after,
        ?string $reason = null,
    ): array {
        return $this->record('organization', $organizationId, 'system', null, null, $action, $entityType, $entityId, $requestId, $before, $after, $reason);
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     * @return array{audit_log_id:string,domain_event_id:string,outbox_message_id:string}
     */
    public function recordGlobalUserEvent(
        string $actorUserId,
        string $action,
        string $entityType,
        string $entityId,
        string $requestId,
        ?array $before,
        ?array $after,
        ?string $reason = null,
    ): array {
        return $this->record('platform_global', null, 'global_user', null, $actorUserId, $action, $entityType, $entityId, $requestId, $before, $after, $reason);
    }

    /**
     * Internal persistence primitive; callers must authenticate and revalidate
     * the learner's course under the business transaction locks before use.
     *
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     * @return array{audit_log_id:string,domain_event_id:string,outbox_message_id:string}
     */
    public function recordLearnerEvent(
        string $organizationId,
        string $actorUserId,
        string $learnerAccountId,
        string $action,
        string $entityType,
        string $entityId,
        string $requestId,
        ?array $before,
        ?array $after,
        ?string $reason = null,
    ): array {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Audit/outbox must be written inside the business transaction.');
        }

        if (! Schema::hasColumn('audit_logs', 'actor_learner_account_id')) {
            throw new LogicException('Learner audit schema is not available.');
        }

        return $this->record('organization', $organizationId, 'learner', null, $actorUserId, $action, $entityType, $entityId, $requestId, $before, $after, $reason, $learnerAccountId);
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     * @return array{audit_log_id:string,domain_event_id:string,outbox_message_id:string}
     */
    private function record(
        string $scope,
        ?string $organizationId,
        string $actorKind,
        ?string $actorMembershipId,
        ?string $actorUserId,
        string $action,
        string $entityType,
        string $entityId,
        string $requestId,
        ?array $before,
        ?array $after,
        ?string $reason,
        ?string $learnerAccountId = null,
    ): array {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Audit/outbox must be written inside the business transaction.');
        }

        $policy = DB::table('audit_action_policy_currents as c')
            ->join('audit_action_policy_revisions as r', function ($join): void {
                $join->on('r.action', '=', 'c.action')
                    ->on('r.policy_version', '=', 'c.policy_version');
            })
            ->where('c.action', $action)
            ->select([
                'r.policy_version',
                'r.payload_validator_code',
                'r.before_payload_requirement',
                'r.after_payload_requirement',
                'r.reason_requirement',
            ])
            ->first();

        if ($policy === null) {
            throw new LogicException("No current audit policy for {$action}.");
        }

        $this->validatePayload((string) $policy->payload_validator_code, $before);
        $this->validatePayload((string) $policy->payload_validator_code, $after);

        if ($policy->before_payload_requirement === 'required' && $before === null) {
            throw new LogicException('Audit before payload is required.');
        }
        if ($policy->after_payload_requirement === 'required' && $after === null) {
            throw new LogicException('Audit after payload is required.');
        }
        if ($policy->reason_requirement === 'required' && ($reason === null || trim($reason) === '')) {
            throw new LogicException('Audit reason is required.');
        }

        $now = now();
        $auditId = (string) Str::uuid7();
        $eventId = (string) Str::uuid7();
        $outboxId = (string) Str::uuid7();

        DB::table('audit_logs')->insert([
            'id' => $auditId,
            'audit_scope' => $scope,
            'organization_id' => $organizationId,
            'actor_kind' => $actorKind,
            'actor_organization_membership_id' => $actorMembershipId,
            'actor_user_id' => $actorUserId,
            ...($learnerAccountId === null ? [] : ['actor_learner_account_id' => $learnerAccountId]),
            'action' => $action,
            'audit_policy_version' => (int) $policy->policy_version,
            'entity_reference_mode' => 'snapshot_only',
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'before_redacted_json' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'after_redacted_json' => $after === null ? null : json_encode($after, JSON_THROW_ON_ERROR),
            'reason' => $reason,
            'request_id' => $requestId,
            'created_at' => $now,
        ]);

        DB::table('domain_events')->insert([
            'id' => $eventId,
            'event_scope' => $scope,
            'organization_id' => $organizationId,
            'event_type' => $action,
            'aggregate_reference_mode' => 'snapshot_only',
            'aggregate_type' => $entityType,
            'aggregate_id' => $entityId,
            'request_id' => $requestId,
            'causation_event_id' => null,
            'required_audit_log_id' => $auditId,
            'occurred_at' => $now,
            'created_at' => $now,
        ]);

        DB::table('outbox_messages')->insert([
            'id' => $outboxId,
            'domain_event_id' => $eventId,
            'event_scope' => $scope,
            'organization_id' => $organizationId,
            'aggregate_type' => $entityType,
            'aggregate_id' => $entityId,
            'event_type' => $action,
            'payload' => json_encode([
                'domain_event_id' => $eventId,
                'event_type' => $action,
                ...($scope === 'organization' ? ['organization_id' => $organizationId] : ['actor_user_id' => $actorUserId]),
            ], JSON_THROW_ON_ERROR),
            'request_id' => $requestId,
            'publication_state' => 'pending',
            'next_attempt_at' => $now,
            'lease_version' => 0,
            'attempts' => 0,
            'attempts_in_cycle' => 0,
            'replay_count' => 0,
            'created_at' => $now,
        ]);

        return [
            'audit_log_id' => $auditId,
            'domain_event_id' => $eventId,
            'outbox_message_id' => $outboxId,
        ];
    }

    private function isSensitiveAuditName(string $name): bool
    {
        $normalized = strtolower($name);

        // This is a field-name marker only; no PESEL value is ever stored in the audit payload.
        if ($normalized === 'pesel_changed') {
            return false;
        }

        foreach (['password', 'token', 'pesel', 'pkk', 'secret', 'external_osk_login'] as $forbidden) {
            if (str_contains($normalized, $forbidden)) {
                return true;
            }
        }

        return preg_match('/(^|_)(url|content|bytes|file|blob|raw|base64)(_|$)/', $normalized) === 1;
    }

    /** @param array<array-key, mixed> $payload */
    private function assertNoSensitiveKeys(array $payload): void
    {
        foreach ($payload as $key => $value) {
            if ($this->isSensitiveAuditName((string) $key)) {
                throw new LogicException('Sensitive audit payload key rejected.');
            }

            if (is_array($value)) {
                $this->assertNoSensitiveKeys($value);
            }
        }
    }

    private function assertSafeMetadataName(string $name): void
    {
        if ($this->isSensitiveAuditName($name)) {
            throw new LogicException('Sensitive audit payload key rejected.');
        }

        if (! preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $name)) {
            throw new LogicException('Audit metadata must contain only safe field or scope names.');
        }
    }

    private function assertSafeMetadataScalar(mixed $value): void
    {
        if (is_array($value) || is_object($value) || is_resource($value)) {
            throw new LogicException('Complex audit payload rejected.');
        }

        if (! is_string($value)) {
            return;
        }

        if (strlen($value) > 255
            || preg_match('/[\\x00-\\x1F\\x7F]/', $value)
            || preg_match('/(?:https?|s3|file):\\/\\//i', $value)
            || preg_match('/^[A-Za-z0-9+\\/]{64,}={0,2}$/D', $value)) {
            throw new LogicException('Audit payload scalar exceeds the safe metadata boundary.');
        }
    }

    /** @param array<string, mixed>|null $payload */
    private function validatePayload(string $validatorCode, ?array $payload): void
    {
        if ($payload === null) {
            return;
        }

        $allowed = self::ALLOWED_KEYS[$validatorCode] ?? null;
        if ($allowed === null) {
            throw new LogicException("Unknown audit payload validator {$validatorCode}.");
        }

        $this->assertNoSensitiveKeys($payload);

        foreach ($payload as $key => $value) {
            if (! in_array((string) $key, $allowed, true)) {
                throw new LogicException("Audit payload key {$key} is not allowlisted.");
            }
            if ($key === 'scopes') {
                if (! is_array($value) || ! array_is_list($value)) {
                    throw new LogicException('Audit scope metadata must be a sequential list.');
                }

                foreach ($value as $scopeName) {
                    if (! is_string($scopeName)) {
                        throw new LogicException('Audit scope metadata must contain scope names.');
                    }
                    $this->assertSafeMetadataName($scopeName);
                }

                continue;
            }

            if ($key === 'fields') {
                if (! is_array($value)) {
                    throw new LogicException('Audit field metadata must be a list or scalar field map.');
                }

                if (array_is_list($value)) {
                    foreach ($value as $fieldName) {
                        if (! is_string($fieldName)) {
                            throw new LogicException('Audit field metadata lists must contain field names.');
                        }
                        $this->assertSafeMetadataName($fieldName);
                    }
                } else {
                    foreach ($value as $fieldName => $fieldValue) {
                        if (! is_string($fieldName)) {
                            throw new LogicException('Audit field metadata map keys must be field names.');
                        }
                        $this->assertSafeMetadataName($fieldName);
                        $this->assertSafeMetadataScalar($fieldValue);
                    }
                }

                continue;
            }

            $this->assertSafeMetadataScalar($value);
        }
    }
}
