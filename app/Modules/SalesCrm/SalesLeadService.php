<?php

namespace App\Modules\SalesCrm;

use App\Modules\AuditNotification\AtomicAuditOutbox;
use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\ResourcesCore\PersonSearch;
use App\Modules\ResourcesCore\ResourceDomainException;
use App\Modules\StudentsCourses\StudentCourseScopeAuthorizer;
use App\Modules\StudentsCourses\StudentService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SalesLeadService
{
    public function __construct(
        private readonly TenantAuthorizer $tenantAuthorizer,
        private readonly AtomicAuditOutbox $auditOutbox,
    ) {}

    /** @return array<string,mixed> */
    public function contactQueue(
        string $sessionId,
        string $period,
        string $scope,
        ?string $date,
        ?string $assignee,
        int $page,
        int $perPage,
    ): array {
        $organization = $this->tenantAuthorizer->activeMembershipForSession($sessionId)['organization_id'];
        $actor = $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $organization, 'sales_leads.view');
        $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $organization, 'sales_lead_tasks.view');
        $timezone = (string) DB::table('organizations')->where('id', $organization)->value('timezone');
        $nowUtc = CarbonImmutable::now('UTC');
        $now = $nowUtc->setTimezone($timezone);

        $leads = DB::table('sales_leads as l')->where('l.organization_id', $organization)
            ->whereNull('l.archived_at')->whereIn('l.status', ['new', 'contacted', 'qualified', 'offer_sent'])
            ->select(['l.id as lead_id', 'l.first_name', 'l.last_name', 'l.status as lead_status']);
        $tasks = (clone $leads)->join('sales_lead_tasks as t', function ($join): void {
            $join->on('t.organization_id', '=', 'l.organization_id')->on('t.sales_lead_id', '=', 'l.id');
        })->where('t.status', 'open')
            ->addSelect(['t.id as task_id', 't.title', 't.due_at', 't.assigned_membership_id', 't.version as task_version']);

        // Suppress a matching lead reminder before narrowing to one employee.
        // A distinct appointment remains visible, even when the lead also has tasks.
        $reminders = $leads->selectRaw('NULL AS task_id, NULL AS title, l.next_follow_up_at AS due_at, l.assigned_membership_id, NULL AS task_version')
            ->whereNotExists(function (Builder $other): void {
                $other->selectRaw('1')->from('sales_lead_tasks as o')
                    ->whereColumn('o.organization_id', 'l.organization_id')
                    ->whereColumn('o.sales_lead_id', 'l.id')->where('o.status', 'open')
                    ->where(function (Builder $same): void {
                        $same->whereNull('l.next_follow_up_at')->orWhereColumn('o.due_at', 'l.next_follow_up_at');
                    });
            });
        $queue = DB::query()->fromSub($tasks->unionAll($reminders), 'work');
        if ($scope === 'mine') {
            $queue->where('assigned_membership_id', $actor['id']);
        } elseif ($scope === 'unassigned') {
            $queue->whereNull('assigned_membership_id');
        } elseif ($assignee !== null) {
            $queue->where('assigned_membership_id', $assignee);
        }

        if ($period === 'unplanned') {
            $queue->whereNull('due_at');
        } elseif ($period === 'overdue') {
            $queue->where('due_at', '<', $nowUtc->toIso8601String());
        } elseif ($period === 'today' || $period === 'day') {
            $start = $period === 'day' ? CarbonImmutable::parse($date, $timezone)->startOfDay() : $now->startOfDay();
            $queue->where('due_at', '>=', $start->utc()->toIso8601String())
                ->where('due_at', '<', $start->addDay()->utc()->toIso8601String());
        } elseif ($period === 'upcoming') {
            $queue->where('due_at', '>=', $nowUtc->toIso8601String());
            if ($date !== null) {
                $queue->where('due_at', '<', CarbonImmutable::parse($date, $timezone)->startOfDay()->addDay()->utc()->toIso8601String());
            }
        }

        $total = (clone $queue)->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min($page, $lastPage);
        $items = $queue->orderByRaw('due_at ASC NULLS LAST')->orderBy('lead_id')->orderBy('task_id')
            ->forPage($page, $perPage)->get();
        $data = [];
        foreach ($items as $item) {
            $due = $item->due_at === null ? null : CarbonImmutable::parse($item->due_at);
            $data[] = [
                'lead_id' => $item->lead_id,
                'first_name' => $item->first_name,
                'last_name' => $item->last_name,
                'lead_status' => $item->lead_status,
                'task_id' => $item->task_id,
                'task_version' => $item->task_version === null ? null : (int) $item->task_version,
                'title' => $item->title,
                'due_at' => $due?->toIso8601String(),
                'overdue' => $due !== null && $due->lt($now),
                'assigned_membership_id' => $item->assigned_membership_id,
                'mine' => $item->assigned_membership_id === $actor['id'],
            ];
        }

        return [
            'data' => $data,
            'meta' => [
                'page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => $lastPage,
                'timezone' => $timezone, 'as_of' => $now->toIso8601String(),
            ],
        ];
    }

    /**
     * Converted students with an active course and no non-cancelled practical
     * session. This is an office dispatch queue, not an automatic scheduler.
     *
     * @return array{data:list<array<string,mixed>>,meta:array{page:int,per_page:int,total:int,last_page:int,timezone:string,as_of:string}}
     */
    public function firstLessonQueue(
        string $sessionId,
        string $scope,
        ?string $assignee,
        int $page,
        int $perPage,
    ): array {
        $organization = $this->tenantAuthorizer->activeMembershipForSession($sessionId)['organization_id'];
        $actor = $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $organization, 'sales_leads.view');
        $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $organization, 'training_sessions.create');
        $timezone = (string) DB::table('organizations')->where('id', $organization)->value('timezone');
        $now = CarbonImmutable::now('UTC')->setTimezone($timezone);

        $query = DB::table('sales_leads as l')
            ->join('students as s', static function ($join): void {
                $join->on('s.id', '=', 'l.converted_student_id')
                    ->on('s.organization_id', '=', 'l.organization_id');
            })
            ->join('course_enrollments as c', static function ($join): void {
                $join->on('c.student_id', '=', 's.id')
                    ->on('c.organization_id', '=', 's.organization_id');
            })
            ->join('driving_categories as d', 'd.id', '=', 'c.driving_category_id')
            ->where('l.organization_id', $organization)
            ->where('l.status', 'enrolled')
            ->whereNull('l.archived_at')
            ->whereNull('s.archived_at')
            ->whereNull('c.cancelled_at')
            ->whereNull('c.completed_at')
            ->whereNull('c.interrupted_at')
            ->whereNotExists(static function (Builder $sessions): void {
                $sessions->selectRaw('1')
                    ->from('training_sessions as ts')
                    ->whereColumn('ts.organization_id', 'c.organization_id')
                    ->whereColumn('ts.course_enrollment_id', 'c.id')
                    ->where('ts.session_type', 'practical')
                    ->whereIn('ts.status', ['planned', 'completed']);
            })
            ->select([
                'l.id as lead_id', 'l.assigned_membership_id',
                's.id as student_id', 's.first_name', 's.last_name',
                'c.id as course_enrollment_id', 'c.started_at', 'c.training_stage',
                'd.code as driving_category_code',
            ]);

        if ($scope === 'mine') {
            $query->where('l.assigned_membership_id', $actor['id']);
        } elseif ($scope === 'unassigned') {
            $query->whereNull('l.assigned_membership_id');
        } elseif ($assignee !== null) {
            $query->where('l.assigned_membership_id', $assignee);
        }

        $total = (clone $query)->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min($page, $lastPage);
        $items = $query->orderBy('c.started_at')->orderBy('l.id')->orderBy('c.id')
            ->forPage($page, $perPage)->get();
        $data = array_values($items->map(static fn ($row): array => [
            'lead_id' => (string) $row->lead_id,
            'student_id' => (string) $row->student_id,
            'course_enrollment_id' => (string) $row->course_enrollment_id,
            'first_name' => (string) $row->first_name,
            'last_name' => (string) $row->last_name,
            'driving_category_code' => (string) $row->driving_category_code,
            'started_at' => (string) $row->started_at,
            'training_stage' => (string) $row->training_stage,
            'assigned_membership_id' => $row->assigned_membership_id === null ? null : (string) $row->assigned_membership_id,
            'mine' => $row->assigned_membership_id === $actor['id'],
        ])->all());

        return [
            'data' => $data,
            'meta' => [
                'page' => $page, 'per_page' => $perPage, 'total' => $total,
                'last_page' => $lastPage, 'timezone' => $timezone, 'as_of' => $now->toIso8601String(),
            ],
        ];
    }

    /**
     * @param  list<string>  $statuses
     * @return array{data: list<array<string, mixed>>, meta: array{page: int, per_page: int, total: int, last_page: int}}
     */
    public function list(string $sessionId, int $page, int $perPage, ?string $search, array $statuses, ?string $assignedMembershipId, ?bool $overdue, ?string $sort, string $direction, ?string $sourceCode = null, ?string $createdFrom = null, ?string $createdTo = null, ?string $requestedCategoryId = null, ?string $preferredContactChannel = null): array
    {
        $actor = $this->tenantAuthorizer->requireOrganizationPermission(
            $sessionId,
            $this->tenantAuthorizer->activeMembershipForSession($sessionId)['organization_id'],
            'sales_leads.view',
        );
        $timezone = (string) DB::table('organizations')->where('id', $actor['organization_id'])->value('timezone');
        $nowUtc = CarbonImmutable::now('UTC');
        $now = $nowUtc->setTimezone($timezone);
        $query = DB::table('sales_leads')->where('organization_id', $actor['organization_id'])->whereNull('archived_at');

        if ($search !== null) {
            PersonSearch::apply($query, $search, true);
        }
        if ($statuses !== []) {
            $query->whereIn('status', $statuses);
        }
        if ($assignedMembershipId !== null) {
            $query->where('assigned_membership_id', $assignedMembershipId);
        }
        if ($overdue !== null) {
            $query->where('status', '<>', 'withdrawn')->whereNotNull('next_follow_up_at');
            $query->where('next_follow_up_at', $overdue ? '<' : '>=', $nowUtc->toIso8601String());
        }
        if ($sourceCode !== null) {
            $query->whereRaw("LOWER(COALESCE(source_code, '')) = ?", [mb_strtolower(trim($sourceCode))]);
        }
        if ($createdFrom !== null) {
            $start = CarbonImmutable::parse($createdFrom, $timezone)->startOfDay();
            $query->where('created_at', '>=', $start->utc()->toIso8601String());
        }
        if ($createdTo !== null) {
            $end = CarbonImmutable::parse($createdTo, $timezone)->startOfDay()->addDay();
            $query->where('created_at', '<', $end->utc()->toIso8601String());
        }
        if ($requestedCategoryId !== null) {
            $query->where('requested_category_id', $requestedCategoryId);
        }
        if ($preferredContactChannel !== null) {
            $query->where('preferred_contact_channel', $preferredContactChannel);
        }

        $sortMap = [
            'created_at' => 'created_at',
            'updated_at' => 'updated_at',
            'next_follow_up_at' => 'next_follow_up_at',
            'status' => 'status',
            'last_name' => 'last_name',
        ];
        $column = $sortMap[$sort ?? 'created_at'] ?? 'created_at';
        $direction = $direction === 'asc' ? 'asc' : 'desc';
        $total = (clone $query)->count();
        $rows = $query->orderBy($column, $direction)->orderBy('id')->forPage($page, $perPage)->get();

        return [
            'data' => array_values($rows->map(fn ($row): array => $this->present($row))->all()),
            'meta' => [
                'page' => $page, 'per_page' => $perPage, 'total' => $total,
                'last_page' => max(1, (int) ceil($total / $perPage)),
                'timezone' => $timezone, 'as_of' => $now->toIso8601String(),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(string $sessionId, array $input, string $requestId): array
    {
        $snapshot = $this->tenantAuthorizer->activeMembershipForSession($sessionId);

        return DB::transaction(function () use ($sessionId, $snapshot, $input, $requestId): array {
            DB::table('organizations')->where('id', $snapshot['organization_id'])->lockForUpdate()->firstOrFail();
            $actor = $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $snapshot['organization_id'], 'sales_leads.create');
            if (($input['assigned_membership_id'] ?? null) !== null) {
                $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $snapshot['organization_id'], 'sales_leads.assign');
            }
            $this->assertMembership($actor['organization_id'], $input['assigned_membership_id'] ?? null);
            $this->assertLocation($actor['organization_id'], $input['preferred_location_id'] ?? null);
            $phone = $this->normalizePhone($input['phone'] ?? null);
            $email = $this->normalizeEmail($input['email'] ?? null);
            if ($phone === null && $email === null) {
                throw ResourceDomainException::rule('At least one contact channel (phone or email) is required.');
            }
            $id = (string) Str::uuid7();
            $now = now();
            DB::table('sales_leads')->insert([
                'id' => $id,
                'organization_id' => $actor['organization_id'],
                'first_name' => trim((string) $input['first_name']),
                'last_name' => trim((string) $input['last_name']),
                'phone_display' => $this->nullableText($input['phone'] ?? null),
                'phone_normalized' => $phone,
                'email_display' => $this->nullableText($input['email'] ?? null),
                'email_normalized' => $email,
                'preferred_contact_channel' => $input['preferred_contact_channel'] ?? null,
                'requested_category_id' => $input['requested_category_id'] ?? null,
                'preferred_location_id' => $input['preferred_location_id'] ?? null,
                'source_code' => $input['source_code'] ?? null,
                'status' => 'new',
                'assigned_membership_id' => $input['assigned_membership_id'] ?? null,
                'next_follow_up_at' => $input['next_follow_up_at'] ?? null,
                'created_by_membership_id' => $actor['id'],
                'version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->auditOutbox->recordOrganizationEvent(
                $actor['organization_id'], $actor['id'], $actor['user_id'],
                'sales_lead.created', 'sales_lead', $id, $requestId,
                ['fields' => [], 'state' => 'absent', 'archived' => false],
                ['fields' => $this->auditFields($input), 'state' => 'new', 'archived' => false],
            );
            $this->recordLifecycleEvent($actor['organization_id'], $id, 'created', $actor['id'], $requestId);

            return $this->present(DB::table('sales_leads')->where('id', $id)->firstOrFail());
        });
    }

    /** @return array<string,mixed> */
    public function get(string $sessionId, string $leadId, int $activityPage = 1, int $activityPerPage = 100): array
    {
        $actor = $this->tenantAuthorizer->requireOrganizationPermission(
            $sessionId,
            $this->tenantAuthorizer->activeMembershipForSession($sessionId)['organization_id'],
            'sales_leads.view',
        );
        $row = DB::table('sales_leads')->where('organization_id', $actor['organization_id'])->where('id', $leadId)->whereNull('archived_at')->first();
        if ($row === null) {
            throw ResourceDomainException::notFound();
        }

        $activityQuery = DB::table('sales_lead_lifecycle_events')->where('organization_id', $actor['organization_id'])->where('sales_lead_id', $leadId);
        $activityTotal = (clone $activityQuery)->count();
        $activityPerPage = min(100, max(1, $activityPerPage));
        $activityPage = min(max(1, $activityPage), max(1, (int) ceil($activityTotal / $activityPerPage)));
        $activity = $activityQuery->orderByDesc('occurred_at')->orderByDesc('id')->forPage($activityPage, $activityPerPage)->get();

        $lead = $this->present($row);
        $convertedCategoryId = null;
        if ($row->converted_student_id !== null) {
            $auditAfter = DB::table('audit_logs')
                ->where('organization_id', $actor['organization_id'])
                ->where('action', 'sales_lead.converted')
                ->where('entity_type', 'sales_lead')
                ->where('entity_id', $leadId)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->value('after_redacted_json');
            if (is_string($auditAfter)) {
                $auditPayload = json_decode($auditAfter, true);
                $auditFields = is_array($auditPayload) ? ($auditPayload['fields'] ?? null) : null;
                $candidateCategoryId = is_array($auditFields) ? ($auditFields['confirmed_category_id'] ?? null) : null;
                $convertedCategoryId = is_string($candidateCategoryId) ? $candidateCategoryId : null;
            }
        }

        return [
            ...$lead,
            'converted_category_id' => $convertedCategoryId,
            'activity' => array_values($activity->map(static fn ($event): array => [
                'id' => (string) $event->id, 'event_type' => (string) $event->event_type,
                'from_status' => $event->from_status, 'to_status' => $event->to_status,
                'reason_code' => $event->reason_code, 'occurred_at' => (string) $event->occurred_at,
            ])->all()),
            'activity_meta' => [
                'page' => $activityPage,
                'per_page' => $activityPerPage,
                'total' => $activityTotal,
                'last_page' => max(1, (int) ceil($activityTotal / $activityPerPage)),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(string $sessionId, string $leadId, array $input, string $requestId, ?string $expectedTag): array
    {
        $snapshot = $this->tenantAuthorizer->activeMembershipForSession($sessionId);

        return DB::transaction(function () use ($sessionId, $snapshot, $leadId, $input, $requestId, $expectedTag): array {
            $actor = $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $snapshot['organization_id'], 'sales_leads.edit');
            $row = DB::table('sales_leads')->where('organization_id', $actor['organization_id'])->where('id', $leadId)->whereNull('archived_at')->lockForUpdate()->first();
            if ($row === null) {
                throw ResourceDomainException::notFound();
            }
            $this->assertExpectedVersion($row, $expectedTag);
            if ($row->status === 'withdrawn' && isset($input['next_follow_up_at'])) {
                throw ResourceDomainException::rule('Reopen the withdrawn enquiry before scheduling another contact.');
            }
            $nextPhone = array_key_exists('phone', $input) ? $this->normalizePhone($input['phone']) : $row->phone_normalized;
            $nextEmail = array_key_exists('email', $input) ? $this->normalizeEmail($input['email']) : $row->email_normalized;
            if ($nextPhone === null && $nextEmail === null) {
                throw ResourceDomainException::rule('At least one contact channel (phone or email) is required.');
            }
            if (array_key_exists('assigned_membership_id', $input)) {
                $this->assertMembership($actor['organization_id'], $input['assigned_membership_id']);
            }
            $this->assertLocation($actor['organization_id'], $input['preferred_location_id'] ?? null);
            $map = [
                'first_name' => 'first_name', 'last_name' => 'last_name',
                'phone' => 'phone_display', 'email' => 'email_display',
                'preferred_contact_channel' => 'preferred_contact_channel',
                'requested_category_id' => 'requested_category_id', 'preferred_location_id' => 'preferred_location_id',
                'source_code' => 'source_code',
                'next_follow_up_at' => 'next_follow_up_at',
            ];
            $updates = [];
            foreach ($map as $source => $column) {
                if (! array_key_exists($source, $input)) {
                    continue;
                }
                $value = $input[$source];
                if (in_array($source, ['first_name', 'last_name'], true)) {
                    $value = trim((string) $value);
                } elseif (in_array($source, ['phone', 'email'], true)) {
                    $value = $this->nullableText($value);
                }
                $updates[$column] = $value;
            }
            if (array_key_exists('phone', $input)) {
                $updates['phone_normalized'] = $nextPhone;
            }
            if (array_key_exists('email', $input)) {
                $updates['email_normalized'] = $nextEmail;
            }
            $changed = false;
            foreach ($updates as $column => $value) {
                if ((string) ($row->{$column} ?? '') !== (string) ($value ?? '')) {
                    $changed = true;
                    break;
                }
            }
            if ($changed) {
                $updates['version'] = (int) $row->version + 1;
                $updates['updated_at'] = now();
                DB::table('sales_leads')->where('organization_id', $actor['organization_id'])->where('id', $leadId)->update($updates);
                $this->auditOutbox->recordOrganizationEvent(
                    $actor['organization_id'], $actor['id'], $actor['user_id'],
                    'sales_lead.updated', 'sales_lead', $leadId, $requestId,
                    ['fields' => $this->auditFields($input), 'state' => (string) $row->status, 'archived' => false],
                    ['fields' => $this->auditFields($input), 'state' => (string) $row->status, 'archived' => false],
                );
                $this->recordLifecycleEvent($actor['organization_id'], $leadId, 'updated', $actor['id'], $requestId);
            }

            return $this->present(DB::table('sales_leads')->where('organization_id', $actor['organization_id'])->where('id', $leadId)->firstOrFail());
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function transition(string $sessionId, string $leadId, string $targetStatus, ?string $reasonCode, string $requestId, ?string $expectedTag): array
    {
        $statuses = ['contacted', 'qualified', 'offer_sent', 'lost', 'withdrawn', 'new'];
        if (! in_array($targetStatus, $statuses, true)) {
            throw ResourceDomainException::rule('Unsupported sales lead target status.');
        }

        $snapshot = $this->tenantAuthorizer->activeMembershipForSession($sessionId);

        return DB::transaction(function () use ($sessionId, $snapshot, $leadId, $targetStatus, $reasonCode, $requestId, $expectedTag): array {
            $actor = $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $snapshot['organization_id'], 'sales_leads.transition');
            $row = DB::table('sales_leads')->where('organization_id', $actor['organization_id'])
                ->where('id', $leadId)->whereNull('archived_at')->lockForUpdate()->first();
            if ($row === null) {
                throw ResourceDomainException::notFound();
            }
            $this->assertExpectedVersion($row, $expectedTag);

            $fromStatus = (string) $row->status;
            $transitions = [
                'new' => ['contacted', 'qualified', 'lost', 'withdrawn'],
                'contacted' => ['qualified', 'offer_sent', 'lost', 'withdrawn'],
                'qualified' => ['contacted', 'offer_sent', 'lost', 'withdrawn'],
                'offer_sent' => ['qualified', 'lost', 'withdrawn'],
                'lost' => ['new'],
                'withdrawn' => ['new'],
                'enrolled' => [],
            ];
            if (! in_array($targetStatus, $transitions[$fromStatus] ?? [], true)) {
                throw ResourceDomainException::conflict('The requested sales lead lifecycle transition is not allowed.');
            }

            $allowedReasons = match ($targetStatus) {
                'lost' => ['competitor', 'not_interested', 'price', 'schedule', 'unreachable', 'other'],
                'withdrawn' => ['duplicate_enquiry', 'other', 'requested_no_contact'],
                'new' => ['new_information', 'operator_reopened', 'other'],
                default => [],
            };
            $reasonRequired = in_array($targetStatus, ['lost', 'withdrawn'], true)
                || ($targetStatus === 'new' && in_array($fromStatus, ['lost', 'withdrawn'], true));
            if ($reasonRequired && ($reasonCode === null || ! in_array($reasonCode, $allowedReasons, true))) {
                throw ResourceDomainException::rule('A valid reason code is required for this sales lead transition.');
            }
            if (! $reasonRequired && $reasonCode !== null) {
                throw ResourceDomainException::rule('A reason code is not accepted for this sales lead transition.');
            }

            $now = now();
            $lostReasonCode = $targetStatus === 'lost' ? $reasonCode : null;
            $suppressFollowUp = in_array($targetStatus, ['lost', 'withdrawn'], true);
            DB::table('sales_leads')->where('organization_id', $actor['organization_id'])->where('id', $leadId)->update([
                'status' => $targetStatus,
                'lost_reason_code' => $lostReasonCode,
                'next_follow_up_at' => $suppressFollowUp ? null : $row->next_follow_up_at,
                'version' => (int) $row->version + 1,
                'updated_at' => $now,
            ]);

            $this->auditOutbox->recordOrganizationEvent(
                $actor['organization_id'], $actor['id'], $actor['user_id'],
                'sales_lead.status_changed', 'sales_lead', $leadId, $requestId,
                ['fields' => ['status' => $fromStatus, 'lost_reason_code' => $row->lost_reason_code, 'next_follow_up_at' => $row->next_follow_up_at], 'state' => $fromStatus, 'archived' => false],
                ['fields' => ['status' => $targetStatus, 'lost_reason_code' => $lostReasonCode, 'next_follow_up_at' => $suppressFollowUp ? null : $row->next_follow_up_at], 'state' => $targetStatus, 'archived' => false],
            );

            if ($suppressFollowUp) {
                $openTasks = DB::table('sales_lead_tasks')->where('organization_id', $actor['organization_id'])
                    ->where('sales_lead_id', $leadId)->whereIn('status', ['open', 'snoozed'])->orderBy('id')->lockForUpdate()->get();
                foreach ($openTasks as $task) {
                    DB::table('sales_lead_tasks')->where('organization_id', $actor['organization_id'])->where('id', $task->id)->update([
                        'status' => 'cancelled',
                        'completed_at' => null,
                        'version' => (int) $task->version + 1,
                        'updated_at' => $now,
                    ]);
                    $this->recordTaskHistory($actor['organization_id'], (string) $task->id, 'cancelled', (string) $task->status, 'cancelled', (string) $task->due_at, (string) $task->due_at, (int) ($task->priority ?? 2), $actor['id'], 'lead_closed', $requestId, (int) $task->version + 1);
                    $this->auditOutbox->recordOrganizationEvent(
                        $actor['organization_id'], $actor['id'], $actor['user_id'],
                        'sales_lead_task.cancelled', 'sales_lead_task', (string) $task->id, $requestId,
                        ['fields' => ['status' => 'open'], 'state' => 'open', 'archived' => false],
                        ['fields' => ['status' => 'cancelled'], 'state' => 'cancelled', 'archived' => false],
                    );
                    $this->recordLifecycleEvent($actor['organization_id'], $leadId, 'task_cancelled', $actor['id'], $requestId);
                }
            }
            DB::table('sales_lead_lifecycle_events')->insert([
                'id' => (string) Str::uuid7(),
                'organization_id' => $actor['organization_id'],
                'sales_lead_id' => $leadId,
                'event_type' => 'status_transitioned',
                'from_status' => $fromStatus,
                'to_status' => $targetStatus,
                'actor_membership_id' => $actor['id'],
                'reason_code' => $reasonCode,
                'request_id' => $requestId,
                'occurred_at' => $now,
            ]);

            return $this->present(DB::table('sales_leads')->where('organization_id', $actor['organization_id'])->where('id', $leadId)->firstOrFail());
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function assign(string $sessionId, string $leadId, string $membershipId, string $requestId, ?string $expectedTag): array
    {

        $snapshot = $this->tenantAuthorizer->activeMembershipForSession($sessionId);

        return DB::transaction(function () use ($sessionId, $snapshot, $leadId, $membershipId, $requestId, $expectedTag): array {
            $actor = $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $snapshot['organization_id'], 'sales_leads.assign');
            $row = DB::table('sales_leads')->where('organization_id', $actor['organization_id'])
                ->where('id', $leadId)->whereNull('archived_at')->lockForUpdate()->first();
            if ($row === null) {
                throw ResourceDomainException::notFound();
            }
            $this->assertExpectedVersion($row, $expectedTag);
            $this->assertMembership($actor['organization_id'], $membershipId);
            if ((string) ($row->assigned_membership_id ?? '') !== $membershipId) {
                DB::table('sales_leads')->where('organization_id', $actor['organization_id'])->where('id', $leadId)->update([
                    'assigned_membership_id' => $membershipId,
                    'version' => (int) $row->version + 1,
                    'updated_at' => now(),
                ]);
                $this->auditOutbox->recordOrganizationEvent(
                    $actor['organization_id'], $actor['id'], $actor['user_id'],
                    'sales_lead.assigned', 'sales_lead', $leadId, $requestId,
                    ['fields' => ['assigned_membership_id' => $row->assigned_membership_id], 'state' => (string) $row->status, 'archived' => false],
                    ['fields' => ['assigned_membership_id' => $membershipId], 'state' => (string) $row->status, 'archived' => false],
                );
                $this->recordLifecycleEvent($actor['organization_id'], $leadId, 'assigned', $actor['id'], $requestId);
            }

            return $this->present(DB::table('sales_leads')->where('organization_id', $actor['organization_id'])->where('id', $leadId)->firstOrFail());
        });
    }

    /** @return array<string,mixed> */
    public function contacts(string $sessionId, string $leadId, int $page): array
    {
        $org = $this->tenantAuthorizer->activeMembershipForSession($sessionId)['organization_id'];
        $actor = $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $org, 'sales_leads.view');
        if (! DB::table('sales_leads')->where('organization_id', $org)->where('id', $leadId)->whereNull('archived_at')->exists()) {
            throw ResourceDomainException::notFound();
        }
        $query = DB::table('sales_lead_contacts as c')->where('c.organization_id', $org)->where('c.sales_lead_id', $leadId);
        $total = (clone $query)->count();
        $rows = $query->leftJoin('sales_lead_contacts as revision', function ($join): void {
            $join->on('revision.corrects_id', 'c.id')->on('revision.organization_id', 'c.organization_id')
                ->on('revision.sales_lead_id', 'c.sales_lead_id');
        })->orderByDesc('c.recorded_at')->orderByDesc('c.id')->forPage($page, 20)
            ->get(['c.id', 'c.occurred_at', 'c.recorded_at', 'c.channel', 'c.direction', 'c.outcome', 'c.follow_up_at',
                'c.corrects_id', 'c.correction_reason', 'c.actor_membership_id', 'revision.id as replaced_by']);
        foreach ($rows as $row) {
            $row->is_self = $row->actor_membership_id === $actor['id'];
        }

        return ['data' => $rows->all(), 'page' => $page, 'last_page' => max(1, (int) ceil($total / 20)), 'total' => $total];
    }

    /**
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    public function recordContact(string $sessionId, string $member, string $leadId, array $input, string $requestId, ?string $tag): array
    {
        return DB::transaction(function () use ($sessionId, $member, $leadId, $input, $requestId, $tag): array {
            $org = $this->tenantAuthorizer->activeMembershipForSession($sessionId)['organization_id'];
            $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $org, 'sales_leads.view');
            $actor = $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $org, 'sales_leads.edit');
            $lead = DB::table('sales_leads')->where('organization_id', $org)->where('id', $leadId)->whereNull('archived_at')->lockForUpdate()->first();
            if ($actor['id'] !== $member || $lead === null) {
                throw ResourceDomainException::notFound();
            }
            $this->assertExpectedVersion($lead, $tag);
            $previous = $input['corrects_id'] ?? null;
            if ($previous !== null) {
                $history = DB::table('sales_lead_contacts')->where('organization_id', $org)->where('sales_lead_id', $leadId);
                if (! (clone $history)->where('id', $previous)->exists()) {
                    throw ResourceDomainException::notFound();
                }
                if ($history->where('corrects_id', $previous)->exists()) {
                    throw ResourceDomainException::conflict('Contact already corrected.');
                }
            }
            $next = $input['follow_up_at'] ?? null;
            $updates = ['version' => (int) $lead->version + 1, 'updated_at' => now()];
            if ($input['schedule']) {
                if ($lead->status === 'withdrawn' || $next === null) {
                    throw ResourceDomainException::rule('An eligible lead and follow-up date are required.');
                }
                $updates['next_follow_up_at'] = $next;
            }
            $id = (string) Str::uuid7();
            DB::table('sales_lead_contacts')->insert([
                'id' => $id, 'organization_id' => $org, 'sales_lead_id' => $leadId,
                'actor_membership_id' => $member, 'recorded_at' => now(),
                'occurred_at' => $input['occurred_at'], 'channel' => $input['channel'],
                'direction' => $input['direction'], 'outcome' => $input['outcome'],
                'follow_up_at' => $next, 'corrects_id' => $previous,
                'correction_reason' => $input['correction_reason'] ?? null,
            ]);
            DB::table('sales_leads')->where('organization_id', $org)->where('id', $leadId)->update($updates);
            $fields = $input['schedule'] ? ['contact_id' => $id, 'next_follow_up_at' => true] : ['contact_id' => $id];
            $this->auditOutbox->recordOrganizationEvent(
                $org, $member, $actor['user_id'], 'sales_lead.updated', 'sales_lead', $leadId, $requestId,
                ['fields' => ['corrects_id' => $previous]], ['fields' => $fields],
            );

            return ['id' => $leadId, 'version' => $updates['version'], 'contact_id' => $id];
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    /** @return array{data:list<array<string,mixed>>,meta:array<string,mixed>} */
    public function officeTasks(string $sessionId, string $period, string $scope, int $page, int $perPage): array
    {
        $snapshot = $this->tenantAuthorizer->activeMembershipForSession($sessionId);
        $actor = $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $snapshot['organization_id'], 'sales_lead_tasks.view');
        $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $snapshot['organization_id'], 'sales_leads.view');
        $canViewStudents = true;
        try {
            $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $snapshot['organization_id'], 'students.view');
        } catch (AuthorizationException) {
            $canViewStudents = false;
        }
        $organizationId = $actor['organization_id'];
        $timezone = (string) DB::table('organizations')->where('id', $organizationId)->value('timezone');
        $nowUtc = CarbonImmutable::now('UTC');
        $localNow = $nowUtc->setTimezone($timezone);
        $query = DB::table('sales_lead_tasks as t')
            ->leftJoin('sales_leads as l', function ($join): void {
                $join->on('l.id', '=', 't.sales_lead_id')->on('l.organization_id', '=', 't.organization_id');
            })
            ->leftJoin('students as s', function ($join): void {
                $join->on('s.id', '=', 't.student_id')->on('s.organization_id', '=', 't.organization_id');
            })
            ->where('t.organization_id', $organizationId)
            ->when(! $canViewStudents, static fn ($query) => $query->whereNull('t.student_id'))
            ->whereIn('t.status', ['open', 'snoozed'])
            ->where(function (Builder $q): void {
                $q->whereNull('l.id')->orWhereNull('l.archived_at');
            })
            ->where(function (Builder $q): void {
                $q->whereNull('s.id')->orWhereNull('s.archived_at');
            })
            ->select([
                't.id', 't.sales_lead_id', 't.student_id', 't.title', 't.due_at', 't.priority',
                't.status', 't.assigned_membership_id', 't.version',
                'l.first_name as lead_first_name', 'l.last_name as lead_last_name',
                's.first_name as student_first_name', 's.last_name as student_last_name',
            ]);
        if ($scope === 'mine') {
            $query->where('t.assigned_membership_id', $actor['id']);
        } elseif ($scope === 'unassigned') {
            $query->whereNull('t.assigned_membership_id');
        }
        if ($period === 'overdue') {
            $query->where('t.due_at', '<', $localNow->startOfDay()->utc()->toIso8601String());
        } elseif ($period === 'today') {
            $start = $localNow->startOfDay();
            $query->where('t.due_at', '>=', $start->utc()->toIso8601String())
                ->where('t.due_at', '<', $start->addDay()->utc()->toIso8601String());
        } elseif ($period === 'upcoming') {
            $query->where('t.due_at', '>=', $localNow->startOfDay()->addDay()->utc()->toIso8601String());
        }
        $total = (clone $query)->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min($page, $lastPage);
        $items = $query->orderByDesc('t.priority')->orderBy('t.due_at')->orderBy('t.id')
            ->forPage($page, $perPage)->get();
        $data = array_values($items->map(static fn ($task): array => [
            'id' => (string) $task->id,
            'sales_lead_id' => $task->sales_lead_id === null ? null : (string) $task->sales_lead_id,
            'student_id' => $task->student_id === null ? null : (string) $task->student_id,
            'subject_name' => trim(($task->student_id !== null ? (string) $task->student_first_name : (string) $task->lead_first_name).' '.($task->student_id !== null ? (string) $task->student_last_name : (string) $task->lead_last_name)),
            'subject_type' => $task->student_id !== null ? 'student' : 'lead',
            'title' => (string) $task->title,
            'due_at' => CarbonImmutable::parse($task->due_at)->toIso8601String(),
            'priority' => (int) $task->priority,
            'status' => (string) $task->status,
            'assigned_membership_id' => $task->assigned_membership_id === null ? null : (string) $task->assigned_membership_id,
            'version' => (int) $task->version,
            'overdue' => CarbonImmutable::parse($task->due_at)->lt($localNow->startOfDay()),
        ])->all());

        return ['data' => $data, 'meta' => [
            'page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => $lastPage,
            'timezone' => $timezone, 'as_of' => $localNow->toIso8601String(),
        ]];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function createOfficeTask(string $sessionId, array $input, string $requestId): array
    {
        $snapshot = $this->tenantAuthorizer->activeMembershipForSession($sessionId);

        return DB::transaction(function () use ($sessionId, $snapshot, $input, $requestId): array {
            $actor = $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $snapshot['organization_id'], 'sales_lead_tasks.manage');
            $organizationId = $actor['organization_id'];
            $leadId = $input['sales_lead_id'] ?? null;
            $studentId = $input['student_id'] ?? null;
            if ($leadId === null && $studentId === null) {
                throw ResourceDomainException::rule('A task must be linked to a lead or a student.');
            }
            $leadRow = null;
            if ($leadId !== null) {
                $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.view');
                $leadRow = DB::table('sales_leads')->where('organization_id', $organizationId)->where('id', $leadId)->whereNull('archived_at')->first(['id', 'converted_student_id']);
                if ($leadRow === null) {
                    throw ResourceDomainException::notFound();
                }
            }
            if ($studentId !== null) {
                $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $organizationId, 'students.view');
                if (! DB::table('students')->where('organization_id', $organizationId)->where('id', $studentId)->whereNull('archived_at')->exists()) {
                    throw ResourceDomainException::notFound();
                }
                if ($leadRow !== null && (string) $leadRow->converted_student_id !== (string) $studentId) {
                    throw ResourceDomainException::rule('A lead and student can be linked together only when the lead is converted to that student.');
                }
            }
            if (trim((string) $input['title']) === '') {
                throw ResourceDomainException::rule('Task title is required.');
            }
            $assignee = $input['assigned_membership_id'] ?? null;
            if ($assignee !== null) {
                $this->assertMembership($organizationId, $assignee);
            }
            $id = (string) Str::uuid7();
            $now = now();
            $priority = (int) ($input['priority'] ?? 2);
            DB::table('sales_lead_tasks')->insert([
                'id' => $id, 'organization_id' => $organizationId, 'sales_lead_id' => $leadId,
                'student_id' => $studentId, 'title' => trim((string) $input['title']),
                'due_at' => $input['due_at'], 'priority' => $priority, 'status' => 'open',
                'assigned_membership_id' => $assignee, 'created_by_membership_id' => $actor['id'],
                'version' => 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->recordTaskHistory($organizationId, $id, 'created', null, 'open', null, $input['due_at'], $priority, $actor['id'], null, $requestId, 1);
            $this->auditOutbox->recordOrganizationEvent(
                $organizationId, $actor['id'], $actor['user_id'], 'sales_lead_task.created',
                'sales_lead_task', $id, $requestId, ['fields' => [], 'state' => 'absent', 'archived' => false],
                ['fields' => ['sales_lead_id' => $leadId, 'student_id' => $studentId, 'title' => $input['title'], 'due_at' => $input['due_at'], 'priority' => $priority], 'state' => 'open', 'archived' => false],
            );

            return $this->presentTask(DB::table('sales_lead_tasks')->where('organization_id', $organizationId)->where('id', $id)->firstOrFail());
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function mutateOfficeTask(string $sessionId, string $taskId, array $input, string $requestId): array
    {
        $snapshot = $this->tenantAuthorizer->activeMembershipForSession($sessionId);

        return DB::transaction(function () use ($sessionId, $snapshot, $taskId, $input, $requestId): array {
            $actor = $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $snapshot['organization_id'], 'sales_lead_tasks.manage');
            $task = DB::table('sales_lead_tasks')->where('organization_id', $actor['organization_id'])->where('id', $taskId)->lockForUpdate()->first();
            if ($task === null) {
                throw ResourceDomainException::notFound();
            }
            if ($task->sales_lead_id !== null) {
                $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $actor['organization_id'], 'sales_leads.view');
            }
            if ($task->student_id !== null) {
                $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $actor['organization_id'], 'students.view');
            }
            if ((int) $task->version !== (int) $input['expected_version']) {
                throw ResourceDomainException::conflict('Task changed since it was loaded. Refresh before retrying.');
            }
            if (! in_array($task->status, ['open', 'snoozed'], true)) {
                throw ResourceDomainException::conflict('Only active tasks can be changed.');
            }
            $action = $input['action'];
            if (! in_array($action, ['complete', 'snooze', 'cancel'], true)) {
                throw ResourceDomainException::rule('Unsupported task action.');
            }
            $now = now();
            $nextDue = $action === 'snooze' ? $input['due_at'] : $task->due_at;
            if ($action === 'snooze' && CarbonImmutable::parse($nextDue)->lte(CarbonImmutable::parse($task->due_at))) {
                throw ResourceDomainException::rule('Snooze must move the due date later than its current value.');
            }
            $nextStatus = $action === 'complete' ? 'completed' : ($action === 'cancel' ? 'cancelled' : 'snoozed');
            $version = (int) $task->version + 1;
            DB::table('sales_lead_tasks')->where('organization_id', $actor['organization_id'])->where('id', $taskId)->update([
                'status' => $nextStatus, 'due_at' => $nextDue,
                'completed_at' => $action === 'complete' ? $now : null,
                'version' => $version, 'updated_at' => $now,
            ]);
            $this->recordTaskHistory($actor['organization_id'], $taskId, $action === 'complete' ? 'completed' : ($action === 'cancel' ? 'cancelled' : 'snoozed'),
                (string) $task->status, $nextStatus, (string) $task->due_at, (string) $nextDue, (int) $task->priority,
                $actor['id'], $input['reason'] ?? null, $requestId, $version);
            $auditAction = match ($action) {
                'snooze' => 'sales_lead_task.snoozed',
                'cancel' => 'sales_lead_task.cancelled',
                default => 'sales_lead_task.completed',
            };
            $this->auditOutbox->recordOrganizationEvent(
                $actor['organization_id'], $actor['id'], $actor['user_id'], $auditAction,
                'sales_lead_task', $taskId, $requestId,
                ['fields' => ['status' => $task->status, 'due_at' => (string) $task->due_at], 'state' => $task->status, 'archived' => false],
                ['fields' => ['status' => $nextStatus, 'due_at' => (string) $nextDue], 'state' => $nextStatus, 'archived' => false],
            );

            return $this->presentTask(DB::table('sales_lead_tasks')->where('organization_id', $actor['organization_id'])->where('id', $taskId)->firstOrFail());
        });
    }

    /** @return list<array<string,mixed>> */
    public function officeTaskHistory(string $sessionId, string $taskId): array
    {
        $snapshot = $this->tenantAuthorizer->activeMembershipForSession($sessionId);
        $actor = $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $snapshot['organization_id'], 'sales_lead_tasks.view');
        $task = DB::table('sales_lead_tasks')->where('organization_id', $actor['organization_id'])
            ->where('id', $taskId)->first(['sales_lead_id', 'student_id']);
        if ($task === null) {
            throw ResourceDomainException::notFound();
        }
        if ($task->sales_lead_id !== null) {
            $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $actor['organization_id'], 'sales_leads.view');
        }
        if ($task->student_id !== null) {
            $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $actor['organization_id'], 'students.view');
        }

        return array_values(DB::table('sales_lead_task_history')->where('organization_id', $actor['organization_id'])->where('task_id', $taskId)
            ->orderBy('occurred_at')->orderBy('id')->get()->map(static fn ($event): array => [
                'event_type' => (string) $event->event_type, 'from_status' => $event->from_status,
                'to_status' => (string) $event->to_status, 'previous_due_at' => $event->previous_due_at,
                'due_at' => $event->due_at, 'priority' => (int) $event->priority,
                'actor_membership_id' => (string) $event->actor_membership_id, 'reason' => $event->reason,
                'task_version' => (int) $event->task_version, 'occurred_at' => (string) $event->occurred_at,
            ])->all());
    }

    private function recordTaskHistory(string $organizationId, string $taskId, string $event, ?string $fromStatus, string $toStatus, ?string $previousDue, ?string $due, int $priority, string $actor, ?string $reason, string $requestId, int $version): void
    {
        DB::table('sales_lead_task_history')->insert([
            'id' => (string) Str::uuid7(), 'organization_id' => $organizationId, 'task_id' => $taskId,
            'event_type' => $event, 'from_status' => $fromStatus, 'to_status' => $toStatus,
            'previous_due_at' => $previousDue, 'due_at' => $due, 'priority' => $priority,
            'actor_membership_id' => $actor, 'reason' => $reason, 'request_id' => $requestId,
            'task_version' => $version, 'occurred_at' => now(),
        ]);
    }

    /** @return list<array<string, mixed>> */
    public function listTasks(string $sessionId, string $leadId): array
    {
        $snapshot = $this->tenantAuthorizer->activeMembershipForSession($sessionId);
        $actor = $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $snapshot['organization_id'], 'sales_lead_tasks.view');
        $leadExists = DB::table('sales_leads')->where('organization_id', $actor['organization_id'])
            ->where('id', $leadId)->whereNull('archived_at')->exists();
        if (! $leadExists) {
            throw ResourceDomainException::notFound();
        }

        return array_values(DB::table('sales_lead_tasks')->where('organization_id', $actor['organization_id'])
            ->where('sales_lead_id', $leadId)->orderBy('due_at')->orderBy('id')->get()
            ->map(fn ($task): array => $this->presentTask($task))->all());
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function createTask(string $sessionId, string $leadId, array $input, string $requestId): array
    {
        $snapshot = $this->tenantAuthorizer->activeMembershipForSession($sessionId);

        return DB::transaction(function () use ($sessionId, $snapshot, $leadId, $input, $requestId): array {
            $actor = $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $snapshot['organization_id'], 'sales_lead_tasks.manage');
            $lead = DB::table('sales_leads')->where('organization_id', $actor['organization_id'])
                ->where('id', $leadId)->whereNull('archived_at')->lockForUpdate()->first();
            if ($lead === null) {
                throw ResourceDomainException::notFound();
            }
            if (in_array($lead->status, ['lost', 'withdrawn', 'enrolled'], true)) {
                throw ResourceDomainException::rule('Follow-up tasks cannot be added to a closed lead.');
            }
            $title = trim((string) $input['title']);
            if ($title === '') {
                throw ResourceDomainException::rule('Follow-up task title is required.');
            }
            if (! is_string($input['assigned_membership_id'] ?? null)) {
                throw ResourceDomainException::rule('A follow-up task assignee is required.');
            }
            $this->assertMembership($actor['organization_id'], $input['assigned_membership_id']);
            $id = (string) Str::uuid7();
            $now = now();
            DB::table('sales_lead_tasks')->insert([
                'id' => $id,
                'organization_id' => $actor['organization_id'],
                'sales_lead_id' => $leadId,
                'title' => $title,
                'due_at' => $input['due_at'],
                'priority' => (int) ($input['priority'] ?? 2),
                'status' => 'open',
                'assigned_membership_id' => $input['assigned_membership_id'],
                'created_by_membership_id' => $actor['id'],
                'version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->recordTaskHistory($actor['organization_id'], $id, 'created', null, 'open', null, (string) $input['due_at'], (int) ($input['priority'] ?? 2), $actor['id'], null, $requestId, 1);
            $this->auditOutbox->recordOrganizationEvent(
                $actor['organization_id'], $actor['id'], $actor['user_id'],
                'sales_lead_task.created', 'sales_lead_task', $id, $requestId,
                ['fields' => [], 'state' => 'absent', 'archived' => false],
                ['fields' => ['sales_lead_id' => $leadId, 'title' => $title, 'due_at' => (string) $input['due_at']], 'state' => 'open', 'archived' => false],
            );
            $this->recordLifecycleEvent($actor['organization_id'], $leadId, 'task_created', $actor['id'], $requestId);

            return $this->presentTask(DB::table('sales_lead_tasks')->where('organization_id', $actor['organization_id'])->where('id', $id)->firstOrFail());
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function changeTaskStatus(string $sessionId, string $leadId, string $taskId, string $status, string $requestId, ?string $expectedTag): array
    {

        if (! in_array($status, ['completed', 'cancelled'], true)) {
            throw ResourceDomainException::rule('Unsupported follow-up task status.');
        }
        $snapshot = $this->tenantAuthorizer->activeMembershipForSession($sessionId);

        return DB::transaction(function () use ($sessionId, $snapshot, $leadId, $taskId, $status, $requestId, $expectedTag): array {
            $actor = $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $snapshot['organization_id'], 'sales_lead_tasks.manage');
            $lead = DB::table('sales_leads')->where('organization_id', $actor['organization_id'])
                ->where('id', $leadId)->whereNull('archived_at')->lockForUpdate()->first();
            if ($lead === null) {
                throw ResourceDomainException::notFound();
            }
            $task = DB::table('sales_lead_tasks')->where('organization_id', $actor['organization_id'])
                ->where('sales_lead_id', $leadId)->where('id', $taskId)->lockForUpdate()->first();
            if ($task === null) {
                throw ResourceDomainException::notFound();
            }
            $this->assertExpectedVersion($task, $expectedTag);
            if ($task->status !== 'open') {
                throw ResourceDomainException::conflict('Only open follow-up tasks can be completed or cancelled.');
            }
            $now = now();
            DB::table('sales_lead_tasks')->where('organization_id', $actor['organization_id'])->where('id', $taskId)->update([
                'status' => $status,
                'completed_at' => $status === 'completed' ? $now : null,
                'version' => (int) $task->version + 1,
                'updated_at' => $now,
            ]);
            $this->recordTaskHistory($actor['organization_id'], $taskId, $status, (string) $task->status, $status, (string) $task->due_at, (string) $task->due_at, (int) ($task->priority ?? 2), $actor['id'], null, $requestId, (int) $task->version + 1);
            $this->auditOutbox->recordOrganizationEvent(
                $actor['organization_id'], $actor['id'], $actor['user_id'],
                'sales_lead_task.'.$status, 'sales_lead_task', $taskId, $requestId,
                ['fields' => ['status' => 'open'], 'state' => 'open', 'archived' => false],
                ['fields' => ['status' => $status], 'state' => $status, 'archived' => false],
            );
            $this->recordLifecycleEvent($actor['organization_id'], $leadId, 'task_'.$status, $actor['id'], $requestId);

            return $this->presentTask(DB::table('sales_lead_tasks')->where('organization_id', $actor['organization_id'])->where('id', $taskId)->firstOrFail());
        });
    }

    /**
     * @param  list<array{id:string,expected_version:int}>  $selection
     * @return array{completed_count:int,completed_at:string}
     */
    public function bulkCompleteTasks(string $sessionId, array $selection, string $requestId): array
    {
        $snapshot = $this->tenantAuthorizer->activeMembershipForSession($sessionId);
        $organizationId = $snapshot['organization_id'];
        $ids = array_column($selection, 'id');
        sort($ids, SORT_STRING);

        return DB::transaction(function () use ($sessionId, $snapshot, $selection, $ids, $requestId): array {
            $actor = $this->tenantAuthorizer->requireOrganizationPermission(
                $sessionId,
                $snapshot['organization_id'],
                'sales_lead_tasks.manage',
            );
            $taskReferences = DB::table('sales_lead_tasks')
                ->where('organization_id', $actor['organization_id'])
                ->whereIn('id', $ids)
                ->whereNotNull('sales_lead_id')
                ->orderBy('sales_lead_id')
                ->orderBy('id')
                ->get(['id', 'sales_lead_id']);

            if ($taskReferences->count() !== count($ids)) {
                throw ResourceDomainException::notFound();
            }

            $leadIds = $taskReferences->pluck('sales_lead_id')->unique()->sort()->values()->all();
            $leads = DB::table('sales_leads')
                ->where('organization_id', $actor['organization_id'])
                ->whereIn('id', $leadIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id', 'archived_at']);

            if ($leads->count() !== count($leadIds) || $leads->contains(fn ($lead): bool => $lead->archived_at !== null)) {
                throw ResourceDomainException::notFound();
            }

            $tasks = DB::table('sales_lead_tasks')
                ->where('organization_id', $actor['organization_id'])
                ->whereIn('id', $ids)
                ->orderBy('sales_lead_id')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($tasks->count() !== count($ids)) {
                throw ResourceDomainException::notFound();
            }

            $expectedVersions = [];
            foreach ($selection as $item) {
                $expectedVersions[$item['id']] = $item['expected_version'];
            }

            foreach ($tasks as $task) {
                if (! in_array($task->status, ['open', 'snoozed'], true) || (int) $task->version !== ($expectedVersions[(string) $task->id] ?? 0)) {
                    throw ResourceDomainException::conflict('The selected follow-up tasks changed. Refresh the contact queue and review the selection again.');
                }
            }

            $now = now();
            foreach ($tasks as $task) {
                DB::table('sales_lead_tasks')
                    ->where('organization_id', $actor['organization_id'])
                    ->where('id', $task->id)
                    ->update([
                        'status' => 'completed',
                        'completed_at' => $now,
                        'version' => (int) $task->version + 1,
                        'updated_at' => $now,
                    ]);
                $this->recordTaskHistory($actor['organization_id'], (string) $task->id, 'completed', (string) $task->status, 'completed', (string) $task->due_at, (string) $task->due_at, (int) ($task->priority ?? 2), $actor['id'], null, $requestId, (int) $task->version + 1);
                $this->auditOutbox->recordOrganizationEvent(
                    $actor['organization_id'],
                    $actor['id'],
                    $actor['user_id'],
                    'sales_lead_task.completed',
                    'sales_lead_task',
                    (string) $task->id,
                    $requestId,
                    ['fields' => ['status' => 'open'], 'state' => 'open', 'archived' => false],
                    ['fields' => ['status' => 'completed'], 'state' => 'completed', 'archived' => false],
                );
                $this->recordLifecycleEvent(
                    $actor['organization_id'],
                    (string) $task->sales_lead_id,
                    'task_completed',
                    $actor['id'],
                    $requestId,
                );
            }

            return [
                'completed_count' => $tasks->count(),
                'completed_at' => CarbonImmutable::parse($now)->toIso8601String(),
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function convert(string $sessionId, string $leadId, string $mode, ?string $studentId, bool $confirmDuplicate, string $requestId, ?string $expectedTag, ?string $confirmedCategoryId = null): array
    {
        $snapshot = $this->tenantAuthorizer->activeMembershipForSession($sessionId);

        return DB::transaction(function () use ($sessionId, $snapshot, $leadId, $mode, $studentId, $confirmDuplicate, $requestId, $expectedTag, $confirmedCategoryId): array {
            $organizationId = $snapshot['organization_id'];
            DB::table('organizations')->where('id', $organizationId)->lockForUpdate()->firstOrFail();
            $actor = $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.convert');
            $row = DB::table('sales_leads')->where('organization_id', $organizationId)->where('id', $leadId)->whereNull('archived_at')->lockForUpdate()->first();
            if ($row === null) {
                throw ResourceDomainException::notFound();
            }
            $this->assertExpectedVersion($row, $expectedTag);
            if ($row->converted_student_id !== null || ! in_array($row->status, ['new', 'contacted', 'qualified', 'offer_sent'], true)) {
                throw ResourceDomainException::conflict('Lead is not eligible for conversion.');
            }
            $requestedCategoryId = $row->requested_category_id === null ? null : (string) $row->requested_category_id;
            if ($requestedCategoryId !== null && $confirmedCategoryId === null) {
                throw ResourceDomainException::rule('Confirm the requested driving category before conversion.');
            }
            if ($confirmedCategoryId !== null) {
                $categoryExists = DB::table('driving_categories')->where('id', $confirmedCategoryId)->where('active', true)->sharedLock()->exists();
                if (! $categoryExists) {
                    throw ResourceDomainException::rule('Confirmed driving category must be active.');
                }
            }
            $students = app(StudentService::class);
            if ($mode === 'create_student' && $studentId === null) {
                $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $organizationId, 'students.create');
                if (! $confirmDuplicate && $this->matchingStudents($organizationId, $row)->exists()) {
                    throw ResourceDomainException::conflict('Possible duplicate student. Select an existing student or explicitly confirm creation of a distinct person.');
                }
                $student = $students->create($sessionId, [
                    'first_name' => $row->first_name,
                    'last_name' => $row->last_name,
                    'phone' => $row->phone_display,
                    'contact_email' => $row->email_normalized,
                    // Carry the lead's active OSK location into the new Student profile.
                    // StudentService revalidates that it belongs to this tenant and is active.
                    'location_id' => $row->preferred_location_id,
                ], $requestId);
                $studentId = (string) $student['id'];
            } elseif ($mode === 'attach_existing_student' && $studentId !== null) {
                $target = DB::table('students')->where('organization_id', $organizationId)->where('id', $studentId)->whereNull('archived_at')->lockForUpdate()->first();
                if ($target === null) {
                    throw ResourceDomainException::notFound();
                }
                $scope = app(StudentCourseScopeAuthorizer::class);
                $scope->requireStudentTarget($sessionId, 'students.view', $studentId);
                $scope->requireStudentTarget($sessionId, 'students.edit', $studentId);
                if (! $this->matchingStudents($organizationId, $row)->where('id', $studentId)->exists()) {
                    throw ResourceDomainException::conflict('Student contact no longer matches. Refresh duplicate candidates.');
                }
            } else {
                throw ResourceDomainException::rule('Explicit create or attach mode is required.');
            }
            $now = now();
            DB::table('sales_leads')->where('organization_id', $organizationId)->where('id', $leadId)->update([
                'converted_student_id' => $studentId,
                'status' => 'enrolled',
                'version' => (int) $row->version + 1,
                'updated_at' => $now,
            ]);
            $this->auditOutbox->recordOrganizationEvent(
                $organizationId, $actor['id'], $actor['user_id'],
                'sales_lead.converted', 'sales_lead', $leadId, $requestId,
                ['fields' => ['converted_student_id' => null], 'state' => (string) $row->status, 'archived' => false],
                ['fields' => ['converted_student_id' => $studentId, 'mode' => $mode, 'requested_category_id' => $requestedCategoryId, 'confirmed_category_id' => $confirmedCategoryId], 'state' => 'enrolled', 'archived' => false],
            );
            DB::table('sales_lead_lifecycle_events')->insert([
                'id' => (string) Str::uuid7(),
                'organization_id' => $organizationId,
                'sales_lead_id' => $leadId,
                'event_type' => 'status_transitioned',
                'from_status' => $row->status,
                'to_status' => 'enrolled',
                'actor_membership_id' => $actor['id'],
                'request_id' => $requestId,
                'occurred_at' => $now,
            ]);

            return $this->present(DB::table('sales_leads')->where('organization_id', $organizationId)->where('id', $leadId)->firstOrFail());
        });
    }

    private function matchingStudents(string $organizationId, \stdClass $lead): Builder
    {
        $phone = preg_replace('/\D+/', '', (string) $lead->phone_normalized) ?? '';
        $email = $this->normalizeEmail($lead->email_normalized);
        $query = DB::table('students')->where('organization_id', $organizationId);
        if ($phone === '' && $email === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(static function (Builder $contacts) use ($phone, $email): void {
            if ($email !== null) {
                $contacts->whereRaw('lower(trim(contact_email_normalized)) = ?', [$email]);
            }
            if ($phone !== '') {
                $contacts->orWhereRaw("regexp_replace(phone, '[^0-9]+', '', 'g') = ?", [$phone]);
            }
        });
    }

    /** @return list<array<string, mixed>> */
    public function duplicateCandidates(string $sessionId, string $leadId): array
    {
        $snapshot = $this->tenantAuthorizer->activeMembershipForSession($sessionId);
        $actor = $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $snapshot['organization_id'], 'sales_leads.view');
        $visibility = app(StudentCourseScopeAuthorizer::class)->visibility($sessionId, 'students.view');
        $lead = DB::table('sales_leads')->where('organization_id', $actor['organization_id'])->where('id', $leadId)->whereNull('archived_at')->first();
        if ($lead === null) {
            throw ResourceDomainException::notFound();
        }

        $matches = $this->matchingStudents($actor['organization_id'], $lead);
        if (! $visibility['unrestricted']) {
            $matches->whereIn('id', $visibility['student_ids']);
        }

        return array_values($matches->orderBy('id')->get(['id', 'first_name', 'last_name', 'archived_at'])
            ->map(static fn ($student): array => [
                'id' => (string) $student->id,
                'first_name' => (string) $student->first_name,
                'last_name' => (string) $student->last_name,
                'archived' => $student->archived_at !== null,
            ])->all());
    }

    private function recordLifecycleEvent(string $organizationId, string $leadId, string $eventType, string $actorMembershipId, string $requestId): void
    {

        DB::table('sales_lead_lifecycle_events')->insert([
            'id' => (string) Str::uuid7(),
            'organization_id' => $organizationId,
            'sales_lead_id' => $leadId,
            'event_type' => $eventType,
            'actor_membership_id' => $actorMembershipId,
            'request_id' => $requestId,
            'occurred_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function presentTask(\stdClass $task): array
    {
        return [
            'id' => (string) $task->id,
            'sales_lead_id' => $task->sales_lead_id === null ? null : (string) $task->sales_lead_id,
            'student_id' => $task->student_id === null ? null : (string) $task->student_id,
            'title' => (string) $task->title,
            'due_at' => (string) $task->due_at,
            'priority' => (int) $task->priority,
            'status' => (string) $task->status,
            'assigned_membership_id' => $task->assigned_membership_id === null ? null : (string) $task->assigned_membership_id,
            'version' => (int) $task->version,
            'completed_at' => $task->completed_at === null ? null : (string) $task->completed_at,
            'created_at' => (string) $task->created_at,
            'updated_at' => (string) $task->updated_at,
        ];
    }

    /** @param array<string,mixed> $lead */
    public function etag(array $lead): string
    {
        return '"v'.(int) $lead['version'].'"';
    }

    private function assertExpectedVersion(\stdClass $row, ?string $tag): void
    {
        if ($tag === null || ! preg_match('/^"v([1-9][0-9]*)"$/', trim($tag), $matches)) {
            throw ResourceDomainException::conflict('A current If-Match version is required.');
        }
        if ((int) $matches[1] !== (int) $row->version) {
            throw ResourceDomainException::conflict('Lead changed since it was loaded.');
        }
    }

    private function assertLocation(string $organizationId, ?string $locationId): void
    {
        if ($locationId === null) {
            return;
        }
        $location = DB::table('locations')->where('organization_id', $organizationId)
            ->where('id', $locationId)->whereNull('archived_at')->sharedLock()->first(['id']);
        if ($location === null) {
            throw ResourceDomainException::rule('Preferred location must be active in this organization.');
        }
    }

    private function assertMembership(string $organizationId, mixed $membershipId): void
    {
        if ($membershipId === null) {
            return;
        }
        $exists = DB::table('organization_memberships')->where('organization_id', $organizationId)->where('id', $membershipId)->where('status', 'active')->exists();
        if (! $exists) {
            throw ResourceDomainException::rule('Assigned staff membership must be active in this organization.');
        }
    }

    private function normalizePhone(mixed $value): ?string
    {
        $text = $this->nullableText($value);
        if ($text === null) {
            return null;
        }
        $normalized = preg_replace('/[^0-9+]/', '', $text) ?? '';

        return $normalized === '' ? null : $normalized;
    }

    private function normalizeEmail(mixed $value): ?string
    {
        $text = $this->nullableText($value);

        return $text === null ? null : mb_strtolower($text);
    }

    private function nullableText(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return list<string>
     */
    private function auditFields(array $input): array
    {
        return array_values(array_intersect(array_keys($input), [
            'first_name', 'last_name', 'phone', 'email', 'preferred_contact_channel',
            'requested_category_id', 'preferred_location_id', 'source_code',
            'assigned_membership_id', 'next_follow_up_at',
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    private function present(\stdClass $row): array
    {
        return [
            'id' => (string) $row->id,
            'first_name' => (string) $row->first_name,
            'last_name' => (string) $row->last_name,
            'phone' => $row->phone_display,
            'email' => $row->email_display,
            'preferred_contact_channel' => $row->preferred_contact_channel,
            'requested_category_id' => $row->requested_category_id === null ? null : (string) $row->requested_category_id,
            'preferred_location_id' => $row->preferred_location_id === null ? null : (string) $row->preferred_location_id,
            'source_code' => $row->source_code,
            'status' => (string) $row->status,
            'assigned_membership_id' => $row->assigned_membership_id === null ? null : (string) $row->assigned_membership_id,
            'next_follow_up_at' => $row->next_follow_up_at === null ? null : (string) $row->next_follow_up_at,
            'lost_reason_code' => $row->lost_reason_code,
            'converted_student_id' => $row->converted_student_id === null ? null : (string) $row->converted_student_id,
            'version' => (int) $row->version,
            'created_at' => (string) $row->created_at,
            'updated_at' => (string) $row->updated_at,
        ];
    }
}
