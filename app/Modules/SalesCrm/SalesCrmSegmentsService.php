<?php

namespace App\Modules\SalesCrm;

use App\Modules\AuditNotification\AtomicAuditOutbox;
use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\ResourcesCore\PersonSearch;
use App\Modules\ResourcesCore\ResourceDomainException;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * @phpstan-type Actor array{id:string,organization_id:string,user_id:string,status:string,is_owner:bool,version:int,authorization_version:int}
 */
final class SalesCrmSegmentsService implements SalesCrmLeadSegmentProjection
{
    private const MAX_BATCH = 50;

    private const STAGE_TRANSITIONS = [
        'new' => ['contacted', 'qualified'],
        'contacted' => ['qualified', 'offer_sent'],
        'qualified' => ['contacted', 'offer_sent'],
        'offer_sent' => ['qualified'],
    ];

    public function __construct(
        private readonly TenantAuthorizer $tenant,
        private readonly SalesLeadService $leads,
        private readonly CrmRecordNotesService $notes,
        private readonly AtomicAuditOutbox $audit,
    ) {}

    /** @return array{data:list<array<string,mixed>>} */
    public function index(string $sessionId): array
    {
        $membership = $this->tenant->activeMembershipForSession($sessionId);
        $organizationId = $membership['organization_id'];
        $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.view');
        $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'sales_segments.view');

        $query = DB::table('sales_crm_segments as s')
            ->join('organization_memberships as m', function ($join): void {
                $join->on('m.organization_id', '=', 's.organization_id')->on('m.id', '=', 's.owner_membership_id');
            })
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('s.organization_id', $organizationId)
            ->whereNull('s.archived_at');
        if (! $this->hasPermission($sessionId, $organizationId, 'sales_segments.view_all')) {
            $query->where('s.owner_membership_id', $membership['id']);
        }

        $rows = $query->orderByDesc('s.updated_at')->orderBy('s.id')
            ->get(['s.id', 's.owner_membership_id', 's.name', 's.segment_type', 's.criteria', 's.source_segment_id', 's.version', 's.updated_at', 'u.first_name', 'u.last_name']);
        $data = [];
        foreach ($rows as $row) {
            $data[] = [
                'id' => (string) $row->id,
                'owner_membership_id' => (string) $row->owner_membership_id,
                'owner_label' => trim((string) $row->first_name.' '.(string) $row->last_name),
                'can_manage' => (string) $row->owner_membership_id === (string) $membership['id']
                    ? ($this->hasPermission($sessionId, $organizationId, 'sales_segments.manage') || $this->hasPermission($sessionId, $organizationId, 'sales_segments.manage_all'))
                    : $this->hasPermission($sessionId, $organizationId, 'sales_segments.manage_all'),
                'can_execute' => (string) $row->owner_membership_id === (string) $membership['id']
                    ? ($this->hasPermission($sessionId, $organizationId, 'sales_segment_actions.execute') || $this->hasPermission($sessionId, $organizationId, 'sales_segment_actions.execute_all'))
                    : $this->hasPermission($sessionId, $organizationId, 'sales_segment_actions.execute_all'),
                'name' => (string) $row->name,
                'type' => (string) $row->segment_type,
                'criteria' => $row->criteria === null ? null : json_decode((string) $row->criteria, true, 512, JSON_THROW_ON_ERROR),
                'source_segment_id' => $row->source_segment_id === null ? null : (string) $row->source_segment_id,
                'version' => (int) $row->version,
                'updated_at' => CarbonImmutable::parse($row->updated_at)->utc()->toIso8601String(),
                'member_count' => $this->segmentCount($organizationId, (string) $row->id, (string) $row->segment_type, $row->criteria),
            ];
        }

