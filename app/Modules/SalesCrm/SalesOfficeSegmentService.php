<?php

namespace App\Modules\SalesCrm;

use App\Modules\AuditNotification\AtomicAuditOutbox;
use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\ResourcesCore\ResourceDomainException;
use App\Modules\StudentsCourses\StudentCourseScopeAuthorizer;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class SalesOfficeSegmentService
{
    public function __construct(
        private readonly TenantAuthorizer $tenant,
        private readonly StudentCourseScopeAuthorizer $studentScope,
        private readonly AtomicAuditOutbox $audit,
    ) {}

    /** @return array{subject_type:string,data:list<array<string,mixed>>,meta:array<string,mixed>} */
    public function listStudentOwnerCandidates(string $sessionId, string $segmentId, int $page = 1, int $perPage = 50): array
    {
        $membership = $this->tenant->activeMembershipForSession($sessionId);
        $organizationId = $membership['organization_id'];
        $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'crm_office_segments.view_students');
        $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'students.view');
        $filters = $this->savedStudentSegmentFilters($sessionId, $segmentId);
        $scope = $this->studentScope->visibility($sessionId, 'students.view');
        $query = DB::table('students as s')->where('s.organization_id', $organizationId)->whereNull('s.archived_at')
            ->when(! $scope['unrestricted'], fn ($q) => $q->whereIn('s.id', $scope['student_ids']));
        if ($filters !== []) {
            $matched = [];
            $first = $this->list($sessionId, 'student', $filters, 1, 50);
            for ($n = 1; $n <= (int) $first['meta']['last_page']; $n++) {
                $part = $n === 1 ? $first : $this->list($sessionId, 'student', $filters, $n, 50);
                array_push($matched, ...array_map(static fn (array $row): string => (string) $row['id'], $part['data']));
            }
            $query->whereIn('s.id', array_values(array_unique($matched)));
        }
        $total = (clone $query)->count('s.id');
        $rows = $query->orderBy('s.last_name')->orderBy('s.first_name')->orderBy('s.id')
            ->forPage($page, $perPage)->get(['s.id', 's.first_name', 's.last_name', 's.owner_membership_id', 's.version']);

        return [
            'subject_type' => 'student',
            'data' => array_values($rows->map(static fn ($row): array => [
                'id' => (string) $row->id, 'label' => trim((string) $row->first_name.' '.(string) $row->last_name),
                'owner_membership_id' => $row->owner_membership_id === null ? null : (string) $row->owner_membership_id,
                'version' => (int) $row->version,
            ])->all()),
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $perPage))],
        ];
    }

    /** @param  array<string,mixed>  $filters
     * @return array{subject_type:string,data:list<array<string,mixed>>,meta:array<string,mixed>}
     */
    public function list(string $sessionId, string $subjectType, array $filters, int $page = 1, int $perPage = 50): array
    {
        $membership = $this->tenant->activeMembershipForSession($sessionId);
        $organizationId = $membership['organization_id'];
        if ($subjectType === 'lead') {
            $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.view');

            return $this->leads($organizationId, $filters, $page, $perPage);
        }
        if ($subjectType !== 'student') {
            throw ValidationException::withMessages(['subject_type' => ['Nieobsługiwany typ segmentu.']]);
        }

        $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'crm_office_segments.view_students');
        $required = ['students.view', 'courses.view'];
        if (array_key_exists('overdue', $filters)) {
            $required[] = 'student_finance.view';
        }
        if (array_key_exists('no_progress', $filters)) {
            $required[] = 'students.progress.view';
        }
        if (array_key_exists('next_due_before', $filters)) {
            $required[] = 'calendar.view';
        }

        $visible = null;
        foreach ($required as $permission) {
            $scope = $this->studentScope->visibility($sessionId, $permission);
            if ((string) $scope['membership']['id'] !== (string) $membership['id']) {
                throw new AuthorizationException('Office context changed.');
            }
            if (! $scope['unrestricted']) {
                $visible = $visible === null ? $scope['student_ids'] : array_values(array_intersect($visible, $scope['student_ids']));
            }
        }
        if ($visible === []) {
            return ['subject_type' => 'student', 'data' => [], 'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => 0, 'last_page' => 1]];
        }

        if ($filters === []) {
            $latestCourses = DB::table('course_enrollments as course')
                ->selectRaw('DISTINCT ON (course.organization_id, course.student_id) course.organization_id, course.student_id, course.id, course.training_stage, course.started_at, course.version, course.lead_instructor_id, course.driving_category_id')
                ->orderBy('course.organization_id')->orderBy('course.student_id')
                ->orderByDesc('course.started_at')->orderByDesc('course.id');
            $studentQuery = DB::table('students as s')
                ->leftJoinSub($latestCourses, 'c', function ($join): void {
                    $join->on('c.organization_id', '=', 's.organization_id')->on('c.student_id', '=', 's.id');
                })
                ->leftJoin('driving_categories as d', 'd.id', '=', 'c.driving_category_id')
                ->where('s.organization_id', $organizationId)->whereNull('s.archived_at')
                ->when($visible !== null, fn ($q) => $q->whereIn('s.id', $visible));
            $total = (clone $studentQuery)->count('s.id');
            $rows = $studentQuery->orderBy('s.last_name')->orderBy('s.first_name')->orderBy('s.id')
                ->forPage($page, $perPage)->get([
                    's.id as student_id', 's.first_name', 's.last_name', 's.owner_membership_id', 's.version as student_version',
                    'c.id as course_id', 'c.training_stage', 'c.started_at', 'c.version as course_version', 'c.lead_instructor_id',
                    'd.code as category',
                ]);

            return [
                'subject_type' => 'student',
                'data' => array_values($rows->map(static fn ($row): array => [
                    'id' => (string) $row->student_id,
                    'course_id' => $row->course_id === null ? null : (string) $row->course_id,
                    'label' => trim((string) $row->first_name.' '.(string) $row->last_name),
                    'category' => $row->category === null ? null : (string) $row->category,
                    'stage' => $row->training_stage === null ? null : (string) $row->training_stage,
                    'version' => $row->course_version === null ? 0 : (int) $row->course_version,
                    'student_version' => (int) $row->student_version,
                    'lead_instructor_id' => $row->lead_instructor_id === null ? null : (string) $row->lead_instructor_id,
                    'owner_membership_id' => $row->owner_membership_id === null ? null : (string) $row->owner_membership_id,
                    'started_at' => $row->started_at === null ? null : CarbonImmutable::parse($row->started_at)->utc()->toIso8601String(),
                ])->all()),
                'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $perPage))],
            ];
        }

        $query = DB::table('students as s')
            ->join('course_enrollments as c', function ($join): void {
                $join->on('c.organization_id', '=', 's.organization_id')->on('c.student_id', '=', 's.id');
            })
            ->join('driving_categories as d', 'd.id', '=', 'c.driving_category_id')
            ->where('s.organization_id', $organizationId)
            ->whereNull('s.archived_at')
            ->when($visible !== null, fn ($q) => $q->whereIn('s.id', $visible))
            ->when(isset($filters['category']), fn ($q) => $q->where('d.code', $filters['category']))
            ->when(isset($filters['course_id']), fn ($q) => $q->where('c.id', $filters['course_id']))
            ->when(isset($filters['stage']), fn ($q) => $q->where('c.training_stage', $filters['stage']));

        if (isset($filters['status'])) {
            $query->where(function ($statusQuery) use ($filters): void {
                foreach ($filters['status'] as $status) {
                    $statusQuery->orWhere(function ($stateQuery) use ($status): void {
                        if ($status === 'active') {
                            $stateQuery->whereNull('c.completed_at')->whereNull('c.interrupted_at')->whereNull('c.cancelled_at');
                        } elseif ($status === 'completed') {
                            $stateQuery->whereNotNull('c.completed_at');
                        } elseif ($status === 'interrupted') {
                            $stateQuery->whereNull('c.completed_at')->whereNotNull('c.interrupted_at');
                        } elseif ($status === 'cancelled') {
                            $stateQuery->whereNull('c.completed_at')->whereNull('c.interrupted_at')->whereNotNull('c.cancelled_at');
                        }
                    });
                }
            });
        }

        if (isset($filters['overdue'])) {
            // Test each overdue charge against its own non-reversed payments.
            // Joining all charges to all payments before aggregating multiplies
            // charge amounts when a student has multiple charges and payments.
            $hasOverdueBalance = DB::table('student_charges as ch')
                ->whereColumn('ch.organization_id', 's.organization_id')
                ->whereColumn('ch.student_id', 's.id')
                ->whereNull('ch.cancelled_at')
                ->whereNotNull('ch.due_at')
                ->where('ch.due_at', '<', now()->toIso8601String())
                ->whereRaw('ch.amount_minor > COALESCE((SELECT SUM(p.amount_minor) FROM student_payments AS p WHERE p.organization_id = ch.organization_id AND p.charge_id = ch.id AND p.reversed_at IS NULL), 0)');
            $filters['overdue'] ? $query->whereExists($hasOverdueBalance) : $query->whereNotExists($hasOverdueBalance);
        }

        if (isset($filters['no_progress'])) {
            $progress = DB::table('training_hour_ledger_entries as h')
                ->whereColumn('h.organization_id', 'c.organization_id')
                ->whereColumn('h.course_enrollment_id', 'c.id')
                ->groupBy('h.organization_id', 'h.course_enrollment_id')
                ->havingRaw('SUM(h.minutes) > 0')
                ->selectRaw('1');
            $filters['no_progress'] ? $query->whereNotExists($progress) : $query->whereExists($progress);
        }

        if (isset($filters['next_due_before'])) {
            $query->whereExists(function ($due) use ($filters): void {
                $due->selectRaw('1')->from('training_sessions as ts')
                    ->whereColumn('ts.organization_id', 'c.organization_id')
                    ->whereColumn('ts.course_enrollment_id', 'c.id')
                    ->whereIn('ts.status', ['planned', 'confirmed'])
                    ->where('ts.starts_at', '<=', CarbonImmutable::parse($filters['next_due_before'])->utc()->toIso8601String());
            });
        }

        $total = (clone $query)->count();
        $rows = $query->orderBy('s.last_name')->orderBy('s.first_name')->orderBy('c.started_at')->orderBy('s.id')->orderBy('c.id')
            ->forPage($page, $perPage)->get([
                's.id as student_id', 's.first_name', 's.last_name',
                'c.id as course_id', 'c.training_stage', 'c.started_at', 'c.version as course_version', 'c.lead_instructor_id', 's.owner_membership_id',
                'd.code as category',
            ]);

        return [
            'subject_type' => 'student',
            'data' => array_values($rows->map(static fn ($row): array => [
                'id' => (string) $row->student_id,
                'course_id' => (string) $row->course_id,
                'label' => trim((string) $row->first_name.' '.(string) $row->last_name),
                'category' => (string) $row->category,
                'stage' => (string) $row->training_stage,
                'version' => (int) $row->course_version,
                'lead_instructor_id' => (string) $row->lead_instructor_id,
                'owner_membership_id' => $row->owner_membership_id === null ? null : (string) $row->owner_membership_id,
                'started_at' => CarbonImmutable::parse($row->started_at)->utc()->toIso8601String(),
            ])->all()),
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $perPage))],
        ];
    }

    /** @param  array<string,mixed>  $filters
     * @return array{subject_type:string,data:list<array<string,mixed>>,meta:array<string,mixed>}
     */
    private function leads(string $organizationId, array $filters, int $page, int $perPage): array
    {
        $query = DB::table('sales_leads as l')
            ->where('l.organization_id', $organizationId)
            ->whereNull('l.archived_at')
            ->when(isset($filters['status']), fn ($q) => $q->whereIn('l.status', (array) $filters['status']))
            ->when(isset($filters['category']), fn ($q) => $q->where('l.requested_category_id', $filters['category']))
            ->when(isset($filters['overdue']), function ($q) use ($filters): void {
                $operator = $filters['overdue'] ? '<' : '>=';
                $q->whereNotNull('l.next_follow_up_at')->where('l.next_follow_up_at', $operator, now()->toIso8601String());
            });
        $total = (clone $query)->count();
        $rows = $query->orderBy('l.created_at')->orderBy('l.id')->forPage($page, $perPage)->get([
            'l.id', 'l.first_name', 'l.last_name', 'l.status', 'l.assigned_membership_id',
            'l.next_follow_up_at', 'l.version', 'l.created_at',
        ]);

        return [
            'subject_type' => 'lead',
            'data' => array_values($rows->map(static fn ($row): array => [
                'id' => (string) $row->id,
                'label' => trim((string) $row->first_name.' '.(string) $row->last_name),
                'status' => (string) $row->status,
                'assigned_membership_id' => $row->assigned_membership_id === null ? null : (string) $row->assigned_membership_id,
                'next_follow_up_at' => $row->next_follow_up_at === null ? null : CarbonImmutable::parse($row->next_follow_up_at)->utc()->toIso8601String(),
                'version' => (int) $row->version,
            ])->all()),
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $perPage))],
        ];
    }

    /**
     * Persist student office segment definitions in the organization's existing
     * versioned settings document. Definitions are private to their creator;
     * merely having student visibility does not grant management of another
     * membership's saved segments.
     *
     * @return array{data:list<array<string,mixed>>,revision:int}
     */
    public function savedStudentSegments(string $sessionId): array
    {
        $membership = $this->tenant->activeMembershipForSession($sessionId);
        $organizationId = $membership['organization_id'];
        $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'crm_office_segments.view_students');
        $settings = DB::table('organization_settings')->where('organization_id', $organizationId)->firstOrFail();
        $preferences = json_decode((string) ($settings->preferences ?? '{}'), true, 512, JSON_THROW_ON_ERROR);
        $items = $preferences['office_segments']['student'] ?? [];

        return [
            'data' => array_values(array_map(
                static fn (array $item): array => $item,
                array_filter($items, static fn (array $item): bool => ($item['archived_at'] ?? null) === null
                    && (string) ($item['owner_membership_id'] ?? '') === (string) $membership['id']),
            )),
            'revision' => (int) $settings->version,
        ];
    }

    public function authorizeSavedStudentSegmentManagement(string $sessionId): void
    {
        $membership = $this->tenant->activeMembershipForSession($sessionId);
        $organizationId = $membership['organization_id'];
        $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'crm_office_segments.view_students');
        $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'crm_office_segments.manage_students');
    }

    /** @param array<string,mixed> $filters
     * @return array<string,mixed>
     */
    public function createSavedStudentSegment(string $sessionId, string $name, array $filters, string $requestId): array
    {
        $membership = $this->tenant->activeMembershipForSession($sessionId);
        $organizationId = $membership['organization_id'];
        $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'crm_office_segments.view_students');
        $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'crm_office_segments.manage_students');
        $filters = $this->validateFilters('student', $filters);
        $name = trim($name);
        if ($name === '') {
            throw ValidationException::withMessages(['name' => ['Nazwa segmentu jest wymagana.']]);
        }

        return DB::transaction(function () use ($membership, $organizationId, $name, $filters, $requestId): array {
            DB::table('organizations')->where('id', $organizationId)->lockForUpdate()->firstOrFail();
            DB::table('organization_memberships')->where('organization_id', $organizationId)->where('id', $membership['id'])->lockForUpdate()->firstOrFail();
            $settings = DB::table('organization_settings')->where('organization_id', $organizationId)->lockForUpdate()->firstOrFail();
            $preferences = json_decode((string) ($settings->preferences ?? '{}'), true, 512, JSON_THROW_ON_ERROR);
            $items = $preferences['office_segments']['student'] ?? [];
            foreach ($items as $item) {
                if (($item['archived_at'] ?? null) === null
                    && (string) ($item['owner_membership_id'] ?? '') === (string) $membership['id']
                    && mb_strtolower((string) $item['name']) === mb_strtolower($name)) {
                    throw ValidationException::withMessages(['name' => ['Segment o tej nazwie już istnieje.']]);
                }
            }
            $id = (string) Str::uuid7();
            $now = now()->toIso8601String();
            $item = [
                'id' => $id,
                'subject_type' => 'student',
                'name' => $name,
                'filters' => $filters,
                'owner_membership_id' => (string) $membership['id'],
                'version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
                'archived_at' => null,
            ];
            $items[$id] = $item;
            $preferences['office_segments']['student'] = $items;
            $version = (int) $settings->version + 1;
            DB::table('organization_settings')->where('organization_id', $organizationId)->update([
                'preferences' => json_encode($preferences, JSON_THROW_ON_ERROR),
                'version' => $version,
                'updated_at' => now(),
            ]);
            $this->audit->recordOrganizationEvent(
                $organizationId, $membership['id'], $membership['user_id'],
                'organization.settings.updated', 'organization', $organizationId, $requestId,
                ['fields' => ['office_segments'], 'version' => (int) $settings->version],
                ['fields' => ['office_segments'], 'version' => $version],
            );

            return $item;
        });
    }

    /** @param array<string,mixed> $filters
     * @return array<string,mixed>
     */
    public function updateSavedStudentSegment(string $sessionId, string $segmentId, int $expectedVersion, string $name, array $filters, string $requestId): array
    {
        $membership = $this->tenant->activeMembershipForSession($sessionId);
        $organizationId = $membership['organization_id'];
        $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'crm_office_segments.view_students');
        $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'crm_office_segments.manage_students');
        $filters = $this->validateFilters('student', $filters);
        $name = trim($name);
        if ($name === '') {
            throw ValidationException::withMessages(['name' => ['Nazwa segmentu jest wymagana.']]);
        }

        return DB::transaction(function () use ($membership, $organizationId, $segmentId, $expectedVersion, $name, $filters, $requestId): array {
            DB::table('organizations')->where('id', $organizationId)->lockForUpdate()->firstOrFail();
            $settings = DB::table('organization_settings')->where('organization_id', $organizationId)->lockForUpdate()->firstOrFail();
            $preferences = json_decode((string) ($settings->preferences ?? '{}'), true, 512, JSON_THROW_ON_ERROR);
            $items = $preferences['office_segments']['student'] ?? [];
            $item = $items[$segmentId] ?? null;
            if (! is_array($item) || ($item['archived_at'] ?? null) !== null
                || (string) ($item['owner_membership_id'] ?? '') !== (string) $membership['id']) {
                throw ResourceDomainException::notFound('Segment not found.');
            }
            if ((int) $item['version'] !== $expectedVersion) {
                throw ResourceDomainException::conflict('Segment changed; reload before saving.');
            }
            foreach ($items as $otherId => $other) {
                if ($otherId !== $segmentId && ($other['archived_at'] ?? null) === null
                    && (string) ($other['owner_membership_id'] ?? '') === (string) $membership['id']
                    && mb_strtolower((string) $other['name']) === mb_strtolower($name)) {
                    throw ValidationException::withMessages(['name' => ['Segment o tej nazwie już istnieje.']]);
                }
            }
            $before = ['fields' => ['office_segments'], 'version' => (int) $settings->version];
            $item['name'] = $name;
            $item['filters'] = $filters;
            $item['version'] = $expectedVersion + 1;
            $item['updated_at'] = now()->toIso8601String();
            $items[$segmentId] = $item;
            $preferences['office_segments']['student'] = $items;
            $version = (int) $settings->version + 1;
            DB::table('organization_settings')->where('organization_id', $organizationId)->update([
                'preferences' => json_encode($preferences, JSON_THROW_ON_ERROR),
                'version' => $version,
                'updated_at' => now(),
            ]);
            $this->audit->recordOrganizationEvent(
                $organizationId, $membership['id'], $membership['user_id'],
                'organization.settings.updated', 'organization', $organizationId, $requestId,
                $before, ['fields' => ['office_segments'], 'version' => $version],
            );

            return $item;
        });
    }

    /** @return array{id:string,archived_at:string,version:int} */
    public function archiveSavedStudentSegment(string $sessionId, string $segmentId, int $expectedVersion, string $requestId): array
    {
        $membership = $this->tenant->activeMembershipForSession($sessionId);
        $organizationId = $membership['organization_id'];
        $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'crm_office_segments.view_students');
        $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'crm_office_segments.manage_students');

        return DB::transaction(function () use ($membership, $organizationId, $segmentId, $expectedVersion, $requestId): array {
            DB::table('organizations')->where('id', $organizationId)->lockForUpdate()->firstOrFail();
            $settings = DB::table('organization_settings')->where('organization_id', $organizationId)->lockForUpdate()->firstOrFail();
            $preferences = json_decode((string) ($settings->preferences ?? '{}'), true, 512, JSON_THROW_ON_ERROR);
            $items = $preferences['office_segments']['student'] ?? [];
            $item = $items[$segmentId] ?? null;
            if (! is_array($item) || ($item['archived_at'] ?? null) !== null
                || (string) ($item['owner_membership_id'] ?? '') !== (string) $membership['id']) {
                throw ResourceDomainException::notFound('Segment not found.');
            }
            if ((int) $item['version'] !== $expectedVersion) {
                throw ResourceDomainException::conflict('Segment changed; reload before archiving.');
            }
            $now = now()->toIso8601String();
            $item['archived_at'] = $now;
            $item['updated_at'] = $now;
            $item['version'] = $expectedVersion + 1;
            $items[$segmentId] = $item;
            $preferences['office_segments']['student'] = $items;
            $version = (int) $settings->version + 1;
            DB::table('organization_settings')->where('organization_id', $organizationId)->update([
                'preferences' => json_encode($preferences, JSON_THROW_ON_ERROR),
                'version' => $version,
                'updated_at' => now(),
            ]);
            $this->audit->recordOrganizationEvent(
                $organizationId, $membership['id'], $membership['user_id'],
                'organization.settings.updated', 'organization', $organizationId, $requestId,
                ['fields' => ['office_segments'], 'version' => (int) $settings->version],
                ['fields' => ['office_segments'], 'version' => $version],
            );

            return ['id' => $segmentId, 'archived_at' => $now, 'version' => $expectedVersion + 1];
        });
    }

    /** @return array<string,mixed> */
    public function savedStudentSegmentFilters(string $sessionId, string $segmentId): array
    {
        $membership = $this->tenant->activeMembershipForSession($sessionId);
        $organizationId = $membership['organization_id'];
        $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'crm_office_segments.view_students');
        $settings = DB::table('organization_settings')->where('organization_id', $organizationId)->firstOrFail();
        $preferences = json_decode((string) ($settings->preferences ?? '{}'), true, 512, JSON_THROW_ON_ERROR);
        $item = ($preferences['office_segments']['student'] ?? [])[$segmentId] ?? null;
        if (! is_array($item) || ($item['archived_at'] ?? null) !== null
            || (string) ($item['owner_membership_id'] ?? '') !== (string) $membership['id']) {
            throw ResourceDomainException::notFound('Segment not found.');
        }

        return (array) $item['filters'];
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return array<string,mixed>
     */
    public function validateFilters(string $subjectType, array $filters): array
    {
        return (new SalesOfficeSegmentCriteria)->validate($subjectType, $filters);
    }
}
