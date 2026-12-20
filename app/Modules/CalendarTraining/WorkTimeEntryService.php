<?php

namespace App\Modules\CalendarTraining;

use App\Modules\AuditNotification\AtomicAuditOutbox;
use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\ResourcesCore\ResourceDomainException;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

final class WorkTimeEntryService
{
    public function __construct(
        private readonly TenantAuthorizer $authorizer,
        private readonly WorkTimeEntryFeatureAccess $featureAccess,
        private readonly AtomicAuditOutbox $auditOutbox,
    ) {}

    /** @return array{enabled:bool,can_view:bool,can_manage:bool} */
    public function access(string $sessionId): array
    {
        $membership = $this->authorizer->activeMembershipForSession($sessionId);
        $organizationId = $membership['organization_id'];
        if (! $this->featureAccess->isEnabledForOrganization($organizationId)) {
            return ['enabled' => false, 'can_view' => false, 'can_manage' => false];
        }
        try {
            $this->viewContext($sessionId);
            $canView = true;
        } catch (AuthorizationException) {
            $canView = false;
        }
        $canManage = in_array('organization', $this->authorizer->grantedScopes($membership['id'], 'worktime.manage'), true);
        return ['enabled' => true, 'can_view' => $canView, 'can_manage' => $canManage];
    }

    /** @return array{history:list<array<string,mixed>>} */
    public function history(string $sessionId, string $entryId): array
    {
        $context = $this->viewContext($sessionId);
        $entry = DB::table('work_time_entries')->where('organization_id', $context['organization_id'])
            ->where('id', $entryId)->first();
        if ($entry === null) {
            throw ResourceDomainException::notFound('Work-time entry not found.');
        }
        if ($context['scope'] === 'own' && ! in_array((string) $entry->staff_profile_id, $context['staff_profile_ids'], true)) {
            throw ResourceDomainException::notFound('Work-time entry not found.');
        }
        $rows = DB::table('audit_logs')->where('organization_id', $context['organization_id'])
            ->where('entity_type', 'work_time_entry')->where('entity_id', $entryId)
            ->orderBy('created_at')->orderBy('id')->get();

        return ['history' => $rows->map(static fn (object $row): array => [
            'action' => (string) $row->action,
            'before' => $row->before_payload === null ? null : json_decode((string) $row->before_payload, true),
            'after' => $row->after_payload === null ? null : json_decode((string) $row->after_payload, true),
            'reason_code' => $row->reason === null ? null : (string) $row->reason,
            'created_at' => CarbonImmutable::parse((string) $row->created_at)->utc()->toIso8601String(),
        ])->all()];
    }

    /**
     * @return array{
     *   timezone:string,
     *   data:list<array{id:string,staff_profile_id:string,staff_name:string,starts_at:string,ends_at:string,break_minutes:int,elapsed_minutes:int,net_minutes:int,status:string,version:int,created_at:string,updated_at:string,voided_at:?string}>,
     *   summary:array{elapsed_minutes:int,break_minutes:int,net_minutes:int}
     * }
     */
    public function index(
        string $sessionId,
        string $from,
        string $to,
        ?string $staffProfileId = null,
        string $status = 'all',
    ): array {
        $context = $this->viewContext($sessionId);
        $organizationId = $context['organization_id'];
        $timezone = (string) (DB::table('organizations')->where('id', $organizationId)->value('timezone') ?: 'Europe/Warsaw');
        $start = CarbonImmutable::parse($from, $timezone)->startOfDay()->utc();
        $end = CarbonImmutable::parse($to, $timezone)->endOfDay()->utc();

        if ($start->greaterThan($end) || $start->diffInDays($end) > 62) {
            throw ResourceDomainException::rule('Work-time date range must be ordered and no longer than 63 calendar days.');
        }

        $query = DB::table('work_time_entries as e')
            ->join('staff_profiles as s', function ($join): void {
                $join->on('s.organization_id', '=', 'e.organization_id')
                    ->on('s.id', '=', 'e.staff_profile_id');
            })
            ->where('e.organization_id', $organizationId)
            ->where('e.starts_at', '<=', $end)
            ->where('e.ends_at', '>=', $start)
            ->orderBy('e.starts_at')
            ->orderBy('e.id');

        if ($status !== 'all') {
            $query->where('e.status', $status);
        }

        if ($context['scope'] === 'own') {
            $staffIds = $context['staff_profile_ids'];
            if ($staffIds === []) {
                return [
                    'timezone' => $timezone,
                    'data' => [],
                    'summary' => ['elapsed_minutes' => 0, 'break_minutes' => 0, 'net_minutes' => 0],
                ];
            }
            $query->whereIn('e.staff_profile_id', $staffIds);
        }

        if ($staffProfileId !== null) {
            if ($context['scope'] === 'own' && ! in_array($staffProfileId, $context['staff_profile_ids'], true)) {
                throw new AuthorizationException('Work-time own scope does not include this staff profile.');
            }
            $this->activeStaffProfile($organizationId, $staffProfileId);
            $query->where('e.staff_profile_id', $staffProfileId);
        }

        $rows = $query->get([
            'e.id', 'e.staff_profile_id', 'e.starts_at', 'e.ends_at', 'e.break_minutes',
            'e.status', 'e.version', 'e.created_at', 'e.updated_at', 'e.voided_at',
            's.first_name', 's.last_name',
        ]);

        $data = [];
        $summary = ['elapsed_minutes' => 0, 'break_minutes' => 0, 'net_minutes' => 0];
        foreach ($rows as $row) {
            $entry = $this->present($row);
            $data[] = $entry;
            if ($entry['status'] === 'recorded') {
                $summary['elapsed_minutes'] += $entry['elapsed_minutes'];
                $summary['break_minutes'] += $entry['break_minutes'];
                $summary['net_minutes'] += $entry['net_minutes'];
            }
        }

        return ['timezone' => $timezone, 'data' => $data, 'summary' => $summary];
    }

