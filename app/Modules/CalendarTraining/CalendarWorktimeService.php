<?php

namespace App\Modules\CalendarTraining;

use App\Modules\AuditNotification\AtomicAuditOutbox;
use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\ResourcesCore\ResourceDomainException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

final class CalendarWorktimeService
{
    public function __construct(
        private readonly TenantAuthorizer $authorizer,
        private readonly AtomicAuditOutbox $auditOutbox,
        private readonly CalendarWorktimeFeatureAccess $featureAccess,
    ) {}

    /** @param array{staff_profile_id:string,starts_at:string,ends_at:string,break_minutes:int} $input
     *  @return array<string,mixed>
     */
    public function create(string $sessionId, array $input, string $requestId): array
    {
        $snapshot = $this->authorizer->activeMembershipForSession($sessionId);

        return DB::transaction(function () use ($sessionId, $snapshot, $input, $requestId): array {
            $actor = $this->authorizer->requireOrganizationPermission($sessionId, $snapshot['organization_id'], 'worktime.manage');
            $this->assertFeature($actor['organization_id']);
            $this->assertStaffVisible($actor['organization_id'], $input['staff_profile_id']);
            [$start, $end, $breakMinutes] = $this->validatedInterval($input['starts_at'], $input['ends_at'], $input['break_minutes']);
            $id = (string) Str::uuid7();
            $now = now();

            DB::table('work_time_entries')->insert([
                'id' => $id,
                'organization_id' => $actor['organization_id'],
                'staff_profile_id' => $input['staff_profile_id'],
                'starts_at' => $start,
                'ends_at' => $end,
                'break_minutes' => $breakMinutes,
                'status' => 'recorded',
                'version' => 1,
                'created_by_membership_id' => $actor['id'],
                'updated_by_membership_id' => $actor['id'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->audit($actor, 'worktime.entry.created', $id, null, [
                'fields' => ['staff_profile_id', 'starts_at', 'ends_at', 'break_minutes'],
                'state' => 'recorded',
                'membership_id' => $actor['id'],
            ], $requestId);

            return $this->present($actor['organization_id'], $id);
        });
    }

    /** @param array{starts_at:string,ends_at:string,break_minutes:int} $input
     *  @return array<string,mixed>
     */
    public function correct(string $sessionId, string $entryId, array $input, int $expectedVersion, string $requestId, string $reasonCode): array
    {
        $snapshot = $this->authorizer->activeMembershipForSession($sessionId);

        return DB::transaction(function () use ($sessionId, $snapshot, $entryId, $input, $expectedVersion, $requestId, $reasonCode): array {
            $actor = $this->authorizer->requireOrganizationPermission($sessionId, $snapshot['organization_id'], 'worktime.manage');
            $this->assertFeature($actor['organization_id']);
            $entry = DB::table('work_time_entries')->where('organization_id', $actor['organization_id'])
                ->where('id', $entryId)->lockForUpdate()->first();
            if ($entry === null) {
                throw ResourceDomainException::notFound('Work-time entry not found.');
            }
            $this->assertVersion((int) $entry->version, $expectedVersion);
            if ($entry->status !== 'recorded') {
                throw ResourceDomainException::conflict('Voided work-time entries are terminal and cannot be corrected.');
            }
            [$start, $end, $breakMinutes] = $this->validatedInterval($input['starts_at'], $input['ends_at'], $input['break_minutes']);
            $before = ['fields' => ['starts_at', 'ends_at', 'break_minutes'], 'state' => 'recorded', 'membership_id' => (string) $entry->updated_by_membership_id];
            $version = (int) $entry->version + 1;
            DB::table('work_time_entries')->where('organization_id', $actor['organization_id'])->where('id', $entryId)->update([
                'starts_at' => $start,
                'ends_at' => $end,
                'break_minutes' => $breakMinutes,
                'updated_by_membership_id' => $actor['id'],
                'version' => $version,
                'updated_at' => now(),
            ]);
            $this->audit($actor, 'worktime.entry.updated', $entryId, $before, [
                'fields' => ['starts_at', 'ends_at', 'break_minutes'],
                'state' => 'recorded',
                'membership_id' => $actor['id'],
            ], $requestId, $reasonCode);

            return $this->present($actor['organization_id'], $entryId);
        });
    }

    /** @return array<string,mixed> */
    public function void(string $sessionId, string $entryId, int $expectedVersion, string $requestId, string $reasonCode): array
    {
        $snapshot = $this->authorizer->activeMembershipForSession($sessionId);

        return DB::transaction(function () use ($sessionId, $snapshot, $entryId, $expectedVersion, $requestId, $reasonCode): array {
            $actor = $this->authorizer->requireOrganizationPermission($sessionId, $snapshot['organization_id'], 'worktime.manage');
            $this->assertFeature($actor['organization_id']);
            $entry = DB::table('work_time_entries')->where('organization_id', $actor['organization_id'])
                ->where('id', $entryId)->lockForUpdate()->first();
            if ($entry === null) {
                throw ResourceDomainException::notFound('Work-time entry not found.');
            }
            $this->assertVersion((int) $entry->version, $expectedVersion);
            if ($entry->status !== 'recorded') {
                throw ResourceDomainException::conflict('Work-time entry is already voided.');
            }
            $version = (int) $entry->version + 1;
            DB::table('work_time_entries')->where('organization_id', $actor['organization_id'])->where('id', $entryId)->update([
                'status' => 'voided',
                'voided_by_membership_id' => $actor['id'],
                'voided_at' => now(),
                'updated_by_membership_id' => $actor['id'],
                'version' => $version,
                'updated_at' => now(),
            ]);
            $this->audit($actor, 'worktime.entry.voided', $entryId,
                ['fields' => ['status'], 'state' => 'recorded', 'membership_id' => (string) $entry->updated_by_membership_id],
                ['fields' => ['status', 'voided_at'], 'state' => 'voided', 'membership_id' => $actor['id']],
                $requestId, $reasonCode);

            return $this->present($actor['organization_id'], $entryId);
        });
    }

    /** @return array{enabled:bool,can_view:bool,can_manage:bool} */
    public function access(string $sessionId): array
    {
        $membership = $this->authorizer->activeMembershipForSession($sessionId);
        $organizationId = $membership['organization_id'];
        if (! $this->featureAccess->isEnabledForOrganization($organizationId)) {
            return ['enabled' => false, 'can_view' => false, 'can_manage' => false];
        }
        $organizationScopes = $this->authorizer->grantedScopes($membership['id'], 'worktime.view.organization');
        $ownScopes = $this->authorizer->grantedScopes($membership['id'], 'worktime.view.own');
        $canViewOrganization = in_array('organization', $organizationScopes, true);
        $canViewOwn = in_array('own', $ownScopes, true)
            && DB::table('staff_membership_links')->where('organization_id', $organizationId)
                ->where('organization_membership_id', $membership['id'])->whereNull('unlinked_at')->exists();
        $manageScopes = $this->authorizer->grantedScopes($membership['id'], 'worktime.manage');
        $canManage = in_array('organization', $manageScopes, true);
        return ['enabled' => true, 'can_view' => $canViewOrganization || $canViewOwn, 'can_manage' => $canManage];
    }

    /** @param array{from:string,to:string,staff_id?:?string} $filters
     *  @return array<string,mixed>
     */
    public function list(string $sessionId, array $filters): array
    {
        $membership = $this->authorizer->activeMembershipForSession($sessionId);
        $organizationId = $membership['organization_id'];
        $this->assertFeature($organizationId);
        $own = $this->authorizer->grantedScopes($membership['id'], 'worktime.view.own');
        $organization = $this->authorizer->grantedScopes($membership['id'], 'worktime.view.organization');
        if (in_array('organization', $organization, true)) {
            $this->authorizer->requireOrganizationPermission($sessionId, $organizationId, 'worktime.view.organization');
        } elseif (in_array('own', $own, true)) {
            $this->assertOwnPermission($membership['id']);
            $filters['staff_id'] = $this->linkedStaffProfile($organizationId, $membership['id']);
        } else {
            throw new \Illuminate\Auth\Access\AuthorizationException('Work-time view permission denied.');
        }

        $from = CarbonImmutable::parse($filters['from']);
        $to = CarbonImmutable::parse($filters['to']);
        if ($to <= $from || $from->diffInDays($to) > 31) {
            throw ResourceDomainException::rule('Choose a positive work-time date range of no more than 31 days.');
        }

        $query = DB::table('work_time_entries as e')
            ->join('staff_profiles as s', function ($join): void {
                $join->on('s.id', '=', 'e.staff_profile_id')->on('s.organization_id', '=', 'e.organization_id');
            })
            ->where('e.organization_id', $organizationId)
            ->where('e.starts_at', '<', $to)
            ->where('e.ends_at', '>', $from)
            ->select(['e.*', 's.first_name', 's.last_name'])
            ->orderBy('e.starts_at')
            ->orderBy('e.id');
        if (($filters['staff_id'] ?? null) !== null) {
            $query->where('e.staff_profile_id', $filters['staff_id']);
        }

        $rows = $query->get();
        $entries = $rows->map(fn ($row): array => $this->presentRow($row))->all();
        $recorded = array_values(array_filter($entries, static fn (array $entry): bool => $entry['status'] === 'recorded'));

        return [
            'from' => $from->toIso8601String(),
            'to' => $to->toIso8601String(),
            'entries' => $entries,
            'can_manage' => in_array('organization', $this->authorizer->grantedScopes($membership['id'], 'worktime.manage'), true),
            'summary' => [
                'elapsed_minutes' => array_sum(array_column($recorded, 'elapsed_minutes')),
                'break_minutes' => array_sum(array_column($recorded, 'break_minutes')),
                'net_minutes' => array_sum(array_column($recorded, 'net_minutes')),
                'recorded_count' => count($recorded),
                'voided_count' => count($entries) - count($recorded),
            ],
        ];
    }

    /** @return array<string,mixed> */
    public function history(string $sessionId, string $entryId): array
    {
        $membership = $this->authorizer->activeMembershipForSession($sessionId);
        $organizationId = $membership['organization_id'];
        $this->assertFeature($organizationId);
        $entry = DB::table('work_time_entries')->where('organization_id', $organizationId)->where('id', $entryId)->first();
        if ($entry === null) {
            throw ResourceDomainException::notFound('Work-time entry not found.');
        }
        $this->assertEntryVisible($sessionId, $membership, (string) $entry->staff_profile_id);
        $rows = DB::table('audit_logs')->where('organization_id', $organizationId)
            ->where('entity_type', 'work_time_entry')->where('entity_id', $entryId)
            ->orderBy('created_at')->orderBy('id')->get();

        return ['history' => $rows->map(fn ($row): array => [
            'action' => (string) $row->action,
            'before' => $row->before_payload === null ? null : json_decode((string) $row->before_payload, true),
            'after' => $row->after_payload === null ? null : json_decode((string) $row->after_payload, true),
            'reason_code' => $row->reason === null ? null : (string) $row->reason,
            'created_at' => (string) $row->created_at,
        ])->all()];
    }

    /** @return array<string,mixed> */
    private function present(string $organizationId, string $entryId): array
    {
        $row = DB::table('work_time_entries as e')
            ->join('staff_profiles as s', function ($join): void {
                $join->on('s.id', '=', 'e.staff_profile_id')->on('s.organization_id', '=', 'e.organization_id');
            })
            ->where('e.organization_id', $organizationId)->where('e.id', $entryId)
            ->select(['e.*', 's.first_name', 's.last_name'])->first();
        if ($row === null) {
            throw new LogicException('Work-time entry disappeared after mutation.');
        }
        return $this->presentRow($row);
    }

    /** @return array<string,mixed> */
    private function presentRow(object $row): array
    {
        $elapsed = (int) CarbonImmutable::parse((string) $row->starts_at)->diffInMinutes(CarbonImmutable::parse((string) $row->ends_at));
        $break = (int) $row->break_minutes;
        return [
            'id' => (string) $row->id,
            'staff_profile_id' => (string) $row->staff_profile_id,
            'staff_name' => trim((string) $row->first_name.' '.(string) $row->last_name),
            'starts_at' => (string) $row->starts_at,
            'ends_at' => (string) $row->ends_at,
            'elapsed_minutes' => $elapsed,
            'break_minutes' => $break,
            'net_minutes' => max(0, $elapsed - $break),
            'status' => (string) $row->status,
            'version' => (int) $row->version,
            'voided_at' => $row->voided_at === null ? null : (string) $row->voided_at,
        ];
    }

    private function assertFeature(string $organizationId): void
    {
        if (! $this->featureAccess->isEnabledForOrganization($organizationId)) {
            throw ResourceDomainException::notFound('Work-time tracking is not enabled for this organization.');
        }
    }

    private function assertStaffVisible(string $organizationId, string $staffId): void
    {
        if (! DB::table('staff_profiles')->where('organization_id', $organizationId)->where('id', $staffId)->whereNull('archived_at')->exists()) {
            throw ResourceDomainException::notFound('Staff profile not found.');
        }
    }

    private function assertOwnPermission(string $membershipId): void
    {
        if (! DB::table('membership_permissions')->where('membership_id', $membershipId)
            ->where('permission_code', 'worktime.view.own')->where('granted', true)->exists()) {
            throw new \Illuminate\Auth\Access\AuthorizationException('Own work-time permission denied.');
        }
    }

    private function linkedStaffProfile(string $organizationId, string $membershipId): string
    {
        $staffId = DB::table('staff_membership_links')->where('organization_id', $organizationId)
            ->where('organization_membership_id', $membershipId)->whereNull('unlinked_at')->value('staff_profile_id');
        if (! is_string($staffId)) {
            throw new \Illuminate\Auth\Access\AuthorizationException('Active staff membership link required.');
        }
        return $staffId;
    }

    private function assertEntryVisible(string $sessionId, array $membership, string $staffId): void
    {
        $organizationScopes = $this->authorizer->grantedScopes($membership['id'], 'worktime.view.organization');
        if (in_array('organization', $organizationScopes, true)) {
            $this->authorizer->requireOrganizationPermission($sessionId, $membership['organization_id'], 'worktime.view.organization');
            return;
        }
        $this->assertOwnPermission($membership['id']);
        if ($this->linkedStaffProfile($membership['organization_id'], $membership['id']) !== $staffId) {
            throw ResourceDomainException::notFound('Work-time entry not found.');
        }
    }

    /** @return array{CarbonImmutable,CarbonImmutable,int} */
    private function validatedInterval(string $startsAt, string $endsAt, int $breakMinutes): array
    {
        $start = CarbonImmutable::parse($startsAt);
        $end = CarbonImmutable::parse($endsAt);
        $now = CarbonImmutable::now();
        if ($end <= $start || $start->diffInHours($end) > 24 || $end > $now
            || $breakMinutes < 0 || $breakMinutes > $start->diffInMinutes($end)) {
            throw ResourceDomainException::rule('Work-time intervals must be completed, positive, at most 24 hours, with breaks not exceeding elapsed minutes.');
        }
        return [$start, $end, $breakMinutes];
    }

    private function assertVersion(int $current, int $expected): void
    {
        if ($current !== $expected) {
            throw ResourceDomainException::conflict('Work-time entry changed. Reload it before retrying.');
        }
    }

    /** @param array<string,mixed>|null $before
     *  @param array<string,mixed> $after
     */
    private function audit(array $actor, string $action, string $entryId, ?array $before, array $after, string $requestId, ?string $reason = null): void
    {
        $this->auditOutbox->recordOrganizationEvent(
            $actor['organization_id'], $actor['id'], $actor['user_id'],
            $action, 'work_time_entry', $entryId, $requestId,
            $before ?? ['fields' => [], 'state' => 'absent'],
            $after,
            $reason,
        );
    }
}
