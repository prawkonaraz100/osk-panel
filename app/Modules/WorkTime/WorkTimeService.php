<?php

namespace App\Modules\WorkTime;

use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\ResourcesCore\ResourceDomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class WorkTimeService
{
    public function __construct(private readonly TenantAuthorizer $authorizer) {}

    /** @return array<string,mixed> */
    public function start(string $sessionId, string $requestId): array
    {
        $membership = $this->ownMembership($sessionId);
        return DB::transaction(function () use ($membership, $requestId): array {
            $staffId = $this->staffId($membership['organization_id'], $membership['id']);
            if (DB::table('work_time_entries')->where('organization_id', $membership['organization_id'])
                ->where('staff_profile_id', $staffId)->whereIn('status', ['open', 'submitted'])->exists()) {
                throw ResourceDomainException::conflict('An open or submitted work-time entry already exists.');
            }
            $now = now();
            $id = (string) Str::uuid7();
            DB::table('work_time_entries')->insert([
                'id' => $id, 'organization_id' => $membership['organization_id'], 'staff_profile_id' => $staffId,
                'membership_id' => $membership['id'], 'starts_at' => $now, 'status' => 'open',
                'version' => 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->event($membership['organization_id'], $id, 'created', null, ['starts_at' => $now->toIso8601String()], $requestId);
            return $this->entry($membership['organization_id'], $id);
        });
    }

    /** @return array<string,mixed> */
    public function breakStart(string $sessionId, string $entryId, string $requestId): array
    {
        $membership = $this->ownMembership($sessionId);
        return DB::transaction(function () use ($membership, $entryId, $requestId): array {
            $entry = $this->ownedOpenEntry($membership, $entryId);
            if (DB::table('work_time_breaks')->where('organization_id', $membership['organization_id'])
                ->where('work_time_entry_id', $entryId)->whereNull('ends_at')->exists()) {
                throw ResourceDomainException::conflict('A break is already active.');
            }
            $now = now();
            DB::table('work_time_breaks')->insert([
                'id' => (string) Str::uuid7(), 'organization_id' => $membership['organization_id'],
                'work_time_entry_id' => $entryId, 'starts_at' => $now, 'created_at' => $now,
            ]);
            $this->event($membership['organization_id'], $entryId, 'break_started', null, ['starts_at' => $now->toIso8601String()], $requestId);
            return $this->entry($membership['organization_id'], $entryId);
        });
    }

    /** @return array<string,mixed> */
    public function breakEnd(string $sessionId, string $entryId, string $requestId): array
    {
        $membership = $this->ownMembership($sessionId);
        return DB::transaction(function () use ($membership, $entryId, $requestId): array {
            $this->ownedOpenEntry($membership, $entryId);
            $break = DB::table('work_time_breaks')->where('organization_id', $membership['organization_id'])
                ->where('work_time_entry_id', $entryId)->whereNull('ends_at')->lockForUpdate()->first();
            if ($break === null) {
                throw ResourceDomainException::conflict('No active break exists.');
            }
            $now = now();
            DB::table('work_time_breaks')->where('id', $break->id)->update(['ends_at' => $now]);
            $this->event($membership['organization_id'], $entryId, 'break_ended', ['break_id' => (string) $break->id], ['ends_at' => $now->toIso8601String()], $requestId);
            return $this->entry($membership['organization_id'], $entryId);
        });
    }

    /** @return array<string,mixed> */
    public function stop(string $sessionId, string $entryId, string $requestId): array
    {
        $membership = $this->ownMembership($sessionId);
        return DB::transaction(function () use ($membership, $entryId, $requestId): array {
            $entry = $this->ownedOpenEntry($membership, $entryId);
            if (DB::table('work_time_breaks')->where('organization_id', $membership['organization_id'])
                ->where('work_time_entry_id', $entryId)->whereNull('ends_at')->exists()) {
                throw ResourceDomainException::conflict('End the active break before ending work.');
            }
            $now = now();
            DB::table('work_time_entries')->where('id', $entryId)->update([
                'ends_at' => $now, 'status' => 'submitted', 'version' => (int) $entry->version + 1, 'updated_at' => $now,
            ]);
            $this->event($membership['organization_id'], $entryId, 'submitted', ['ends_at' => null], ['ends_at' => $now->toIso8601String()], $requestId);
            return $this->entry($membership['organization_id'], $entryId);
        });
    }

    /** @return array<string,mixed> */
    public function weekly(string $sessionId, string $weekStart, ?string $staffId = null): array
    {
        $membership = $this->authorizer->activeMembershipForSession($sessionId);
        $organizationId = $membership['organization_id'];
        $canManage = $this->hasOrganizationPermission($membership['id'], 'worktime.view.organization');
        if ($canManage) {
            $this->authorizer->requireOrganizationPermission($sessionId, $organizationId, 'worktime.view.organization');
        } else {
            $membership = $this->ownMembership($sessionId);
            $staffId = $this->staffId($organizationId, $membership['id']);
        }
        $start = \Carbon\CarbonImmutable::parse($weekStart)->startOfWeek();
        $end = $start->addWeek();
        $query = DB::table('work_time_entries')->where('organization_id', $organizationId)
            ->where(function ($builder) use ($start, $end): void {
                $builder->where(function ($range) use ($start, $end): void {
                    $range->where('starts_at', '>=', $start)->where('starts_at', '<', $end);
                })->orWhere('status', 'open');
            })->orderBy('starts_at');
        if ($staffId !== null) {
            $query->where('staff_profile_id', $staffId);
        }
        $rows = $query->get();
        return [
            'week_start' => $start->toDateString(),
            'week_end_exclusive' => $end->toDateString(),
            'entries' => $rows->map(fn ($row): array => $this->entry($organizationId, (string) $row->id))->all(),
            'total_minutes' => $rows->sum(fn ($row): int => $this->netMinutes($organizationId, $row)),
        ];
    }

    /** @return array<string,mixed> */
    public function correct(string $sessionId, string $entryId, array $input, string $requestId): array
    {
        $snapshot = $this->authorizer->activeMembershipForSession($sessionId);
        return DB::transaction(function () use ($sessionId, $snapshot, $entryId, $input, $requestId): array {
            $actor = $this->authorizer->requireOrganizationPermission($sessionId, $snapshot['organization_id'], 'worktime.manage');
            $entry = DB::table('work_time_entries')->where('organization_id', $actor['organization_id'])
                ->where('id', $entryId)->lockForUpdate()->first();
            if ($entry === null || $entry->status === 'open') {
                throw ResourceDomainException::notFound('Work-time entry not found or still open.');
            }
            $before = ['starts_at' => (string) $entry->starts_at, 'ends_at' => (string) $entry->ends_at, 'status' => (string) $entry->status];
            $startsAt = \Carbon\CarbonImmutable::parse($input['starts_at']);
            $endsAt = \Carbon\CarbonImmutable::parse($input['ends_at']);
            if ($endsAt->lessThanOrEqualTo($startsAt)) {
                throw ResourceDomainException::rule('End time must be after start time.');
            }
            DB::table('work_time_entries')->where('id', $entryId)->update([
                'starts_at' => $startsAt, 'ends_at' => $endsAt, 'status' => 'approved',
                'note' => $input['reason'], 'version' => (int) $entry->version + 1, 'updated_at' => now(),
            ]);
            $this->event($actor['organization_id'], $entryId, 'corrected', $before, [
                'starts_at' => $startsAt->toIso8601String(), 'ends_at' => $endsAt->toIso8601String(),
                'reason' => $input['reason'], 'status' => 'approved',
            ], $requestId, $input['reason']);
            return $this->entry($actor['organization_id'], $entryId);
        });
    }

    /** @return array<string,mixed> */
    public function history(string $sessionId, string $entryId): array
    {
        $membership = $this->authorizer->activeMembershipForSession($sessionId);
        $org = $membership['organization_id'];
        if ($this->hasOrganizationPermission($membership['id'], 'worktime.view.organization')) {
            $this->authorizer->requireOrganizationPermission($sessionId, $org, 'worktime.view.organization');
        } else {
            $membership = $this->ownMembership($sessionId);
            $staffId = $this->staffId($org, $membership['id']);
            if (! DB::table('work_time_entries')->where('organization_id', $org)->where('id', $entryId)->where('staff_profile_id', $staffId)->exists()) {
                throw ResourceDomainException::notFound('Work-time entry not found.');
            }
        }
        return ['history' => DB::table('work_time_correction_events')->where('organization_id', $org)
            ->where('work_time_entry_id', $entryId)->orderBy('created_at')->orderBy('id')->get()
            ->map(fn ($row): array => ['event_type' => $row->event_type, 'before' => $row->before_payload ? json_decode($row->before_payload, true) : null,
                'after' => json_decode($row->after_payload, true), 'reason' => $row->reason, 'created_at' => (string) $row->created_at])->all()];
    }

    /** @return array<string,mixed> */
    private function entry(string $org, string $id): array
    {
        $row = DB::table('work_time_entries')->where('organization_id', $org)->where('id', $id)->first();
        $breaks = DB::table('work_time_breaks')->where('organization_id', $org)->where('work_time_entry_id', $id)->orderBy('starts_at')->get();
        return ['id' => $id, 'starts_at' => (string) $row->starts_at, 'ends_at' => $row->ends_at === null ? null : (string) $row->ends_at,
            'status' => $row->status, 'version' => (int) $row->version, 'breaks' => $breaks->map(fn ($b): array => [
                'starts_at' => (string) $b->starts_at, 'ends_at' => $b->ends_at === null ? null : (string) $b->ends_at,
            ])->all()];
    }

    private function ownMembership(string $sessionId): array
    {
        $membership = $this->authorizer->activeMembershipForSession($sessionId);
        if (! DB::table('membership_permissions')->where('membership_id', $membership['id'])->where('permission_code', 'worktime.view.own')->where('granted', true)->exists()
            || ! DB::table('membership_permission_scopes')->where('membership_id', $membership['id'])->where('permission_code', 'worktime.view.own')->where('scope_code', 'own')->exists()) {
            throw new \Illuminate\Auth\Access\AuthorizationException('Permission denied.');
        }
        return $membership;
    }

    private function hasOrganizationPermission(string $membershipId, string $permission): bool
    {
        return DB::table('membership_permissions')->where('membership_id', $membershipId)
            ->where('permission_code', $permission)->where('granted', true)->exists()
            && DB::table('membership_permission_scopes')->where('membership_id', $membershipId)
                ->where('permission_code', $permission)->where('scope_code', 'organization')->exists();
    }

    private function staffId(string $org, string $membershipId): string
    {
        $id = DB::table('staff_membership_links')->where('organization_id', $org)
            ->where('organization_membership_id', $membershipId)->whereNull('unlinked_at')->value('staff_profile_id');
        if (! is_string($id)) {
            throw new \Illuminate\Auth\Access\AuthorizationException('An active staff profile link is required.');
        }
        return $id;
    }

    private function ownedOpenEntry(array $membership, string $entryId): object
    {
        $staffId = $this->staffId($membership['organization_id'], $membership['id']);
        $entry = DB::table('work_time_entries')->where('organization_id', $membership['organization_id'])
            ->where('staff_profile_id', $staffId)->where('id', $entryId)->lockForUpdate()->first();
        if ($entry === null || $entry->status !== 'open') {
            throw ResourceDomainException::notFound('Open work-time entry not found.');
        }
        return $entry;
    }

    private function netMinutes(string $org, object $entry): int
    {
        if ($entry->ends_at === null) return 0;
        $gross = (int) \Carbon\CarbonImmutable::parse($entry->starts_at)->diffInMinutes(\Carbon\CarbonImmutable::parse($entry->ends_at));
        $breaks = DB::table('work_time_breaks')->where('organization_id', $org)->where('work_time_entry_id', $entry->id)
            ->whereNotNull('ends_at')->get()->sum(fn ($b): int => (int) \Carbon\CarbonImmutable::parse($b->starts_at)->diffInMinutes(\Carbon\CarbonImmutable::parse($b->ends_at)));
        return max(0, $gross - $breaks);
    }

    private function event(string $org, string $entryId, string $type, ?array $before, array $after, string $requestId, ?string $reason = null): void
    {
        DB::table('work_time_correction_events')->insert([
            'id' => (string) Str::uuid7(), 'organization_id' => $org, 'work_time_entry_id' => $entryId,
            'event_type' => $type, 'before_payload' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'after_payload' => json_encode($after, JSON_THROW_ON_ERROR), 'reason' => $reason, 'request_id' => $requestId, 'created_at' => now(),
        ]);
    }
}
