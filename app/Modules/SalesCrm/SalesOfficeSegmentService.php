<?php

namespace App\Modules\SalesCrm;

use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\StudentsCourses\StudentCourseScopeAuthorizer;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SalesOfficeSegmentService
{
    private const LEAD_STATUSES = ['new', 'contacted', 'qualified', 'offer_sent', 'enrolled', 'lost', 'withdrawn'];

    private const COURSE_STAGES = ['enrolled', 'theory', 'practical', 'internal_exam', 'state_exam', 'completed', 'interrupted'];

    public function __construct(
        private readonly TenantAuthorizer $tenant,
        private readonly StudentCourseScopeAuthorizer $studentScope,
    ) {}

    /** @param  array<string,mixed>  $filters
     * @return array{subject_type:string,data:list<array<string,mixed>>,meta:array<string,mixed>}
     */
    public function list(string $sessionId, string $subjectType, array $filters): array
    {
        $membership = $this->tenant->activeMembershipForSession($sessionId);
        $organizationId = $membership['organization_id'];
        if ($subjectType === 'lead') {
            $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.view');

            return $this->leads($organizationId, $filters);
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
            return ['subject_type' => 'student', 'data' => [], 'meta' => ['total' => 0]];
        }

        $query = DB::table('students as s')
            ->join('course_enrollments as c', function ($join): void {
                $join->on('c.organization_id', '=', 's.organization_id')->on('c.student_id', '=', 's.id');
            })
            ->join('driving_categories as d', 'd.id', '=', 'c.driving_category_id')
            ->where('s.organization_id', $organizationId)
            ->whereNull('s.archived_at')
            ->whereNull('c.cancelled_at')
            ->whereNull('c.completed_at')
            ->whereNull('c.interrupted_at')
            ->when($visible !== null, fn ($q) => $q->whereIn('s.id', $visible))
            ->when(isset($filters['category']), fn ($q) => $q->where('d.code', $filters['category']))
            ->when(isset($filters['stage']), fn ($q) => $q->where('c.training_stage', $filters['stage']));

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
                ->whereRaw(
                    DB::raw('ch.amount_minor > COALESCE(('
                    .DB::table('student_payments as p')
                        ->whereColumn('p.organization_id', 'ch.organization_id')
                        ->whereColumn('p.charge_id', 'ch.id')
                        ->whereNull('p.reversed_at')
                        ->selectRaw('SUM(p.amount_minor)')
                        ->toSql()
                    .'), 0)')
                );
            $filters['overdue'] ? $query->whereExists($hasOverdueBalance) : $query->whereNotExists($hasOverdueBalance);
        }

        if (isset($filters['no_progress'])) {
            $progress = DB::table('training_hour_ledger_entries as h')
                ->whereColumn('h.organization_id', 'c.organization_id')
                ->whereColumn('h.course_enrollment_id', 'c.id')
                ->selectRaw('COALESCE(SUM(h.minutes),0)');
            $query->whereRaw(DB::raw('('.$progress->toSql().') '.($filters['no_progress'] ? '<=' : '>').' 0'));
            $query->addBinding($progress->getBindings(), 'where');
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

        $rows = $query->orderBy('s.last_name')->orderBy('s.first_name')->orderBy('c.started_at')
            ->limit(250)->get([
                's.id as student_id', 's.first_name', 's.last_name',
                'c.id as course_id', 'c.training_stage', 'c.started_at',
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
                'started_at' => CarbonImmutable::parse($row->started_at)->utc()->toIso8601String(),
            ])->all()),
            'meta' => ['total' => $rows->count(), 'limit' => 250],
        ];
    }

    /** @param  array<string,mixed>  $filters
     * @return array{subject_type:string,data:list<array<string,mixed>>,meta:array<string,mixed>}
     */
    private function leads(string $organizationId, array $filters): array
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
        $rows = $query->orderBy('l.created_at')->limit(250)->get([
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
            'meta' => ['total' => $rows->count(), 'limit' => 250],
        ];
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return array<string,mixed>
     */
    public function validateFilters(string $subjectType, array $filters): array
    {
        $allowed = $subjectType === 'lead'
            ? ['status', 'category', 'overdue']
            : ['category', 'stage', 'overdue', 'no_progress', 'next_due_before'];
        if (array_diff(array_keys($filters), $allowed) !== []) {
            throw ValidationException::withMessages(['filters' => ['Nieznane kryterium segmentu.']]);
        }
        if (isset($filters['status'])) {
            $statuses = array_values(array_unique((array) $filters['status']));
            if (array_diff($statuses, self::LEAD_STATUSES) !== []) {
                throw ValidationException::withMessages(['filters.status' => ['Nieobsługiwany status.']]);
            }
            $filters['status'] = $statuses;
        }
        if (isset($filters['stage']) && ! in_array($filters['stage'], self::COURSE_STAGES, true)) {
            throw ValidationException::withMessages(['filters.stage' => ['Nieobsługiwany etap kursu.']]);
        }
        foreach (['overdue', 'no_progress'] as $flag) {
            if (isset($filters[$flag]) && ! is_bool($filters[$flag])) {
                throw ValidationException::withMessages(['filters.'.$flag => ['Wartość musi być logiczna.']]);
            }
        }
        if (isset($filters['next_due_before'])) {
            try {
                CarbonImmutable::parse($filters['next_due_before']);
            } catch (\Throwable) {
                throw ValidationException::withMessages(['filters.next_due_before' => ['Nieprawidłowy termin.']]);
            }
        }

        return $filters;
    }
}
