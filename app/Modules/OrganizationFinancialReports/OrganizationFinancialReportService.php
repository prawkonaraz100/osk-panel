<?php

namespace App\Modules\OrganizationFinancialReports;

use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\ResourcesCore\ResourceDomainException;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class OrganizationFinancialReportService
{
    public function __construct(private readonly TenantAuthorizer $authorizer) {}

    /** @return array<string,mixed> */
    public function courseExpenses(string $sessionId, string $courseId, string $from, string $to): array
    {
        $membership = $this->authorizer->activeMembershipForSession($sessionId);
        $organizationId = $membership['organization_id'];
        $timezone = (string) DB::table('organizations')->where('id', $organizationId)->value('timezone');
        $this->authorizer->requireOrganizationPermission($sessionId, $organizationId, 'student_finance.view');
        $this->authorizer->requireOrganizationPermission($sessionId, $organizationId, 'organization_expenses.view');

        $course = DB::table('course_enrollments')
            ->where('organization_id', $organizationId)
            ->where('id', $courseId)
            ->first(['id', 'student_id', 'started_at']);
        if ($course === null) {
            throw ResourceDomainException::notFound('Course not found.');
        }

        $start = DateTimeImmutable::createFromFormat('!Y-m-d', $from);
        $end = DateTimeImmutable::createFromFormat('!Y-m-d', $to);
        if ($start === false || $end === false || $start->format('Y-m-d') !== $from || $end->format('Y-m-d') !== $to || $end < $start) {
            throw new InvalidArgumentException('A valid inclusive report date range is required.');
        }

        $direct = DB::table('organization_expenses')
            ->where('organization_id', $organizationId)
            ->where('course_enrollment_id', $courseId)
            ->whereNull('cancelled_at')
            ->whereBetween('incurred_on', [$from, $to]);
        $shared = DB::table('organization_expenses')
            ->where('organization_id', $organizationId)
            ->whereNull('course_enrollment_id')
            ->whereNull('cancelled_at')
            ->whereBetween('incurred_on', [$from, $to]);

        return [
            'course' => ['id' => (string) $course->id, 'started_at' => (string) $course->started_at],
            'period' => ['from' => $from, 'to' => $to, 'timezone' => $timezone],
            'currency' => 'PLN',
            'direct_expenses' => [
                'amount_minor' => (int) (clone $direct)->sum('amount_minor'),
                'entries' => (int) (clone $direct)->count(),
            ],
            'shared_expenses' => [
                'amount_minor' => (int) (clone $shared)->sum('amount_minor'),
                'entries' => (int) (clone $shared)->count(),
            ],
            'allocation' => 'forbidden',
            'definitions' => [
                'direct_expenses' => 'Only active expenses explicitly assigned to this course are included.',
                'shared_expenses' => 'Unassigned organization expenses are displayed separately and are never allocated to this course.',
            ],
        ];
    }

    /** @return array<string,mixed> */
    public function report(string $sessionId, string $from, string $to): array
    {
        $membership = $this->authorizer->activeMembershipForSession($sessionId);
        $organizationId = $membership['organization_id'];
        $timezone = (string) DB::table('organizations')->where('id', $organizationId)->value('timezone');
        $this->authorizer->requireOrganizationPermission($sessionId, $organizationId, 'student_finance.view');
        $this->authorizer->requireOrganizationPermission($sessionId, $organizationId, 'organization_expenses.view');

        $start = DateTimeImmutable::createFromFormat('!Y-m-d', $from);
        $end = DateTimeImmutable::createFromFormat('!Y-m-d', $to);
        if ($start === false || $end === false || $start->format('Y-m-d') !== $from || $end->format('Y-m-d') !== $to || $end < $start) {
            throw new InvalidArgumentException('A valid inclusive report date range is required.');
        }

        $payments = DB::table('student_payments as p')
            ->join('student_charges as c', function ($join): void {
                $join->on('c.organization_id', '=', 'p.organization_id')
                    ->on('c.id', '=', 'p.charge_id')
                    ->on('c.student_id', '=', 'p.student_id');
            })
            ->where('p.organization_id', $organizationId)
            ->whereNull('p.reversed_at')
            ->whereNull('c.cancelled_at')
            ->whereRaw('(p.paid_at AT TIME ZONE ?)::date >= ?', [$timezone, $from])
            ->whereRaw('(p.paid_at AT TIME ZONE ?)::date <= ?', [$timezone, $to]);

        $received = (int) (clone $payments)->sum('p.amount_minor');

        $expenses = DB::table('organization_expenses')
            ->where('organization_id', $organizationId)
            ->whereNull('cancelled_at')
            ->whereBetween('incurred_on', [$from, $to]);

        $spent = (int) (clone $expenses)->sum('amount_minor');

        $unassignedExpenses = (clone $expenses)->whereNull('course_enrollment_id');
        $unassignedExpenseSummary = [
            'amount_minor' => (int) (clone $unassignedExpenses)->sum('amount_minor'),
            'entries' => (int) (clone $unassignedExpenses)->count(),
        ];
        $expensesByCourse = DB::table('organization_expenses')
            ->where('organization_expenses.organization_id', $organizationId)
            ->whereNull('organization_expenses.cancelled_at')
            ->whereBetween('organization_expenses.incurred_on', [$from, $to])
            ->whereNotNull('organization_expenses.course_enrollment_id')
            ->join('course_enrollments as ce', function ($join): void {
                $join->on('ce.organization_id', '=', 'organization_expenses.organization_id')
                    ->on('ce.id', '=', 'organization_expenses.course_enrollment_id');
            })
            ->join('students as s', function ($join): void {
                $join->on('s.organization_id', '=', 'ce.organization_id')
                    ->on('s.id', '=', 'ce.student_id');
            })
            ->join('driving_categories as dc', 'dc.id', '=', 'ce.driving_category_id')
            ->selectRaw('organization_expenses.course_enrollment_id, s.first_name, s.last_name, dc.code AS category_code, SUM(organization_expenses.amount_minor) AS amount_minor, COUNT(*) AS entries')
            ->groupBy('organization_expenses.course_enrollment_id', 's.first_name', 's.last_name', 'dc.code')
            ->orderBy('s.last_name')
            ->orderBy('s.first_name')
            ->get()
            ->map(static fn (object $row): array => [
                'course_enrollment_id' => (string) $row->course_enrollment_id,
                'course_label' => trim((string) $row->first_name.' '.(string) $row->last_name).' · '.(string) $row->category_code,
                'amount_minor' => (int) $row->amount_minor,
                'entries' => (int) $row->entries,
            ])->all();

        $receivedByMonth = (clone $payments)
            ->selectRaw("to_char(p.paid_at AT TIME ZONE ?, 'YYYY-MM') AS month, SUM(p.amount_minor) AS amount_minor", [$timezone])
            ->groupByRaw("to_char(p.paid_at AT TIME ZONE ?, 'YYYY-MM')", [$timezone])
            ->pluck('amount_minor', 'month');

        $expensesByMonth = (clone $expenses)
            ->selectRaw("to_char(incurred_on, 'YYYY-MM') AS month, SUM(amount_minor) AS amount_minor")
            ->groupByRaw("to_char(incurred_on, 'YYYY-MM')")
            ->pluck('amount_minor', 'month');

        $byCategory = (clone $expenses)
            ->selectRaw('category, SUM(amount_minor) AS amount_minor, COUNT(*) AS entries')
            ->groupBy('category')
            ->orderBy('category')
            ->get()
            ->map(static fn (object $row): array => [
                'category' => (string) $row->category,
                'amount_minor' => (int) $row->amount_minor,
                'entries' => (int) $row->entries,
            ])->all();

        $monthly = [];
        $cursor = $start->modify('first day of this month');
        $last = $end->modify('first day of this month');
        while ($cursor <= $last) {
            $month = $cursor->format('Y-m');
            $monthReceived = (int) ($receivedByMonth[$month] ?? 0);
            $monthExpenses = (int) ($expensesByMonth[$month] ?? 0);
            $monthly[] = [
                'month' => $month,
                'received_minor' => $monthReceived,
                'expenses_minor' => $monthExpenses,
                'net_cash_flow_minor' => $monthReceived - $monthExpenses,
            ];
            $cursor = $cursor->modify('+1 month');
        }

        return [
            'period' => ['from' => $from, 'to' => $to, 'timezone' => $timezone],
            'currency' => 'PLN',
            'received' => ['amount_minor' => $received],
            'expenses' => ['amount_minor' => $spent],
            'unassigned_expenses' => $unassignedExpenseSummary,
            'expenses_by_course' => $expensesByCourse,
            'net_cash_flow' => ['amount_minor' => $received - $spent],
            'monthly' => $monthly,
            'expenses_by_category' => $byCategory,
            'definitions' => [
                'received' => 'Non-reversed student payments grouped by paid_at; cancelled charges are excluded.',
                'expenses' => 'Non-cancelled organization expenses grouped by incurred_on.',
                'net_cash_flow' => 'Received student payments minus recorded organization expenses; this is not accounting profit or a statutory financial statement.',
            ],
        ];
    }
}