        return ['data' => $data];
    }

    /** @param array<string,mixed> $criteria
     * @return array<string,mixed>
     */
    public function createDynamic(string $sessionId, string $name, array $criteria, string $requestId): array
    {
        $membership = $this->tenant->activeMembershipForSession($sessionId);
        $organizationId = $membership['organization_id'];
        $actor = $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.view');
        if (! $this->hasPermission($sessionId, $organizationId, 'sales_segments.manage')
            && ! $this->hasPermission($sessionId, $organizationId, 'sales_segments.manage_all')) {
            $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'sales_segments.manage');
        }
        $criteria = $this->normalizeCriteria($organizationId, $criteria);
        $name = trim($name);
        if ($name === '') {
            throw ValidationException::withMessages(['name' => ['Nazwa segmentu jest wymagana.']]);
        }

        return DB::transaction(function () use ($organizationId, $actor, $name, $criteria, $requestId): array {
            DB::table('organizations')->where('id', $organizationId)->lockForUpdate()->firstOrFail();
            DB::table('organization_memberships')->where('organization_id', $organizationId)->where('id', $actor['id'])->lockForUpdate()->firstOrFail();
            if (DB::table('sales_crm_segments')->where('organization_id', $organizationId)
                ->where('owner_membership_id', $actor['id'])->whereNull('archived_at')
                ->whereRaw('lower(name) = ?', [mb_strtolower($name)])->exists()) {
                throw ResourceDomainException::conflict('A segment with this name already exists for this member.');
            }

            $id = (string) Str::uuid7();
            $now = now();
            DB::table('sales_crm_segments')->insert([
                'id' => $id,
                'organization_id' => $organizationId,
                'owner_membership_id' => $actor['id'],
                'created_by_membership_id' => $actor['id'],
                'name' => $name,
                'segment_type' => 'dynamic',
                'criteria' => json_encode($criteria, JSON_THROW_ON_ERROR),
                'source_segment_id' => null,
                'version' => 1,
                'archived_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->audit->recordOrganizationEvent(
                $organizationId, $actor['id'], $actor['user_id'],
                'sales_segment.created', 'sales_crm_segment', $id, $requestId,
                ['state' => 'absent'],
                ['state' => 'active', 'fields' => ['name' => $name, 'segment_type' => 'dynamic', 'criteria_hash' => substr(hash('sha256', json_encode($criteria, JSON_THROW_ON_ERROR)), 0, 32), 'criteria_fields' => implode(',', array_keys($criteria))]],
            );

            return $this->presentSegment(DB::table('sales_crm_segments')->where('organization_id', $organizationId)->where('id', $id)->firstOrFail());
        });
    }

    /** @param list<string> $leadIds
     * @return array<string,mixed>
     */
    public function createSnapshot(string $sessionId, string $sourceSegmentId, string $name, array $leadIds, string $requestId): array
    {
        [$actor, $source] = $this->segmentAccess($sessionId, $sourceSegmentId, 'manage');
        if ($source->segment_type !== 'dynamic') {
            throw ResourceDomainException::rule('A static snapshot must be created from a dynamic segment.');
        }
        $leadIds = $this->normalizeLeadIds($leadIds);
        $name = trim($name);
        if ($name === '') {
            throw ValidationException::withMessages(['name' => ['Nazwa migawki jest wymagana.']]);
        }
        $organizationId = $actor['organization_id'];
        $criteria = json_decode((string) $source->criteria, true, 512, JSON_THROW_ON_ERROR);
        $timezone = (string) DB::table('organizations')->where('id', $organizationId)->value('timezone');

        return DB::transaction(function () use ($actor, $source, $organizationId, $name, $leadIds, $requestId, $criteria, $timezone): array {
            DB::table('organizations')->where('id', $organizationId)->lockForUpdate()->firstOrFail();
            $lockedSource = DB::table('sales_crm_segments')->where('organization_id', $organizationId)
                ->where('id', $source->id)->whereNull('archived_at')->lockForUpdate()->first();
            if ($lockedSource === null || (int) $lockedSource->version !== (int) $source->version) {
                throw ResourceDomainException::conflict('The source segment changed before the snapshot was captured.');
            }
            $members = $this->dynamicQuery($organizationId, $criteria, $timezone, CarbonImmutable::now('UTC'))
                ->whereIn('id', $leadIds)->orderBy('id')->lockForUpdate()->get(['id', 'version']);
            if ($members->count() !== count($leadIds)) {
                throw ResourceDomainException::conflict('Selected leads no longer belong to the dynamic segment.');
            }
            $byId = [];
            foreach ($members as $member) {
                $byId[(string) $member->id] = (int) $member->version;
            }
            if (DB::table('sales_crm_segments')->where('organization_id', $organizationId)
                ->where('owner_membership_id', $actor['id'])->whereNull('archived_at')
                ->whereRaw('lower(name) = ?', [mb_strtolower($name)])->exists()) {
                throw ResourceDomainException::conflict('A segment with this name already exists for this member.');
            }

            $id = (string) Str::uuid7();
            $now = now();
            DB::table('sales_crm_segments')->insert([
                'id' => $id,
                'organization_id' => $organizationId,
                'owner_membership_id' => $actor['id'],
                'created_by_membership_id' => $actor['id'],
                'name' => $name,
                'segment_type' => 'snapshot',
                'criteria' => null,
                'source_segment_id' => $source->id,
                'version' => 1,
                'archived_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            foreach ($leadIds as $position => $leadId) {
                DB::table('sales_crm_segment_members')->insert([
                    'id' => (string) Str::uuid7(),
                    'organization_id' => $organizationId,
                    'segment_id' => $id,
                    'sales_lead_id' => $leadId,
                    'lead_version_at_snapshot' => $byId[$leadId],
                    'position' => $position + 1,
                    'captured_at' => $now,
                ]);
            }
            $this->audit->recordOrganizationEvent(
                $organizationId, $actor['id'], $actor['user_id'],
                'sales_segment.snapshot_created', 'sales_crm_segment', $id, $requestId,
                ['state' => 'absent'],
                ['state' => 'active', 'fields' => ['source_segment_id' => (string) $source->id, 'member_count' => count($leadIds), 'lead_ids_hash' => substr(hash('sha256', implode(',', $leadIds)), 0, 32)]],
            );

            return $this->presentSegment(DB::table('sales_crm_segments')->where('organization_id', $organizationId)->where('id', $id)->firstOrFail());
        });
    }

    /** @return array<string,mixed> */
    public function leads(string $sessionId, string $segmentId, int $page, int $perPage): array
    {
        [$actor, $segment] = $this->segmentAccess($sessionId, $segmentId, 'view');
        $organizationId = $actor['organization_id'];
        $timezone = (string) DB::table('organizations')->where('id', $organizationId)->value('timezone');
        $asOf = CarbonImmutable::now('UTC');

        if ($segment->segment_type === 'dynamic') {
            $query = $this->dynamicQuery($organizationId, json_decode((string) $segment->criteria, true, 512, JSON_THROW_ON_ERROR), $timezone, $asOf);
            $total = (clone $query)->count();
            $rows = $query->orderByDesc('created_at')->orderBy('id')->forPage($page, $perPage)->get();
            $versions = [];
            foreach ($rows as $row) {
                $versions[(string) $row->id] = null;
            }
        } else {
            $base = DB::table('sales_crm_segment_members as sm')
                ->join('sales_leads as l', function ($join): void {
                    $join->on('l.organization_id', '=', 'sm.organization_id')->on('l.id', '=', 'sm.sales_lead_id');
                })
                ->where('sm.organization_id', $organizationId)
                ->where('sm.segment_id', $segmentId);
            $total = (clone $base)->count();
            $rows = $base->orderBy('sm.position')->orderBy('sm.sales_lead_id')->forPage($page, $perPage)
                ->get(['l.*', 'sm.lead_version_at_snapshot']);
            $versions = [];
            foreach ($rows as $row) {
                $versions[(string) $row->id] = (int) $row->lead_version_at_snapshot;
            }
        }

        return [
            'data' => $this->presentLeadSummaries($organizationId, array_values($rows->all()), $versions),
            'meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => max(1, (int) ceil($total / $perPage)),
                'timezone' => $timezone,
                'as_of' => $asOf->toIso8601String(),
                'segment_version' => (int) $segment->version,
            ],
        ];
    }

    /** @return array<string,mixed> */
    public function rename(string $sessionId, string $segmentId, string $name, int $expectedVersion, string $requestId): array
    {
        [$actor, $segment] = $this->segmentAccess($sessionId, $segmentId, 'manage');
        $name = trim($name);
        if ($name === '') {
            throw ValidationException::withMessages(['name' => ['Nazwa segmentu jest wymagana.']]);
        }

        return DB::transaction(function () use ($actor, $segmentId, $name, $expectedVersion, $requestId): array {
            $organizationId = $actor['organization_id'];
            $row = DB::table('sales_crm_segments')->where('organization_id', $organizationId)
                ->where('id', $segmentId)->whereNull('archived_at')->lockForUpdate()->first();
            if ($row === null) {
                throw ResourceDomainException::notFound();
            }
            if ((int) $row->version !== $expectedVersion) {
                throw ResourceDomainException::conflict('The segment changed since it was loaded.');
            }
            if (DB::table('sales_crm_segments')->where('organization_id', $organizationId)
                ->where('owner_membership_id', $row->owner_membership_id)->whereNull('archived_at')
                ->where('id', '<>', $segmentId)->whereRaw('lower(name) = ?', [mb_strtolower($name)])->exists()) {
                throw ResourceDomainException::conflict('A segment with this name already exists for this member.');
            }
            DB::table('sales_crm_segments')->where('organization_id', $organizationId)->where('id', $segmentId)->update([
                'name' => $name,
                'version' => $expectedVersion + 1,
                'updated_at' => now(),
            ]);
            $this->audit->recordOrganizationEvent(
                $organizationId, $actor['id'], $actor['user_id'],
                'sales_segment.renamed', 'sales_crm_segment', $segmentId, $requestId,
                ['fields' => ['name' => (string) $row->name], 'version' => $expectedVersion],
                ['fields' => ['name' => $name], 'version' => $expectedVersion + 1],
            );

            return $this->presentSegment(DB::table('sales_crm_segments')->where('organization_id', $organizationId)->where('id', $segmentId)->firstOrFail());
        });
    }

    /** @return array<string,mixed> */
    public function archive(string $sessionId, string $segmentId, int $expectedVersion, string $requestId): array
    {
        [$actor, $segment] = $this->segmentAccess($sessionId, $segmentId, 'manage');

        return DB::transaction(function () use ($actor, $segmentId, $expectedVersion, $requestId): array {
            $organizationId = $actor['organization_id'];
            $row = DB::table('sales_crm_segments')->where('organization_id', $organizationId)
                ->where('id', $segmentId)->whereNull('archived_at')->lockForUpdate()->first();
            if ($row === null) {
                throw ResourceDomainException::notFound();
            }
            if ((int) $row->version !== $expectedVersion) {
                throw ResourceDomainException::conflict('The segment changed since it was loaded.');
            }
            $now = now();
            DB::table('sales_crm_segments')->where('organization_id', $organizationId)->where('id', $segmentId)->update([
                'archived_at' => $now,
                'version' => $expectedVersion + 1,
                'updated_at' => $now,
            ]);
            $this->audit->recordOrganizationEvent(
                $organizationId, $actor['id'], $actor['user_id'],
                'sales_segment.archived', 'sales_crm_segment', $segmentId, $requestId,
                ['state' => 'active', 'fields' => ['name' => (string) $row->name], 'version' => $expectedVersion],
                ['state' => 'archived', 'fields' => ['name' => (string) $row->name], 'version' => $expectedVersion + 1],
            );

            return ['id' => $segmentId, 'archived_at' => CarbonImmutable::parse($now)->utc()->toIso8601String(), 'version' => $expectedVersion + 1];
        });
    }

    /** @param  list<string>  $leadIds
     * @param  array<string,mixed>  $payload
     * @return array<string,mixed>
     */
    public function preview(string $sessionId, string $segmentId, string $action, array $leadIds, array $payload, string $idempotencyKey): array
    {
        [$actor, $segment] = $this->segmentAccess($sessionId, $segmentId, 'execute');
        $organizationId = $actor['organization_id'];
        $leadIds = $this->normalizeLeadIds($leadIds);
        $payload = $this->normalizeActionPayload($sessionId, $organizationId, $action, $payload);
        $this->authorizeAction($sessionId, $organizationId, $action);
        $rows = $this->selectedSegmentLeads($organizationId, $segment, $leadIds);
        $byId = [];
        foreach ($rows as $row) {
            $byId[(string) $row->id] = $row;
        }

        $items = [];
        $blocked = [];
        foreach ($leadIds as $leadId) {
            $row = $byId[$leadId] ?? null;
            $reason = $row === null ? 'not_in_segment' : $this->actionBlockReason($organizationId, $row, $action, $payload);
            $item = $row === null
                ? ['id' => $leadId, 'eligible' => false, 'reason' => $reason]
                : $this->previewItem($row, $reason === null, $reason);
            $items[] = $item;
            if ($reason !== null) {
                $blocked[] = $item;
            }
        }

        if ($blocked !== []) {
            return [
                'can_execute' => false,
                'count' => count($leadIds),
                'eligible_count' => count($leadIds) - count($blocked),
                'blocked' => $blocked,
                'items' => $items,
                'preview_token' => null,
                'expires_in_seconds' => 300,
            ];
        }

        $claims = [
            'organization_id' => $organizationId,
            'actor_membership_id' => $actor['id'],
            'segment_id' => $segmentId,
            'segment_version' => (int) $segment->version,
            'action' => $action,
            'payload' => $payload,
            'idempotency_key' => $idempotencyKey,
            'lead_versions' => array_map(static fn (string $id): array => [
                'lead_id' => $id,
                'version' => (int) $byId[$id]->version,
            ], $leadIds),
            'expires_at' => time() + 300,
        ];
        $token = Crypt::encryptString(json_encode($claims, JSON_THROW_ON_ERROR));

        return [
            'can_execute' => true,
            'count' => count($leadIds),
            'eligible_count' => count($leadIds),
            'blocked' => [],
            'items' => $items,
            'preview_token' => $token,
            'expires_in_seconds' => 300,
        ];
    }

    /** @return array<string,mixed> */
    public function execute(
        string $sessionId,
        string $segmentId,
        string $previewToken,
        int $confirmedCount,
        string $idempotencyKey,
        string $requestId,
    ): array {
        try {
            $claims = json_decode(Crypt::decryptString($previewToken), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw ResourceDomainException::conflict('The bulk-action preview is invalid or expired.');
        }
        if (! is_array($claims)
            || ($claims['segment_id'] ?? null) !== $segmentId
            || ! is_string($claims['organization_id'] ?? null)
            || ! is_string($claims['actor_membership_id'] ?? null)
            || ! is_string($claims['action'] ?? null)
            || ! is_array($claims['payload'] ?? null)
            || ! is_array($claims['lead_versions'] ?? null)
            || ! is_string($claims['idempotency_key'] ?? null)
            || ! is_int($claims['segment_version'] ?? null)
            || ! is_int($claims['expires_at'] ?? null)
            || $claims['expires_at'] < time()) {
            throw ResourceDomainException::conflict('The bulk-action preview is invalid or expired.');
        }

        [$actor, $segment] = $this->segmentAccess($sessionId, $segmentId, 'execute');
        $organizationId = $actor['organization_id'];
        if ($claims['organization_id'] !== $organizationId || $claims['actor_membership_id'] !== $actor['id']
            || $claims['idempotency_key'] !== $idempotencyKey || $claims['segment_version'] !== (int) $segment->version) {
            throw ResourceDomainException::notFound();
        }
        /** @var list<string> $leadIds */
        $leadIds = [];
        $versions = [];
        foreach ($claims['lead_versions'] as $entry) {
            if (! is_array($entry) || ! is_string($entry['lead_id'] ?? null) || ! is_int($entry['version'] ?? null)) {
                throw ResourceDomainException::conflict('The bulk-action preview is invalid.');
            }
            $leadIds[] = $entry['lead_id'];
            $versions[$entry['lead_id']] = $entry['version'];
        }
        $leadIds = $this->normalizeLeadIds($leadIds);
        if ($confirmedCount !== count($leadIds) || count($leadIds) === 0 || count($leadIds) > self::MAX_BATCH) {
            throw ResourceDomainException::conflict('The confirmation count does not match the reviewed selection.');
        }
        $action = $claims['action'];
        $payload = $this->normalizeActionPayload($sessionId, $organizationId, $action, $claims['payload']);

        return DB::transaction(function () use (
            $sessionId, $segmentId, $actor, $organizationId, $leadIds, $versions, $claims,
            $action, $payload, $idempotencyKey, $requestId, $confirmedCount,
        ): array {
            [$currentActor, $currentSegment] = $this->segmentAccess($sessionId, $segmentId, 'execute');
            if ($currentActor['id'] !== $actor['id']) {
                throw ResourceDomainException::notFound();
            }
            $lockedSegment = DB::table('sales_crm_segments')->where('organization_id', $organizationId)
                ->where('id', $segmentId)->whereNull('archived_at')->lockForUpdate()->first();
            if ($lockedSegment === null || (int) $lockedSegment->version !== (int) $claims['segment_version']
                || (int) $lockedSegment->version !== (int) $currentSegment->version) {
                throw ResourceDomainException::conflict('The segment changed after the bulk-action preview.');
            }

            $rows = DB::table('sales_leads')->where('organization_id', $organizationId)
                ->whereIn('id', $leadIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($rows->count() !== count($leadIds)) {
                throw ResourceDomainException::conflict('A selected lead is no longer available.');
            }
            $currentSegmentMembers = $this->selectedSegmentLeads($organizationId, $lockedSegment, $leadIds);
            $memberIds = array_fill_keys($currentSegmentMembers->pluck('id')->map(static fn ($id): string => (string) $id)->all(), true);
            $this->authorizeAction($sessionId, $organizationId, $action);

            foreach ($leadIds as $leadId) {
                $row = $rows->get($leadId);
                if ($row === null || ! isset($memberIds[$leadId]) || (int) $row->version !== $versions[$leadId]) {
                    throw ResourceDomainException::conflict('A selected lead changed or no longer belongs to this segment. No records were changed.');
                }
                $reason = $this->actionBlockReason($organizationId, $row, $action, $payload);
                if ($reason !== null) {
                    throw ResourceDomainException::conflict('A selected lead is no longer eligible: '.$reason.'. No records were changed.');
                }
            }

            $results = [];
            foreach ($leadIds as $leadId) {
                $expectedTag = '"v'.$versions[$leadId].'"';
                $result = match ($action) {
                    'assign_owner' => $this->leads->assign($sessionId, $leadId, $payload['assigned_membership_id'], $requestId, $expectedTag),
                    'create_task' => $this->leads->createTask($sessionId, $leadId, [
                        'title' => $payload['title'],
                        'due_at' => $payload['due_at_utc'],
                        'assigned_membership_id' => $payload['assigned_membership_id'],
                    ], $requestId),
                    'append_note' => $this->notes->addNote($sessionId, 'sales_lead', $leadId, $payload['body'], $requestId),
                    'transition_stage' => $this->leads->transition($sessionId, $leadId, $payload['target_status'], null, $requestId, $expectedTag),
                    'add_tag' => $this->addTag($actor, $leadId, $payload['label'], $requestId),
                    'remove_tag' => $this->removeTag($actor, $leadId, $payload['tag_id'], $requestId),
                    default => throw ResourceDomainException::rule('Unsupported bulk action.'),
                };
                $currentVersion = (int) DB::table('sales_leads')->where('organization_id', $organizationId)->where('id', $leadId)->value('version');
                $results[] = [
                    'lead_id' => $leadId,
                    'version' => $currentVersion,
                    'result_id' => (string) ($result['id'] ?? $result['tag_id'] ?? $leadId),
                ];
            }

            $batchId = (string) Str::uuid7();
            $executedAt = now();
            $report = [
                'batch_id' => $batchId,
                'segment_id' => $segmentId,
                'action' => $action,
                'count' => $confirmedCount,
                'results' => $results,
                'executed_at' => CarbonImmutable::parse($executedAt)->utc()->toIso8601String(),
                'atomic' => true,
            ];
            DB::table('sales_crm_segment_action_batches')->insert([
                'id' => $batchId,
                'organization_id' => $organizationId,
                'segment_id' => $segmentId,
                'actor_membership_id' => $actor['id'],
                'action_type' => $action,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'lead_ids' => json_encode($leadIds, JSON_THROW_ON_ERROR),
                'result' => json_encode($report, JSON_THROW_ON_ERROR),
                'idempotency_key' => $idempotencyKey,
                'request_id' => $requestId,
                'executed_at' => $executedAt,
            ]);
            $this->audit->recordOrganizationEvent(
                $organizationId, $actor['id'], $actor['user_id'],
                'sales_segment.bulk_action.executed', 'sales_crm_segment_action_batch', $batchId, $requestId,
                ['state' => 'absent'],
                ['state' => 'completed', 'fields' => [
                    'segment_id' => $segmentId,
                    'action' => $action,
                    'lead_ids_hash' => substr(hash('sha256', implode(',', $leadIds)), 0, 32),
                    'count' => $confirmedCount,
                    'payload_hash' => substr(hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)), 0, 32),
                ]],
            );

            return $report;
        });
    }

    /** @return array<string,mixed> */
    private function presentSegment(\stdClass $row): array
    {
        return [
            'id' => (string) $row->id,
            'owner_membership_id' => (string) $row->owner_membership_id,
            'name' => (string) $row->name,
            'type' => (string) $row->segment_type,
            'criteria' => $row->criteria === null ? null : json_decode((string) $row->criteria, true, 512, JSON_THROW_ON_ERROR),
            'source_segment_id' => $row->source_segment_id === null ? null : (string) $row->source_segment_id,
            'version' => (int) $row->version,
            'archived_at' => $row->archived_at === null ? null : CarbonImmutable::parse($row->archived_at)->utc()->toIso8601String(),
            'updated_at' => CarbonImmutable::parse($row->updated_at)->utc()->toIso8601String(),
            'member_count' => $this->segmentCount((string) $row->organization_id, (string) $row->id, (string) $row->segment_type, $row->criteria),
        ];
    }

    /** @return array{0:Actor,1:\stdClass} */
    private function segmentAccess(string $sessionId, string $segmentId, string $mode): array
    {
        $membership = $this->tenant->activeMembershipForSession($sessionId);
        $organizationId = $membership['organization_id'];
        $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.view');
        $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'sales_segments.view');
        $segment = DB::table('sales_crm_segments')->where('organization_id', $organizationId)
            ->where('id', $segmentId)->whereNull('archived_at')->first();
        if ($segment === null) {
            throw ResourceDomainException::notFound();
        }
        $owns = (string) $segment->owner_membership_id === (string) $membership['id'];
        if (! $owns) {
            try {
                $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'sales_segments.view_all');
            } catch (AuthorizationException) {
                throw ResourceDomainException::notFound();
            }
        }

        if ($mode === 'manage') {
            if (! $this->hasPermission($sessionId, $organizationId, $owns ? 'sales_segments.manage' : 'sales_segments.manage_all')
                && ! ($owns && $this->hasPermission($sessionId, $organizationId, 'sales_segments.manage_all'))) {
                $this->tenant->requireOrganizationPermission($sessionId, $organizationId, $owns ? 'sales_segments.manage' : 'sales_segments.manage_all');
            }
        } elseif ($mode === 'execute') {
            if (! $this->hasPermission($sessionId, $organizationId, $owns ? 'sales_segment_actions.execute' : 'sales_segment_actions.execute_all')
                && ! ($owns && $this->hasPermission($sessionId, $organizationId, 'sales_segment_actions.execute_all'))) {
                $this->tenant->requireOrganizationPermission($sessionId, $organizationId, $owns ? 'sales_segment_actions.execute' : 'sales_segment_actions.execute_all');
            }
        }

        return [$membership, $segment];
    }

    private function hasPermission(string $sessionId, string $organizationId, string $permission): bool
    {
        try {
            $this->tenant->requireOrganizationPermission($sessionId, $organizationId, $permission);

            return true;
        } catch (AuthorizationException) {
            return false;
        }
    }

    /** @param array<string,mixed> $criteria
     * @return array<string,mixed>
     */
    private function normalizeCriteria(string $organizationId, array $criteria): array
    {
        $allowed = ['q', 'statuses', 'assigned_membership_id', 'overdue', 'source_code', 'created_from', 'created_to', 'requested_category_id', 'preferred_contact_channel'];
        if (array_diff(array_keys($criteria), $allowed) !== []) {
            throw ValidationException::withMessages(['criteria' => ['Segment criteria contains unsupported fields.']]);
        }
        $data = Validator::make($criteria, [
            'q' => ['sometimes', 'nullable', 'string', 'max:120'],
            'statuses' => ['sometimes', 'array', 'max:7'],
            'statuses.*' => ['string', 'distinct', 'in:new,contacted,qualified,offer_sent,enrolled,lost,withdrawn'],
            'assigned_membership_id' => ['sometimes', 'nullable', 'uuid'],
            'overdue' => ['sometimes', 'nullable', 'boolean'],
            'source_code' => ['sometimes', 'nullable', 'string', 'max:40'],
            'created_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'created_to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'requested_category_id' => ['sometimes', 'nullable', 'uuid'],
            'preferred_contact_channel' => ['sometimes', 'nullable', 'in:phone,email,sms'],
        ])->validate();

        $from = $data['created_from'] ?? null;
        $to = $data['created_to'] ?? null;
        if (is_string($from) && is_string($to) && $to < $from) {
            throw ValidationException::withMessages(['created_to' => ['The end date must be on or after the start date.']]);
        }
        if (is_string($data['assigned_membership_id'] ?? null)
            && ! DB::table('organization_memberships')->where('organization_id', $organizationId)
                ->where('id', $data['assigned_membership_id'])->where('status', 'active')->exists()) {
            throw ValidationException::withMessages(['assigned_membership_id' => ['Choose an active member of this OSK.']]);
        }
        if (is_string($data['requested_category_id'] ?? null)
            && ! DB::table('driving_categories')->where('id', $data['requested_category_id'])->exists()) {
            throw ValidationException::withMessages(['requested_category_id' => ['Choose a known driving category.']]);
        }

        return array_filter($data, static fn ($value): bool => $value !== null && $value !== '' && $value !== []);
    }

    /** @param array<string,mixed> $criteria */
    private function dynamicQuery(string $organizationId, array $criteria, string $timezone, CarbonImmutable $asOf): Builder
    {
        $query = DB::table('sales_leads')->where('organization_id', $organizationId)
            ->whereNull('archived_at')->whereNull('anonymized_at');
        if (is_string($criteria['q'] ?? null) && trim($criteria['q']) !== '') {
            PersonSearch::apply($query, trim($criteria['q']), true);
        }
        if (is_array($criteria['statuses'] ?? null) && $criteria['statuses'] !== []) {
            $query->whereIn('status', $criteria['statuses']);
        }
        if (is_string($criteria['assigned_membership_id'] ?? null)) {
            $query->where('assigned_membership_id', $criteria['assigned_membership_id']);
        }
        if (($criteria['overdue'] ?? null) === true) {
            $query->where('status', '<>', 'withdrawn')->whereNotNull('next_follow_up_at')
                ->where('next_follow_up_at', '<', $asOf->toIso8601String());
        } elseif (($criteria['overdue'] ?? null) === false) {
            $query->where('status', '<>', 'withdrawn')->where(function (Builder $builder) use ($asOf): void {
                $builder->whereNull('next_follow_up_at')->orWhere('next_follow_up_at', '>=', $asOf->toIso8601String());
            });
        }
        if (is_string($criteria['source_code'] ?? null) && trim($criteria['source_code']) !== '') {
            $query->whereRaw("LOWER(COALESCE(source_code, '')) = ?", [mb_strtolower(trim($criteria['source_code']))]);
        }
        if (is_string($criteria['created_from'] ?? null)) {
            $start = CarbonImmutable::parse($criteria['created_from'], $timezone)->startOfDay();
            $query->where('created_at', '>=', $start->utc()->toIso8601String());
        }
        if (is_string($criteria['created_to'] ?? null)) {
            $end = CarbonImmutable::parse($criteria['created_to'], $timezone)->startOfDay()->addDay();
            $query->where('created_at', '<', $end->utc()->toIso8601String());
        }
        if (is_string($criteria['requested_category_id'] ?? null)) {
            $query->where('requested_category_id', $criteria['requested_category_id']);
        }
        if (is_string($criteria['preferred_contact_channel'] ?? null)) {
            $query->where('preferred_contact_channel', $criteria['preferred_contact_channel']);
        }

        return $query;
    }

    /**
     * @param  list<\stdClass>  $rows
     * @param  array<string,int|null>  $snapshotVersions
     * @return list<array<string,mixed>>
     */
    private function presentLeadSummaries(string $organizationId, array $rows, array $snapshotVersions): array
    {
        $ids = array_map(static fn ($row): string => (string) $row->id, $rows);
        $tags = [];
        if ($ids !== []) {
            $tagRows = DB::table('sales_lead_tag_assignments as a')
                ->join('sales_lead_tags as t', function ($join): void {
                    $join->on('t.organization_id', '=', 'a.organization_id')->on('t.id', '=', 'a.tag_id');
                })
                ->where('a.organization_id', $organizationId)->whereIn('a.sales_lead_id', $ids)
                ->whereNull('a.removed_at')->whereNull('t.archived_at')
                ->orderBy('t.normalized_label')->get(['a.sales_lead_id', 't.id', 't.label']);
            foreach ($tagRows as $tag) {
                $tags[(string) $tag->sales_lead_id][] = ['id' => (string) $tag->id, 'label' => (string) $tag->label];
            }
        }

        $result = [];
        foreach ($rows as $row) {
            $id = (string) $row->id;
            $result[] = [
                'id' => $id,
                'first_name' => (string) $row->first_name,
                'last_name' => (string) $row->last_name,
                // Stable display contract consumed by office segment previews and
                // other projections; do not make callers reconstruct labels.
                'label' => trim((string) $row->first_name.' '.(string) $row->last_name),
                'status' => (string) $row->status,
                'assigned_membership_id' => $row->assigned_membership_id === null ? null : (string) $row->assigned_membership_id,
                'version' => (int) $row->version,
                'created_at' => CarbonImmutable::parse($row->created_at)->utc()->toIso8601String(),
                'updated_at' => CarbonImmutable::parse($row->updated_at)->utc()->toIso8601String(),
                'archived' => $row->archived_at !== null,
                'anonymized' => $row->anonymized_at !== null,
                'snapshot_version' => $snapshotVersions[$id] ?? null,
                'tags' => $tags[$id] ?? [],
            ];
        }

        return $result;
    }

    /** @param array<mixed> $leadIds
     * @return list<string>
     */
    private function normalizeLeadIds(array $leadIds): array
    {
        if ($leadIds === [] || count($leadIds) > self::MAX_BATCH) {
            throw ValidationException::withMessages(['lead_ids' => ['Select between 1 and 50 leads.']]);
        }
        foreach ($leadIds as $id) {
            if (! is_string($id) || ! Str::isUuid($id)) {
                throw ValidationException::withMessages(['lead_ids' => ['Every selected lead ID must be a UUID.']]);
            }
        }
        $unique = array_values(array_unique($leadIds));
        if (count($unique) !== count($leadIds)) {
            throw ValidationException::withMessages(['lead_ids' => ['Duplicate lead IDs are not allowed.']]);
        }

        return $unique;
    }

    /** @param list<string> $leadIds
     * @return Collection<int,\stdClass>
     */
    private function selectedSegmentLeads(string $organizationId, \stdClass $segment, array $leadIds): Collection
    {
        if ($segment->segment_type === 'snapshot') {
            return DB::table('sales_crm_segment_members as sm')
                ->join('sales_leads as l', function ($join): void {
                    $join->on('l.organization_id', '=', 'sm.organization_id')->on('l.id', '=', 'sm.sales_lead_id');
                })
                ->where('sm.organization_id', $organizationId)->where('sm.segment_id', $segment->id)
                ->whereIn('sm.sales_lead_id', $leadIds)->get(['l.*', 'sm.lead_version_at_snapshot']);
        }

        $timezone = (string) DB::table('organizations')->where('id', $organizationId)->value('timezone');
        $criteria = json_decode((string) $segment->criteria, true, 512, JSON_THROW_ON_ERROR);

        return $this->dynamicQuery($organizationId, $criteria, $timezone, CarbonImmutable::now('UTC'))
            ->whereIn('id', $leadIds)->get();
    }

    private function authorizeAction(string $sessionId, string $organizationId, string $action): void
    {
        match ($action) {
            'assign_owner' => $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.assign'),
            'create_task' => $this->requireTaskPermissions($sessionId, $organizationId),
            'add_tag', 'remove_tag' => $this->requireTagPermissions($sessionId, $organizationId),
            'append_note' => $this->requireNotePermissions($sessionId, $organizationId),
            'transition_stage' => $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.transition'),
            default => throw ResourceDomainException::rule('Unsupported bulk action.'),
        };
    }

    private function requireTaskPermissions(string $sessionId, string $organizationId): void
    {
        $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'sales_lead_tasks.view');
        $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'sales_lead_tasks.manage');
    }

    private function requireTagPermissions(string $sessionId, string $organizationId): void
    {
        $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'sales_lead_tags.manage');
        $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.edit');
    }

    private function requireNotePermissions(string $sessionId, string $organizationId): void
    {
        $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'crm_notes.manage');
        $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.edit');
    }

    /** @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function normalizeActionPayload(string $sessionId, string $organizationId, string $action, array $payload): array
    {
        $rules = match ($action) {
            'assign_owner' => ['assigned_membership_id' => ['required', 'uuid']],
            'create_task' => [
                'title' => ['required', 'string', 'min:1', 'max:160'],
                'due_at' => ['sometimes', 'date'],
                'due_at_utc' => ['sometimes', 'date'],
                'assigned_membership_id' => ['required', 'uuid'],
            ],
            'add_tag' => [
                'label' => ['required', 'string', 'min:1', 'max:40'],
                'normalized_label' => ['sometimes', 'string', 'min:1', 'max:40'],
            ],
            'remove_tag' => ['tag_id' => ['required', 'uuid']],
            'append_note' => ['body' => ['required', 'string', 'min:1', 'max:5000', 'not_regex:/^\s*$/u']],
            'transition_stage' => ['target_status' => ['required', 'in:contacted,qualified,offer_sent']],
            default => throw ResourceDomainException::rule('Unsupported bulk action.'),
        };
        $allowed = array_keys($rules);
        if (array_diff(array_keys($payload), $allowed) !== []) {
            throw ValidationException::withMessages(['payload' => ['Bulk action payload contains unsupported fields.']]);
        }
        $input = Validator::make($payload, $rules)->validate();

        if (isset($input['assigned_membership_id'])
            && ! DB::table('organization_memberships')->where('organization_id', $organizationId)
                ->where('id', $input['assigned_membership_id'])->where('status', 'active')->exists()) {
            throw ValidationException::withMessages(['assigned_membership_id' => ['Choose an active member of this OSK.']]);
        }
        if ($action === 'create_task') {
            if (is_string($input['due_at_utc'] ?? null)) {
                if (isset($input['due_at'])) {
                    throw ValidationException::withMessages(['due_at' => ['Provide one task deadline representation only.']]);
                }
                $input['due_at_utc'] = CarbonImmutable::parse($input['due_at_utc'])->utc()->toIso8601String();
            } else {
                $timezone = (string) DB::table('organizations')->where('id', $organizationId)->value('timezone');
                $input['due_at_utc'] = OrganizationLocalDateTime::toUtc((string) ($input['due_at'] ?? ''), $timezone);
            }
            if ($input['due_at_utc'] === null || CarbonImmutable::parse($input['due_at_utc'])->lessThanOrEqualTo(CarbonImmutable::now('UTC'))) {
                throw ValidationException::withMessages(['due_at' => ['Choose a future OSK-local task deadline.']]);
            }
            unset($input['due_at']);
        }
        if ($action === 'add_tag') {
            $input['label'] = trim($input['label']);
            if ($input['label'] === '') {
                throw ValidationException::withMessages(['label' => ['Tag label is required.']]);
            }
            $normalized = mb_strtolower($input['label']);
            if (isset($input['normalized_label']) && $input['normalized_label'] !== $normalized) {
                throw ValidationException::withMessages(['label' => ['Tag normalization does not match the label.']]);
            }
            $input['normalized_label'] = $normalized;
        }
        if ($action === 'append_note') {
            $input['body'] = trim($input['body']);
        }
        if ($action === 'remove_tag'
            && ! DB::table('sales_lead_tags')->where('organization_id', $organizationId)
                ->where('id', $input['tag_id'])->whereNull('archived_at')->exists()) {
            throw ResourceDomainException::notFound();
        }

        return $input;
    }

    /** @param array<string,mixed> $payload */
    private function actionBlockReason(string $organizationId, \stdClass $lead, string $action, array $payload): ?string
    {
        if ($lead->archived_at !== null || $lead->anonymized_at !== null) {
            return 'lead_archived_or_anonymized';
        }
        if ($action === 'create_task' && in_array((string) $lead->status, ['lost', 'withdrawn', 'enrolled'], true)) {
            return 'lead_closed';
        }
        if ($action === 'add_tag') {
            $tag = DB::table('sales_lead_tags')->where('organization_id', $organizationId)
                ->where('normalized_label', $payload['normalized_label'])->whereNull('archived_at')->first();
            if ($tag !== null && DB::table('sales_lead_tag_assignments')->where('organization_id', $organizationId)
                ->where('sales_lead_id', $lead->id)->where('tag_id', $tag->id)->whereNull('removed_at')->exists()) {
                return 'tag_already_assigned';
            }
        }
        if ($action === 'remove_tag' && ! DB::table('sales_lead_tag_assignments')->where('organization_id', $organizationId)
            ->where('sales_lead_id', $lead->id)->where('tag_id', $payload['tag_id'])->whereNull('removed_at')->exists()) {
            return 'tag_not_assigned';
        }
        if ($action === 'transition_stage'
            && ! in_array($payload['target_status'], self::STAGE_TRANSITIONS[(string) $lead->status] ?? [], true)) {
            return 'stage_transition_not_allowed';
        }

        return null;
    }

    /** @return array<string,mixed> */
    private function previewItem(\stdClass $row, bool $eligible, ?string $reason): array
    {
        return [
            'id' => (string) $row->id,
            'name' => trim((string) $row->first_name.' '.(string) $row->last_name),
            'status' => (string) $row->status,
            'version' => (int) $row->version,
            'eligible' => $eligible,
            'reason' => $reason,
        ];
    }

    /** @return array<string,mixed> */
    /** @param Actor $actor
     * @return array<string,mixed>
     */
    private function addTag(array $actor, string $leadId, string $label, string $requestId): array
    {
        $organizationId = $actor['organization_id'];
        $lead = DB::table('sales_leads')->where('organization_id', $organizationId)->where('id', $leadId)->lockForUpdate()->first();
        if ($lead === null || $lead->archived_at !== null || $lead->anonymized_at !== null) {
            throw ResourceDomainException::notFound();
        }
        $normalized = mb_strtolower(trim($label));
        $tag = DB::table('sales_lead_tags')->where('organization_id', $organizationId)
            ->where('normalized_label', $normalized)->whereNull('archived_at')->lockForUpdate()->first();
        if ($tag === null) {
            $tagId = (string) Str::uuid7();
            $now = now();
            DB::table('sales_lead_tags')->insert([
                'id' => $tagId,
                'organization_id' => $organizationId,
                'label' => trim($label),
                'normalized_label' => $normalized,
                'created_by_membership_id' => $actor['id'],
                'archived_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } else {
            $tagId = (string) $tag->id;
        }
        DB::table('sales_lead_tag_assignments')->insert([
            'id' => (string) Str::uuid7(),
            'organization_id' => $organizationId,
            'sales_lead_id' => $leadId,
            'tag_id' => $tagId,
            'assigned_by_membership_id' => $actor['id'],
            'created_at' => now(),
            'removed_by_membership_id' => null,
            'removed_at' => null,
        ]);
        $version = (int) $lead->version + 1;
        DB::table('sales_leads')->where('organization_id', $organizationId)->where('id', $leadId)->update([
            'version' => $version,
            'updated_at' => now(),
        ]);
        $this->audit->recordOrganizationEvent(
            $organizationId, $actor['id'], $actor['user_id'],
            'sales_lead.tag_assigned', 'sales_lead', $leadId, $requestId,
            ['fields' => ['tag_id' => null, 'version' => (int) $lead->version]],
            ['fields' => ['tag_id' => $tagId, 'tag_label' => trim($label), 'version' => $version]],
        );
        $this->recordTagLifecycleEvent($organizationId, $leadId, 'tag_added', $actor['id'], $requestId);

        return ['tag_id' => $tagId, 'id' => $tagId, 'version' => $version];
    }

    /** @return array<string,mixed> */
    /** @param Actor $actor
     * @return array<string,mixed>
     */
    private function removeTag(array $actor, string $leadId, string $tagId, string $requestId): array
    {
        $organizationId = $actor['organization_id'];
        $lead = DB::table('sales_leads')->where('organization_id', $organizationId)->where('id', $leadId)->lockForUpdate()->first();
        $assignment = DB::table('sales_lead_tag_assignments')->where('organization_id', $organizationId)
            ->where('sales_lead_id', $leadId)->where('tag_id', $tagId)->whereNull('removed_at')->lockForUpdate()->first();
        if ($lead === null || $lead->archived_at !== null || $lead->anonymized_at !== null || $assignment === null) {
            throw ResourceDomainException::notFound();
        }
        $now = now();
        DB::table('sales_lead_tag_assignments')->where('organization_id', $organizationId)->where('id', $assignment->id)->update([
            'removed_by_membership_id' => $actor['id'],
            'removed_at' => $now,
        ]);
        $version = (int) $lead->version + 1;
        DB::table('sales_leads')->where('organization_id', $organizationId)->where('id', $leadId)->update([
            'version' => $version,
            'updated_at' => $now,
        ]);
        $this->audit->recordOrganizationEvent(
            $organizationId, $actor['id'], $actor['user_id'],
            'sales_lead.tag_removed', 'sales_lead', $leadId, $requestId,
            ['fields' => ['tag_id' => $tagId, 'version' => (int) $lead->version]],
            ['fields' => ['tag_id' => null, 'version' => $version]],
        );
        $this->recordTagLifecycleEvent($organizationId, $leadId, 'tag_removed', $actor['id'], $requestId);

        return ['tag_id' => $tagId, 'id' => $tagId, 'version' => $version];
    }

    private function recordTagLifecycleEvent(string $organizationId, string $leadId, string $eventType, string $actorId, string $requestId): void
    {
        DB::table('sales_lead_lifecycle_events')->insert([
            'id' => (string) Str::uuid7(),
            'organization_id' => $organizationId,
            'sales_lead_id' => $leadId,
            'event_type' => $eventType,
            'from_status' => null,
            'to_status' => null,
            'actor_membership_id' => $actorId,
            'reason_code' => null,
            'request_id' => $requestId,
            'occurred_at' => now(),
        ]);
    }

    private function segmentCount(string $organizationId, string $segmentId, string $type, mixed $criteria): int
    {
        if ($type === 'snapshot') {
            return (int) DB::table('sales_crm_segment_members')->where('organization_id', $organizationId)->where('segment_id', $segmentId)->count();
        }
        $timezone = (string) DB::table('organizations')->where('id', $organizationId)->value('timezone');
        $decoded = is_string($criteria) ? json_decode($criteria, true, 512, JSON_THROW_ON_ERROR) : (array) $criteria;

        return (int) $this->dynamicQuery($organizationId, $decoded, $timezone, CarbonImmutable::now('UTC'))->count();
    }
}