    /** @param array{staff_profile_id:string,starts_at:string,ends_at:string,break_minutes:int} $input
     *  @return array{id:string,staff_profile_id:string,staff_name:string,starts_at:string,ends_at:string,break_minutes:int,elapsed_minutes:int,net_minutes:int,status:string,version:int,created_at:string,updated_at:string,voided_at:?string}
     */
    public function create(string $sessionId, array $input, string $requestId): array
    {
        return DB::transaction(function () use ($sessionId, $input, $requestId): array {
            $snapshot = $this->authorizer->activeMembershipForSession($sessionId);
            $organizationId = $snapshot['organization_id'];
            $this->assertFeatureEnabled($organizationId);

            if (DB::table('organizations')->where('id', $organizationId)->lockForUpdate()->first() === null) {
                throw ResourceDomainException::notFound('Organization not found.');
            }
            if (DB::table('organization_memberships')->where('id', $snapshot['id'])
                ->where('organization_id', $organizationId)->lockForUpdate()->first() === null) {
                throw ResourceDomainException::conflict('Actor membership disappeared during work-time creation.');
            }

            $actor = $this->authorizer->requireOrganizationPermission($sessionId, $organizationId, 'worktime.manage');
            $this->activeStaffProfile($organizationId, $input['staff_profile_id']);
            $interval = $this->validatedInterval(
                $input['starts_at'],
                $input['ends_at'],
                $input['break_minutes'],
            );
            $id = (string) Str::uuid7();
            $now = now();

            try {
                DB::table('work_time_entries')->insert([
                    'id' => $id,
                    'organization_id' => $organizationId,
                    'staff_profile_id' => $input['staff_profile_id'],
                    'starts_at' => $interval['starts_at'],
                    'ends_at' => $interval['ends_at'],
                    'break_minutes' => $interval['break_minutes'],
                    'status' => 'recorded',
                    'version' => 1,
                    'created_by_membership_id' => $actor['id'],
                    'updated_by_membership_id' => $actor['id'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } catch (QueryException $exception) {
                $this->throwConstraintConflict($exception);
                throw $exception;
            }

            $this->auditOutbox->recordOrganizationEvent(
                $organizationId,
                $actor['id'],
                $actor['user_id'],
                'worktime.entry.created',
                'work_time_entry',
                $id,
                $requestId,
                ['state' => 'absent'],
                ['fields' => [
                    'staff_profile_id' => $input['staff_profile_id'],
                    'starts_at' => $interval['starts_at'],
                    'ends_at' => $interval['ends_at'],
                    'break_minutes' => $interval['break_minutes'],
                ], 'state' => 'recorded', 'version' => 1],
            );

            return $this->presentById($organizationId, $id);
        });
    }

    /**
     * @param  array{staff_profile_id?:string,starts_at?:string,ends_at?:string,break_minutes?:int}  $input
     * @return array{id:string,staff_profile_id:string,staff_name:string,starts_at:string,ends_at:string,break_minutes:int,elapsed_minutes:int,net_minutes:int,status:string,version:int,created_at:string,updated_at:string,voided_at:?string}
     */
    public function update(
        string $sessionId,
        string $entryId,
        int $expectedVersion,
        array $input,
        string $requestId,
        ?string $reasonCode = null,
    ): array {
        return DB::transaction(function () use ($sessionId, $entryId, $expectedVersion, $input, $requestId, $reasonCode): array {
            $snapshot = $this->authorizer->activeMembershipForSession($sessionId);
            $organizationId = $snapshot['organization_id'];
            $this->assertFeatureEnabled($organizationId);

            $actor = $this->authorizer->requireOrganizationPermission($sessionId, $organizationId, 'worktime.manage');
            $row = DB::table('work_time_entries')
                ->where('organization_id', $organizationId)
                ->where('id', $entryId)
                ->lockForUpdate()
                ->first();
            if ($row === null) {
                throw ResourceDomainException::notFound('Work-time entry not found.');
            }
            if ((string) $row->status !== 'recorded') {
                throw ResourceDomainException::conflict('Voided work-time entries are immutable.');
            }
            $this->assertVersion((int) $row->version, $expectedVersion);

            $staffProfileId = $input['staff_profile_id'] ?? (string) $row->staff_profile_id;
            $this->activeStaffProfile($organizationId, $staffProfileId);
            $interval = $this->validatedInterval(
                $input['starts_at'] ?? (string) $row->starts_at,
                $input['ends_at'] ?? (string) $row->ends_at,
                $input['break_minutes'] ?? (int) $row->break_minutes,
            );

            $changed = [];
            if ($staffProfileId !== (string) $row->staff_profile_id) {
                $changed[] = 'staff_profile_id';
            }
            if ($interval['starts_at'] !== CarbonImmutable::parse((string) $row->starts_at)->utc()->toIso8601String()) {
                $changed[] = 'starts_at';
            }
            if ($interval['ends_at'] !== CarbonImmutable::parse((string) $row->ends_at)->utc()->toIso8601String()) {
                $changed[] = 'ends_at';
            }
            if ($interval['break_minutes'] !== (int) $row->break_minutes) {
                $changed[] = 'break_minutes';
            }
            if ($changed === []) {
                return $this->presentById($organizationId, $entryId);
            }

            sort($changed);
            $newVersion = (int) $row->version + 1;
            try {
                DB::table('work_time_entries')
                    ->where('organization_id', $organizationId)
                    ->where('id', $entryId)
                    ->update([
                        'staff_profile_id' => $staffProfileId,
                        'starts_at' => $interval['starts_at'],
                        'ends_at' => $interval['ends_at'],
                        'break_minutes' => $interval['break_minutes'],
                        'updated_by_membership_id' => $actor['id'],
                        'version' => $newVersion,
                        'updated_at' => now(),
                    ]);
            } catch (QueryException $exception) {
                $this->throwConstraintConflict($exception);
                throw $exception;
            }

            $this->auditOutbox->recordOrganizationEvent(
                $organizationId,
                $actor['id'],
                $actor['user_id'],
                'worktime.entry.updated',
                'work_time_entry',
                $entryId,
                $requestId,
                ['fields' => [
                    'staff_profile_id' => (string) $row->staff_profile_id,
                    'starts_at' => CarbonImmutable::parse((string) $row->starts_at)->utc()->toIso8601String(),
                    'ends_at' => CarbonImmutable::parse((string) $row->ends_at)->utc()->toIso8601String(),
                    'break_minutes' => (int) $row->break_minutes,
                ], 'state' => 'recorded', 'version' => (int) $row->version],
                ['fields' => [
                    'staff_profile_id' => $staffProfileId,
                    'starts_at' => $interval['starts_at'],
                    'ends_at' => $interval['ends_at'],
                    'break_minutes' => $interval['break_minutes'],
                ], 'state' => 'recorded', 'version' => $newVersion],
                $reasonCode,
            );

            return $this->presentById($organizationId, $entryId);
        });
    }

    /**
     * @return array{id:string,staff_profile_id:string,staff_name:string,starts_at:string,ends_at:string,break_minutes:int,elapsed_minutes:int,net_minutes:int,status:string,version:int,created_at:string,updated_at:string,voided_at:?string}
     */
    public function void(string $sessionId, string $entryId, int $expectedVersion, string $requestId, ?string $reasonCode = null): array
    {
        return DB::transaction(function () use ($sessionId, $entryId, $expectedVersion, $requestId, $reasonCode): array {
            $snapshot = $this->authorizer->activeMembershipForSession($sessionId);
            $organizationId = $snapshot['organization_id'];
            $this->assertFeatureEnabled($organizationId);

            $actor = $this->authorizer->requireOrganizationPermission($sessionId, $organizationId, 'worktime.manage');
            $row = DB::table('work_time_entries')
                ->where('organization_id', $organizationId)
                ->where('id', $entryId)
                ->lockForUpdate()
                ->first();
            if ($row === null) {
                throw ResourceDomainException::notFound('Work-time entry not found.');
            }
            if ((string) $row->status !== 'recorded') {
                throw ResourceDomainException::conflict('Work-time entry is already voided.');
            }
            $this->assertVersion((int) $row->version, $expectedVersion);

            $newVersion = (int) $row->version + 1;
            $voidedAt = now();
            DB::table('work_time_entries')
                ->where('organization_id', $organizationId)
                ->where('id', $entryId)
                ->update([
                    'status' => 'voided',
                    'voided_at' => $voidedAt,
                    'voided_by_membership_id' => $actor['id'],
                    'updated_by_membership_id' => $actor['id'],
                    'version' => $newVersion,
                    'updated_at' => $voidedAt,
                ]);

            $this->auditOutbox->recordOrganizationEvent(
                $organizationId,
                $actor['id'],
                $actor['user_id'],
                'worktime.entry.voided',
                'work_time_entry',
                $entryId,
                $requestId,
                ['fields' => ['status' => 'recorded'], 'state' => 'recorded', 'version' => (int) $row->version],
                ['fields' => ['status' => 'voided', 'voided_at' => $voidedAt->toIso8601String()], 'state' => 'voided', 'version' => $newVersion],
                $reasonCode,
            );

            return $this->presentById($organizationId, $entryId);
        });
    }

    /**
     * @return array{organization_id:string,scope:string,staff_profile_ids:list<string>}
     */
    private function viewContext(string $sessionId): array
    {
        $membership = $this->authorizer->activeMembershipForSession($sessionId);
        $organizationId = $membership['organization_id'];
        $this->assertFeatureEnabled($organizationId);

        try {
            $this->authorizer->requireOrganizationPermission($sessionId, $organizationId, 'worktime.view.organization');

            return ['organization_id' => $organizationId, 'scope' => 'organization', 'staff_profile_ids' => []];
        } catch (AuthorizationException) {
            $scopes = $this->authorizer->grantedScopes($membership['id'], 'worktime.view.own');
            if (! in_array('own', $scopes, true)) {
                throw new AuthorizationException('Work-time view permission denied.');
            }
        }

        $staffIds = DB::table('staff_membership_links as l')
            ->join('staff_profiles as s', function ($join): void {
                $join->on('s.organization_id', '=', 'l.organization_id')
                    ->on('s.id', '=', 'l.staff_profile_id');
            })
            ->where('l.organization_id', $organizationId)
            ->where('l.organization_membership_id', $membership['id'])
            ->whereNull('l.unlinked_at')
            ->whereNull('s.archived_at')
            ->orderBy('l.staff_profile_id')
            ->pluck('l.staff_profile_id')
            ->map(static fn ($id): string => (string) $id)
            ->all();

        return ['organization_id' => $organizationId, 'scope' => 'own', 'staff_profile_ids' => $staffIds];
    }

    private function assertFeatureEnabled(string $organizationId): void
    {
        if (! $this->featureAccess->isEnabledForOrganization($organizationId)) {
            throw ResourceDomainException::notFound('Work-time ledger is not enabled.');
        }
    }

    private function activeStaffProfile(string $organizationId, string $staffProfileId): void
    {
        if (! Str::isUuid($staffProfileId) || ! DB::table('staff_profiles')
            ->where('organization_id', $organizationId)
            ->where('id', $staffProfileId)
            ->whereNull('archived_at')
            ->exists()) {
            throw ResourceDomainException::notFound('Active staff profile not found.');
        }
    }

    /**
     * @return array{starts_at:string,ends_at:string,break_minutes:int,elapsed_minutes:int,net_minutes:int}
     */
    private function validatedInterval(string $startsAt, string $endsAt, int $breakMinutes): array
    {
        try {
            $start = CarbonImmutable::parse($startsAt)->utc();
            $end = CarbonImmutable::parse($endsAt)->utc();
        } catch (\Throwable) {
            throw ResourceDomainException::rule('Work-time start and end must be valid ISO-8601 instants.');
        }

        $elapsedSeconds = $end->getTimestamp() - $start->getTimestamp();
        $elapsedMinutes = intdiv($elapsedSeconds, 60);
        if ($elapsedSeconds <= 0 || $elapsedSeconds > 86400 || $start->second !== 0 || $end->second !== 0) {
            throw ResourceDomainException::rule('Work-time intervals must be positive, minute-aligned and no longer than 24 hours.');
        }
        if ($end->greaterThan(CarbonImmutable::now('UTC'))) {
            throw ResourceDomainException::rule('Only completed work-time intervals can be recorded.');
        }
        if ($breakMinutes < 0 || $breakMinutes > $elapsedMinutes) {
            throw ResourceDomainException::rule('Break minutes cannot exceed elapsed work-time minutes.');
        }

        return [
            'starts_at' => $start->toIso8601String(),
            'ends_at' => $end->toIso8601String(),
            'break_minutes' => $breakMinutes,
            'elapsed_minutes' => $elapsedMinutes,
            'net_minutes' => $elapsedMinutes - $breakMinutes,
        ];
    }

    private function presentById(string $organizationId, string $entryId): array
    {
        $row = DB::table('work_time_entries as e')
            ->join('staff_profiles as s', function ($join): void {
                $join->on('s.organization_id', '=', 'e.organization_id')
                    ->on('s.id', '=', 'e.staff_profile_id');
            })
            ->where('e.organization_id', $organizationId)
            ->where('e.id', $entryId)
            ->first([
                'e.id', 'e.staff_profile_id', 'e.starts_at', 'e.ends_at', 'e.break_minutes',
                'e.status', 'e.version', 'e.created_at', 'e.updated_at', 'e.voided_at',
                's.first_name', 's.last_name',
            ]);
        if ($row === null) {
            throw ResourceDomainException::conflict('Work-time entry disappeared during projection.');
        }

        return $this->present($row);
    }

    /** @return array{id:string,staff_profile_id:string,staff_name:string,starts_at:string,ends_at:string,break_minutes:int,elapsed_minutes:int,net_minutes:int,status:string,version:int,created_at:string,updated_at:string,voided_at:?string} */
    private function present(stdClass $row): array
    {
        $startsAt = CarbonImmutable::parse((string) $row->starts_at)->utc();
        $endsAt = CarbonImmutable::parse((string) $row->ends_at)->utc();
        $elapsedMinutes = intdiv($endsAt->getTimestamp() - $startsAt->getTimestamp(), 60);
        $breakMinutes = (int) $row->break_minutes;

        return [
            'id' => (string) $row->id,
            'staff_profile_id' => (string) $row->staff_profile_id,
            'staff_name' => trim((string) $row->first_name.' '.(string) $row->last_name),
            'starts_at' => $startsAt->toIso8601String(),
            'ends_at' => $endsAt->toIso8601String(),
            'break_minutes' => $breakMinutes,
            'elapsed_minutes' => $elapsedMinutes,
            'net_minutes' => max(0, $elapsedMinutes - $breakMinutes),
            'status' => (string) $row->status,
            'version' => (int) $row->version,
            'created_at' => CarbonImmutable::parse((string) $row->created_at)->utc()->toIso8601String(),
            'updated_at' => CarbonImmutable::parse((string) $row->updated_at)->utc()->toIso8601String(),
            'voided_at' => $row->voided_at === null ? null : CarbonImmutable::parse((string) $row->voided_at)->utc()->toIso8601String(),
        ];
    }

    private function throwConstraintConflict(QueryException $exception): void
    {
        if (($exception->errorInfo[0] ?? null) === '23P01') {
            throw ResourceDomainException::conflict('This work-time interval overlaps another recorded interval for the same staff member.');
        }
    }

    private function assertVersion(int $currentVersion, int $expectedVersion): void
    {
        if ($currentVersion !== $expectedVersion) {
            throw ResourceDomainException::conflict('Work-time entry changed since it was loaded.');
        }
    }
}
