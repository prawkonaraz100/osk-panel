<?php

namespace App\Modules\SalesCrm;

use App\Modules\AuditNotification\AtomicAuditOutbox;
use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\ResourcesCore\ResourceDomainException;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class SalesLeadPrivacyService
{
    public function __construct(
        private readonly TenantAuthorizer $authorizer,
        private readonly AtomicAuditOutbox $auditOutbox,
    ) {}

    /** @return array<string,mixed> */
    public function policy(string $sessionId): array
    {
        $membership = $this->authorizer->activeMembershipForSession($sessionId);
        $this->authorizer->requireOrganizationPermission($sessionId, $membership['organization_id'], 'sales_leads.privacy.manage');
        $row = DB::table('sales_crm_privacy_policies')->where('organization_id', $membership['organization_id'])->first();

        return [
            'retention_months' => $row?->retention_months === null ? null : (int) $row->retention_months,
            'policy_reference' => $row?->policy_reference,
            'policy_version' => $row === null ? 0 : (int) $row->policy_version,
            'effective_at' => $row?->effective_at,
            'enabled' => $row !== null && $row->retention_months !== null && CarbonImmutable::parse($row->effective_at)->lte(now()),
        ];
    }

    /** @param array{retention_months:?int,policy_reference:?string,effective_at:?string} $input
     * @return array<string,mixed>
     */
    public function updatePolicy(string $sessionId, array $input, int $expectedVersion, string $requestId): array
    {
        $snapshot = $this->authorizer->activeMembershipForSession($sessionId);

        return DB::transaction(function () use ($sessionId, $snapshot, $input, $expectedVersion, $requestId): array {
            $organizationId = $snapshot['organization_id'];
            DB::table('organizations')->where('id', $organizationId)->lockForUpdate()->firstOrFail();
            $actor = $this->authorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.privacy.manage');
            $current = DB::table('sales_crm_privacy_policies')->where('organization_id', $organizationId)->lockForUpdate()->first();
            $currentVersion = $current === null ? 0 : (int) $current->policy_version;
            if ($currentVersion !== $expectedVersion) {
                throw ResourceDomainException::conflict('Sales CRM privacy policy changed. Reload before saving.');
            }

            $months = $input['retention_months'];
            if ($months === null) {
                $reference = null;
                $effectiveAt = null;
            } else {
                $reference = trim((string) ($input['policy_reference'] ?? ''));
                $effectiveValue = $input['effective_at'] ?? null;
                if ($reference === '' || ! is_string($effectiveValue) || trim($effectiveValue) === '') {
                    throw ResourceDomainException::rule('A policy reference and effective date are required when retention is enabled.');
                }
                $effectiveAt = CarbonImmutable::parse($effectiveValue)->utc()->toIso8601String();
            }

            $version = $currentVersion + 1;
            $now = now();
            DB::table('sales_crm_privacy_policies')->updateOrInsert(
                ['organization_id' => $organizationId],
                [
                    'retention_months' => $months,
                    'policy_reference' => $reference,
                    'policy_version' => $version,
                    'effective_at' => $effectiveAt,
                    'updated_by_membership_id' => $actor['id'],
                    'created_at' => $current === null ? $now : $current->created_at,
                    'updated_at' => $now,
                ],
            );
            $this->auditOutbox->recordOrganizationEvent(
                $organizationId, $actor['id'], $actor['user_id'],
                'sales_lead.privacy_policy_updated', 'sales_crm_privacy_policy', $organizationId, $requestId,
                ['policy_version' => $currentVersion, 'retention_enabled' => $current?->retention_months !== null],
                ['policy_version' => $version, 'retention_enabled' => $months !== null, 'retention_months' => $months],
            );

            return $this->policy($sessionId);
        });
    }

    /** @return array<string,mixed> */
    public function archive(string $sessionId, string $leadId, string $reasonCode, string $requestId, ?string $expectedTag): array
    {
        $snapshot = $this->authorizer->activeMembershipForSession($sessionId);

        return DB::transaction(function () use ($sessionId, $snapshot, $leadId, $reasonCode, $requestId, $expectedTag): array {
            $actor = $this->authorizer->requireOrganizationPermission($sessionId, $snapshot['organization_id'], 'sales_leads.archive');
            $lead = $this->lockedLead($actor['organization_id'], $leadId);
            $this->assertVersion($lead, $expectedTag);
            if ($lead->anonymized_at !== null) {
                throw ResourceDomainException::conflict('An anonymized lead cannot be restored or archived again.');
            }
            if ($lead->archived_at !== null) {
                throw ResourceDomainException::conflict('Lead is already archived.');
            }
            $now = now();
            DB::table('sales_leads')->where('organization_id', $actor['organization_id'])->where('id', $leadId)->update([
                'archived_at' => $now,
                'archive_reason_code' => $reasonCode,
                'version' => (int) $lead->version + 1,
                'updated_at' => $now,
            ]);
            $this->event($actor, $leadId, 'archived', (string) $lead->status, (string) $lead->status, $reasonCode, $requestId, $now);
            $this->auditOutbox->recordOrganizationEvent(
                $actor['organization_id'], $actor['id'], $actor['user_id'],
                'sales_lead.archived', 'sales_lead', $leadId, $requestId,
                ['archived' => false, 'version' => (int) $lead->version],
                ['archived' => true, 'reason_code' => $reasonCode, 'version' => (int) $lead->version + 1],
            );

            return ['id' => $leadId, 'archived_at' => $now->toIso8601String(), 'version' => (int) $lead->version + 1];
        });
    }

    /** @return array<string,mixed> */
    public function restore(string $sessionId, string $leadId, string $reasonCode, string $requestId, ?string $expectedTag): array
    {
        $snapshot = $this->authorizer->activeMembershipForSession($sessionId);

        return DB::transaction(function () use ($sessionId, $snapshot, $leadId, $reasonCode, $requestId, $expectedTag): array {
            $actor = $this->authorizer->requireOrganizationPermission($sessionId, $snapshot['organization_id'], 'sales_leads.archive');
            $lead = $this->lockedLead($actor['organization_id'], $leadId);
            $this->assertVersion($lead, $expectedTag);
            if ($lead->anonymized_at !== null) {
                throw ResourceDomainException::conflict('An anonymized lead cannot be restored.');
            }
            if ($lead->archived_at === null) {
                throw ResourceDomainException::conflict('Lead is not archived.');
            }
            $now = now();
            DB::table('sales_leads')->where('organization_id', $actor['organization_id'])->where('id', $leadId)->update([
                'archived_at' => null,
                'version' => (int) $lead->version + 1,
                'updated_at' => $now,
            ]);
            $this->event($actor, $leadId, 'restored', (string) $lead->status, (string) $lead->status, $reasonCode, $requestId, $now);
            $this->auditOutbox->recordOrganizationEvent(
                $actor['organization_id'], $actor['id'], $actor['user_id'],
                'sales_lead.restored', 'sales_lead', $leadId, $requestId,
                ['archived' => true, 'version' => (int) $lead->version],
                ['archived' => false, 'reason_code' => $reasonCode, 'version' => (int) $lead->version + 1],
            );

            return ['id' => $leadId, 'archived_at' => null, 'version' => (int) $lead->version + 1];
        });
    }

    /** @return array<string,mixed> */
    public function consentHistory(string $sessionId, string $leadId): array
    {
        $actor = $this->authorizer->requireOrganizationPermission(
            $sessionId,
            $this->authorizer->activeMembershipForSession($sessionId)['organization_id'],
            'sales_leads.view',
        );
        $lead = DB::table('sales_leads')->where('organization_id', $actor['organization_id'])->where('id', $leadId)->first();
        if ($lead === null) {
            throw ResourceDomainException::notFound();
        }
        $events = DB::table('sales_lead_contact_consents')->where('organization_id', $actor['organization_id'])
            ->where('sales_lead_id', $leadId)->where('purpose_code', 'marketing')
            ->orderByDesc('evidence_recorded_at')->orderByDesc('id')->get();
        $current = [];
        foreach ($events as $event) {
            if (! array_key_exists((string) $event->channel_code, $current)) {
                $current[(string) $event->channel_code] = [
                    'granted' => $event->status === 'granted',
                    'wording_version' => (string) $event->wording_version,
                    'evidence_recorded_at' => (string) $event->evidence_recorded_at,
                ];
            }
        }

        return ['current' => $current, 'history' => $events->map(static fn ($event): array => [
            'id' => (string) $event->id,
            'channel' => (string) $event->channel_code,
            'status' => (string) $event->status,
            'wording_version' => (string) $event->wording_version,
            'source' => (string) $event->source_code,
            'recorded_at' => (string) $event->evidence_recorded_at,
            'revoked_at' => $event->revoked_at,
            'actor_membership_id' => $event->actor_membership_id,
        ])->all()];
    }

    /** @return array<string,mixed> */
    public function grantMarketingConsent(string $sessionId, string $leadId, string $channel, string $wordingVersion, string $sourceCode, string $requestId): array
    {
        $snapshot = $this->authorizer->activeMembershipForSession($sessionId);

        return DB::transaction(function () use ($sessionId, $snapshot, $leadId, $channel, $wordingVersion, $sourceCode, $requestId): array {
            $actor = $this->authorizer->requireOrganizationPermission($sessionId, $snapshot['organization_id'], 'sales_leads.consent.manage');
            $lead = $this->lockedLead($actor['organization_id'], $leadId);
            if ($lead->archived_at !== null || $lead->anonymized_at !== null || $lead->status === 'withdrawn') {
                throw ResourceDomainException::conflict('Marketing consent cannot be recorded for an archived, anonymized or withdrawn enquiry.');
            }
            $latest = DB::table('sales_lead_contact_consents')->where('organization_id', $actor['organization_id'])
                ->where('sales_lead_id', $leadId)->where('purpose_code', 'marketing')->where('channel_code', $channel)
                ->orderByDesc('evidence_recorded_at')->orderByDesc('id')->lockForUpdate()->first();
            if ($latest !== null && $latest->status === 'granted') {
                throw ResourceDomainException::conflict('Marketing consent is already granted for this channel.');
            }
            $id = (string) Str::uuid7();
            $now = now();
            DB::table('sales_lead_contact_consents')->insert([
                'id' => $id,
                'organization_id' => $actor['organization_id'],
                'sales_lead_id' => $leadId,
                'purpose_code' => 'marketing',
                'channel_code' => $channel,
                'status' => 'granted',
                'wording_version' => $wordingVersion,
                'source_code' => $sourceCode,
                'evidence_recorded_at' => $now,
                'actor_membership_id' => $actor['id'],
                'revoked_at' => null,
            ]);
            $this->auditOutbox->recordOrganizationEvent(
                $actor['organization_id'], $actor['id'], $actor['user_id'],
                'sales_lead.marketing_consent_granted', 'sales_lead', $leadId, $requestId,
                ['marketing_consent' => false, 'channel' => $channel],
                ['marketing_consent' => true, 'channel' => $channel, 'wording_version' => $wordingVersion],
            );

            return ['id' => $id, 'channel' => $channel, 'status' => 'granted', 'recorded_at' => $now->toIso8601String()];
        });
    }

    /** @return array<string,mixed> */
    public function revokeMarketingConsent(string $sessionId, string $leadId, string $channel, string $sourceCode, string $requestId): array
    {
        $snapshot = $this->authorizer->activeMembershipForSession($sessionId);

        return DB::transaction(function () use ($sessionId, $snapshot, $leadId, $channel, $sourceCode, $requestId): array {
            $actor = $this->authorizer->requireOrganizationPermission($sessionId, $snapshot['organization_id'], 'sales_leads.consent.manage');
            $lead = $this->lockedLead($actor['organization_id'], $leadId);
            $latest = DB::table('sales_lead_contact_consents')->where('organization_id', $actor['organization_id'])
                ->where('sales_lead_id', $leadId)->where('purpose_code', 'marketing')->where('channel_code', $channel)
                ->orderByDesc('evidence_recorded_at')->orderByDesc('id')->lockForUpdate()->first();
            if ($latest === null || $latest->status !== 'granted') {
                throw ResourceDomainException::conflict('No active marketing consent exists for this channel.');
            }
            $id = (string) Str::uuid7();
            $now = now();
            DB::table('sales_lead_contact_consents')->insert([
                'id' => $id,
                'organization_id' => $actor['organization_id'],
                'sales_lead_id' => $leadId,
                'purpose_code' => 'marketing',
                'channel_code' => $channel,
                'status' => 'revoked',
                'wording_version' => $latest->wording_version,
                'source_code' => $sourceCode,
                'evidence_recorded_at' => $now,
                'actor_membership_id' => $actor['id'],
                'revoked_at' => $now,
            ]);
            $this->auditOutbox->recordOrganizationEvent(
                $actor['organization_id'], $actor['id'], $actor['user_id'],
                'sales_lead.marketing_consent_revoked', 'sales_lead', $leadId, $requestId,
                ['marketing_consent' => true, 'channel' => $channel],
                ['marketing_consent' => false, 'channel' => $channel],
            );

            return ['id' => $id, 'channel' => $channel, 'status' => 'revoked', 'recorded_at' => $now->toIso8601String()];
        });
    }

    /** @return array<string,mixed> */
    public function addHold(string $sessionId, string $leadId, string $holdCode, string $reason, string $requestId): array
    {
        $snapshot = $this->authorizer->activeMembershipForSession($sessionId);

        return DB::transaction(function () use ($sessionId, $snapshot, $leadId, $holdCode, $reason, $requestId): array {
            $actor = $this->authorizer->requireOrganizationPermission($sessionId, $snapshot['organization_id'], 'sales_leads.privacy.manage');
            $lead = $this->lockedLead($actor['organization_id'], $leadId);
            if ($lead->anonymized_at !== null) {
                throw ResourceDomainException::conflict('A hold cannot be added after anonymization.');
            }
            $activeHold = DB::table('sales_lead_privacy_holds')->where('organization_id', $actor['organization_id'])
                ->where('sales_lead_id', $leadId)->whereNull('released_at')->exists();
            if ($activeHold) {
                throw ResourceDomainException::conflict('An active privacy hold already exists for this lead.');
            }
            $id = (string) Str::uuid7();
            $now = now();
            DB::table('sales_lead_privacy_holds')->insert([
                'id' => $id, 'organization_id' => $actor['organization_id'], 'sales_lead_id' => $leadId,
                'hold_code' => $holdCode, 'reason' => trim($reason), 'created_by_membership_id' => $actor['id'],
                'created_at' => $now, 'released_by_membership_id' => null, 'released_at' => null,
            ]);
            DB::table('sales_lead_privacy_hold_events')->insert([
                'id' => (string) Str::uuid7(),
                'organization_id' => $actor['organization_id'],
                'hold_id' => $id,
                'event_type' => 'created',
                'actor_membership_id' => $actor['id'],
                'reason_code' => $holdCode,
                'request_id' => $requestId,
                'occurred_at' => $now,
            ]);
            $this->auditOutbox->recordOrganizationEvent(
                $actor['organization_id'], $actor['id'], $actor['user_id'],
                'sales_lead.privacy_hold_created', 'sales_lead', $leadId, $requestId,
                ['active_hold' => false], ['active_hold' => true, 'hold_code' => $holdCode],
            );

            return ['id' => $id, 'hold_code' => $holdCode, 'created_at' => $now->toIso8601String()];
        });
    }

    /** @return array<string,mixed> */
    public function releaseHold(string $sessionId, string $leadId, string $holdId, string $requestId): array
    {
        $snapshot = $this->authorizer->activeMembershipForSession($sessionId);

        return DB::transaction(function () use ($sessionId, $snapshot, $leadId, $holdId, $requestId): array {
            $actor = $this->authorizer->requireOrganizationPermission($sessionId, $snapshot['organization_id'], 'sales_leads.privacy.manage');
            $hold = DB::table('sales_lead_privacy_holds')->where('organization_id', $actor['organization_id'])
                ->where('sales_lead_id', $leadId)->where('id', $holdId)->lockForUpdate()->first();
            if ($hold === null || $hold->released_at !== null) {
                throw ResourceDomainException::notFound();
            }
            $now = now();
            DB::table('sales_lead_privacy_holds')->where('organization_id', $actor['organization_id'])->where('id', $holdId)->update([
                'released_by_membership_id' => $actor['id'], 'released_at' => $now,
            ]);
            DB::table('sales_lead_privacy_hold_events')->insert([
                'id' => (string) Str::uuid7(),
                'organization_id' => $actor['organization_id'],
                'hold_id' => $holdId,
                'event_type' => 'released',
                'actor_membership_id' => $actor['id'],
                'reason_code' => 'operator_release',
                'request_id' => $requestId,
                'occurred_at' => $now,
            ]);
            $this->auditOutbox->recordOrganizationEvent(
                $actor['organization_id'], $actor['id'], $actor['user_id'],
                'sales_lead.privacy_hold_released', 'sales_lead', $leadId, $requestId,
                ['active_hold' => true, 'hold_code' => $hold->hold_code],
                ['active_hold' => false, 'hold_code' => $hold->hold_code],
            );

            return ['id' => $holdId, 'released_at' => $now->toIso8601String()];
        });
    }

    /** @return array{active:array<string,mixed>|null,history:list<array<string,mixed>>} */
    public function privacyHolds(string $sessionId, string $leadId): array
    {
        $membership = $this->authorizer->activeMembershipForSession($sessionId);
        $organizationId = $membership['organization_id'];
        $this->authorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.view');
        $this->authorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.privacy.manage');

        $exists = DB::table('sales_leads')->where('organization_id', $organizationId)->where('id', $leadId)->exists();
        if (! $exists) {
            throw ResourceDomainException::notFound();
        }

        $holds = DB::table('sales_lead_privacy_holds')
            ->where('organization_id', $organizationId)
            ->where('sales_lead_id', $leadId)
            ->orderByDesc('created_at')
            ->orderBy('id')
            ->get(['id', 'hold_code', 'reason', 'created_at', 'released_at']);

        $active = $holds->first(fn (object $hold): bool => $hold->released_at === null);
        $history = DB::table('sales_lead_privacy_hold_events as event')
            ->join('sales_lead_privacy_holds as hold', 'hold.id', '=', 'event.hold_id')
            ->where('event.organization_id', $organizationId)
            ->where('hold.sales_lead_id', $leadId)
            ->orderBy('event.occurred_at')
            ->orderBy('event.id')
            ->get(['event.id', 'event.hold_id', 'hold.hold_code', 'event.event_type', 'event.reason_code', 'event.occurred_at'])
            ->map(fn (object $event): array => [
                'id' => (string) $event->id,
                'hold_id' => (string) $event->hold_id,
                'hold_code' => (string) $event->hold_code,
                'event_type' => (string) $event->event_type,
                'reason_code' => (string) $event->reason_code,
                'occurred_at' => CarbonImmutable::parse($event->occurred_at)->toIso8601String(),
            ])->all();

        return [
            'active' => $active === null ? null : [
                'id' => (string) $active->id,
                'hold_code' => (string) $active->hold_code,
                'reason' => (string) $active->reason,
                'created_at' => CarbonImmutable::parse($active->created_at)->toIso8601String(),
            ],
            'history' => array_values($history),
        ];
    }

    /** @return array{data:list<array<string,mixed>>,total:int,page:int,per_page:int,last_page:int} */
    public function archivedLeads(string $sessionId, ?string $search = null, int $page = 1, int $perPage = 25): array
    {
        $membership = $this->authorizer->activeMembershipForSession($sessionId);
        $organizationId = $membership['organization_id'];
        $this->authorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.archive');

        $query = DB::table('sales_leads')->where('organization_id', $organizationId)->whereNotNull('archived_at');
        $term = trim((string) $search);
        if ($term !== '') {
            $digits = preg_replace('/\\D+/', '', $term) ?? '';
            $query->where(function (Builder $searchQuery) use ($term, $digits): void {
                $like = '%'.$term.'%';
                $searchQuery->where('first_name', 'ilike', $like)
                    ->orWhere('last_name', 'ilike', $like)
                    ->orWhere('email_display', 'ilike', $like);
                if ($digits !== '') {
                    $searchQuery->orWhere('phone_normalized', 'like', '%'.$digits.'%');
                }
            });
        }

        $total = (clone $query)->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $lastPage);
        $rows = $query->orderByDesc('archived_at')->orderBy('id')
            ->offset(($page - 1) * $perPage)->limit($perPage)
            ->get(['id', 'first_name', 'last_name', 'status', 'archived_at', 'version', 'anonymized_at', 'converted_student_id']);

        return [
            'data' => array_values($rows->map(static fn ($row): array => [
                'id' => (string) $row->id,
                'first_name' => (string) $row->first_name,
                'last_name' => (string) $row->last_name,
                'status' => (string) $row->status,
                'archived_at' => (string) $row->archived_at,
                'version' => (int) $row->version,
                'anonymized' => $row->anonymized_at !== null,
                'converted_student' => $row->converted_student_id !== null,
            ])->all()),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'last_page' => $lastPage,
        ];
    }

    /** @return array<string,mixed> */
    public function retentionPreview(string $sessionId): array
    {
        $membership = $this->authorizer->activeMembershipForSession($sessionId);
        $this->authorizer->requireOrganizationPermission($sessionId, $membership['organization_id'], 'sales_leads.privacy.manage');
        $policy = DB::table('sales_crm_privacy_policies')->where('organization_id', $membership['organization_id'])->first();
        if ($policy === null || $policy->retention_months === null || $policy->effective_at === null
            || CarbonImmutable::parse($policy->effective_at)->gt(now())) {
            return ['enabled' => false, 'policy_version' => $policy === null ? 0 : (int) $policy->policy_version, 'eligible_count' => 0, 'eligible' => []];
        }
        $cutoff = CarbonImmutable::now()->subMonthsNoOverflow((int) $policy->retention_months);
        $query = $this->eligibleQuery($membership['organization_id'], $cutoff);
        $total = (clone $query)->count();
        $eligible = $query->orderBy('archived_at')->orderBy('id')->limit(100)->get(['id', 'archived_at', 'converted_student_id', 'version']);

        return [
            'enabled' => true,
            'policy_version' => (int) $policy->policy_version,
            'retention_months' => (int) $policy->retention_months,
            'cutoff_at' => $cutoff->toIso8601String(),
            'eligible_count' => $total,
            'eligible' => $eligible->map(static fn ($row): array => [
                'lead_id' => (string) $row->id,
                'archived_at' => (string) $row->archived_at,
                'converted_student' => $row->converted_student_id !== null,
                'version' => (int) $row->version,
            ])->all(),
        ];
    }

    /** @return array<string,mixed> */
    public function anonymize(string $sessionId, string $leadId, string $reasonCode, int $expectedVersion, string $requestId): array
    {
        $snapshot = $this->authorizer->activeMembershipForSession($sessionId);

        return DB::transaction(function () use ($sessionId, $snapshot, $leadId, $reasonCode, $expectedVersion, $requestId): array {
            $actor = $this->authorizer->requireOrganizationPermission($sessionId, $snapshot['organization_id'], 'sales_leads.privacy.manage');
            $policy = DB::table('sales_crm_privacy_policies')->where('organization_id', $actor['organization_id'])->lockForUpdate()->first();
            if ($policy === null || $policy->retention_months === null || $policy->effective_at === null
                || CarbonImmutable::parse($policy->effective_at)->gt(now())) {
                throw ResourceDomainException::conflict('A configured and effective OSK retention policy is required.');
            }
            $lead = $this->lockedLead($actor['organization_id'], $leadId);
            if ((int) $lead->version !== $expectedVersion) {
                throw ResourceDomainException::conflict('Lead changed. Reload before anonymization.');
            }
            if ($lead->archived_at === null || $lead->anonymized_at !== null) {
                throw ResourceDomainException::conflict('Only a not-yet-anonymized archived lead can be anonymized.');
            }
            $cutoff = CarbonImmutable::now()->subMonthsNoOverflow((int) $policy->retention_months);
            if (CarbonImmutable::parse($lead->archived_at)->gt($cutoff)) {
                throw ResourceDomainException::conflict('The lead has not reached the configured retention date.');
            }
            $held = DB::table('sales_lead_privacy_holds')->where('organization_id', $actor['organization_id'])
                ->where('sales_lead_id', $leadId)->whereNull('released_at')->exists();
            $openTasks = DB::table('sales_lead_tasks')->where('organization_id', $actor['organization_id'])
                ->where('sales_lead_id', $leadId)->where('status', 'open')->exists();
            if ($held || $openTasks) {
                throw ResourceDomainException::conflict('An active privacy hold or open task blocks anonymization.');
            }
            $now = now();
            $notes = DB::table('crm_record_notes')->where('organization_id', $actor['organization_id'])
                ->where('entity_type', 'sales_lead')->where('record_id', $leadId)->whereNull('redacted_at')->lockForUpdate()->get();
            foreach ($notes as $note) {
                DB::table('crm_record_notes')->where('id', $note->id)->update([
                    'body' => '[Treść zanonimizowana]', 'redacted_at' => $now,
                    'redacted_by_membership_id' => $actor['id'], 'redaction_reason' => $reasonCode,
                ]);
                DB::table('crm_record_note_events')->insert([
                    'id' => (string) Str::uuid7(), 'organization_id' => $actor['organization_id'],
                    'note_id' => $note->id, 'event_type' => 'redacted', 'actor_membership_id' => $actor['id'],
                    'request_id' => $requestId, 'occurred_at' => $now,
                ]);
                $this->auditOutbox->recordOrganizationEvent($actor['organization_id'], $actor['id'], $actor['user_id'],
                    'crm.note.redacted', 'crm_record_note', (string) $note->id, $requestId,
                    ['state' => 'active', 'fields' => ['body']], ['state' => 'redacted', 'fields' => ['body', 'redacted_at', 'redacted_by_membership_id']]);
            }

            $attachments = DB::table('crm_record_attachments as a')->join('file_assets as f', function ($join): void {
                $join->on('f.id', '=', 'a.file_asset_id')->on('f.organization_id', '=', 'a.organization_id');
            })->where('a.organization_id', $actor['organization_id'])->where('a.entity_type', 'sales_lead')
                ->where('a.record_id', $leadId)->whereNull('a.deleted_at')->get([
                    'a.id', 'a.file_asset_id', 'f.storage_disk', 'f.storage_key',
                ]);
            foreach ($attachments as $attachment) {
                try {
                    $disk = Storage::disk((string) $attachment->storage_disk);
                    if ($disk->exists((string) $attachment->storage_key) && $disk->delete((string) $attachment->storage_key) !== true) {
                        throw ResourceDomainException::conflict('A CRM attachment could not be removed during lead anonymization.');
                    }
                } catch (\Throwable) {
                    throw ResourceDomainException::conflict('A CRM attachment could not be removed during lead anonymization.');
                }
                DB::table('crm_record_attachments')->where('organization_id', $actor['organization_id'])->where('id', $attachment->id)
                    ->update(['deleted_at' => $now, 'deleted_by_membership_id' => $actor['id']]);
                DB::table('file_assets')->where('organization_id', $actor['organization_id'])->where('id', $attachment->file_asset_id)
                    ->update(['deleted_at' => $now, 'status' => 'deleted']);
                DB::table('crm_record_attachment_events')->insert([
                    'id' => (string) Str::uuid7(), 'organization_id' => $actor['organization_id'],
                    'attachment_id' => $attachment->id, 'event_type' => 'deleted', 'actor_membership_id' => $actor['id'],
                    'request_id' => $requestId, 'occurred_at' => $now,
                ]);
                $this->auditOutbox->recordOrganizationEvent($actor['organization_id'], $actor['id'], $actor['user_id'],
                    'crm.attachment.deleted', 'crm_record_attachment', (string) $attachment->id, $requestId,
                    ['state' => 'ready'], ['state' => 'deleted', 'fields' => ['deleted_at', 'deleted_by_membership_id']]);
            }

            DB::table('sales_leads')->where('organization_id', $actor['organization_id'])->where('id', $leadId)->update([
                'first_name' => '[Zanonimizowano]',
                'last_name' => '[Zanonimizowano]',
                'phone_display' => null,
                'phone_normalized' => null,
                'email_display' => null,
                'email_normalized' => null,
                'preferred_contact_channel' => null,
                'preferred_location_id' => null,
                'source_code' => null,
                'next_follow_up_at' => null,
                'anonymized_at' => $now,
                'anonymized_by_membership_id' => $actor['id'],
                'anonymization_reason_code' => $reasonCode,
                'anonymization_policy_version' => (int) $policy->policy_version,
                'version' => (int) $lead->version + 1,
                'updated_at' => $now,
            ]);
            DB::table('sales_lead_tasks')->where('organization_id', $actor['organization_id'])->where('sales_lead_id', $leadId)->update([
                'title' => '[Zadanie zanonimizowane]',
                'version' => DB::raw('version + 1'),
                'updated_at' => $now,
            ]);
            $this->event($actor, $leadId, 'anonymized', (string) $lead->status, (string) $lead->status, $reasonCode, $requestId, $now);
            $this->auditOutbox->recordOrganizationEvent(
                $actor['organization_id'], $actor['id'], $actor['user_id'],
                'sales_lead.anonymized', 'sales_lead', $leadId, $requestId,
                ['anonymized' => false, 'version' => (int) $lead->version],
                ['anonymized' => true, 'policy_version' => (int) $policy->policy_version, 'version' => (int) $lead->version + 1],
            );

            return ['id' => $leadId, 'anonymized_at' => $now->toIso8601String(), 'version' => (int) $lead->version + 1];
        });
    }

    private function eligibleQuery(string $organizationId, CarbonImmutable $cutoff): Builder
    {
        return DB::table('sales_leads as l')->where('l.organization_id', $organizationId)
            ->whereNotNull('l.archived_at')->where('l.archived_at', '<=', $cutoff->toIso8601String())
            ->whereNull('l.anonymized_at')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('sales_lead_tasks as t')->whereColumn('t.organization_id', 'l.organization_id')
                    ->whereColumn('t.sales_lead_id', 'l.id')->where('t.status', 'open');
            })
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('sales_lead_privacy_holds as h')->whereColumn('h.organization_id', 'l.organization_id')
                    ->whereColumn('h.sales_lead_id', 'l.id')->whereNull('h.released_at');
            });
    }

    /**
     * @return object{anonymized_at:string|null,archived_at:string|null,version:int,status:string}
     */
    private function lockedLead(string $organizationId, string $leadId): object
    {
        $lead = DB::table('sales_leads')->where('organization_id', $organizationId)->where('id', $leadId)->lockForUpdate()->first();
        if ($lead === null) {
            throw ResourceDomainException::notFound();
        }

        /** @var object{anonymized_at:string|null,archived_at:string|null,version:int,status:string} $lead */
        return $lead;
    }

    /** @param object{version:int} $lead */
    private function assertVersion(object $lead, ?string $expectedTag): void
    {
        $expected = $expectedTag === null ? null : trim($expectedTag, '"');
        if ($expected !== 'v'.(int) $lead->version) {
            throw ResourceDomainException::conflict('Lead changed. Reload before retrying.');
        }
    }

    /** @param array<string,mixed> $actor */
    private function event(array $actor, string $leadId, string $type, string $from, string $to, string $reason, string $requestId, mixed $now): void
    {
        DB::table('sales_lead_lifecycle_events')->insert([
            'id' => (string) Str::uuid7(),
            'organization_id' => $actor['organization_id'],
            'sales_lead_id' => $leadId,
            'event_type' => $type,
            'from_status' => $from,
            'to_status' => $to,
            'actor_membership_id' => $actor['id'],
            'reason_code' => $reason,
            'request_id' => $requestId,
            'occurred_at' => $now,
        ]);
    }
}
