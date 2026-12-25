<?php

namespace App\Modules\OwnerCockpit;

use App\Modules\CommerceDashboard\FormalDocumentFreshnessProjection;
use App\Modules\IdentityTenant\TenantAuthorizer;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class OwnerCockpitService
{
    public function __construct(
        private readonly TenantAuthorizer $authorizer,
        private readonly FormalDocumentFreshnessProjection $formalDocumentFreshness,
    ) {}

    /** @return array<string,mixed> */
    public function report(string $sessionId, ?string $from, ?string $to, ?string $onlyDomain = null): array
    {
        $membership = $this->authorizer->activeMembershipForSession($sessionId);
        $organizationId = $membership['organization_id'];
        $timezone = (string) DB::table('organizations')->where('id', $organizationId)->value('timezone');
        if ($timezone === '' || ! in_array($timezone, timezone_identifiers_list(), true)) {
            throw new \RuntimeException('Organization timezone is not configured with a valid IANA identifier.');
        }

        $today = CarbonImmutable::now($timezone)->startOfDay();
        $from ??= $today->subDays(29)->toDateString();
        $to ??= $today->toDateString();
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $from, $timezone);
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $to, $timezone);
        if (! $start instanceof CarbonImmutable || ! $end instanceof CarbonImmutable
            || $start->format('Y-m-d') !== $from || $end->format('Y-m-d') !== $to || $end < $start) {
            throw new \InvalidArgumentException('A valid inclusive organization-local reporting period is required.');
        }

        $days = (int) $start->diffInDays($end) + 1;
        $previousTo = $start->subDay();
        $previousFrom = $previousTo->subDays($days - 1);

        return DB::transaction(function () use ($sessionId, $organizationId, $from, $to, $timezone, $start, $end, $previousFrom, $previousTo, $onlyDomain): array {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $asOf = CarbonImmutable::now('UTC');
            $salesFeatureEnabled = DB::table('organization_feature_access')->where('organization_id', $organizationId)
                ->where('feature_code', 'sales_crm')->where('enabled', true)->exists();
            $salesAllowed = $salesFeatureEnabled && ($onlyDomain === null || $onlyDomain === 'sales')
                && $this->allowed($sessionId, $organizationId, ['sales_leads.view', 'sales_lead_tasks.view']);
            $financeAllowed = ($onlyDomain === null || $onlyDomain === 'finance') && $this->allowed($sessionId, $organizationId, ['student_finance.view', 'organization_expenses.view']);
            $capacityAllowed = ($onlyDomain === null || $onlyDomain === 'capacity') && $this->allowed($sessionId, $organizationId, ['owner_cockpit.capacity.view']);
            $trainingOutcomesAllowed = ($onlyDomain === null || $onlyDomain === 'training_outcomes') && $this->allowed($sessionId, $organizationId, ['owner_cockpit.training_outcomes.view']);
            $receivablesAllowed = ($onlyDomain === null || $onlyDomain === 'receivables') && $this->allowed($sessionId, $organizationId, ['owner_cockpit.receivables.view']);
            $courseCostsAllowed = ($onlyDomain === null || $onlyDomain === 'course_costs') && $this->allowed($sessionId, $organizationId, ['owner_cockpit.course_costs.view']);
            $formalFreshnessRequested = $onlyDomain === null || $onlyDomain === 'formal_document_freshness';

            return [
                'period' => [
                    'from' => $from, 'to' => $to, 'timezone' => $timezone,
                    'comparison_from' => $previousFrom->toDateString(),
                    'comparison_to' => $previousTo->toDateString(),
                    'as_of' => $asOf->setTimezone($timezone)->toIso8601String(),
                ],
                'sales' => $salesAllowed ? $this->safeDomain(fn (): array => [
                    'available' => true,
                    'current' => $this->salesPeriod($organizationId, $start, $end->addDay(), $asOf),
                    'comparison' => $this->salesPeriod($organizationId, $previousFrom, $previousTo->addDay(), $asOf),
                ]) : null,
                'finance' => $financeAllowed ? $this->safeDomain(fn (): array => [
                    'available' => true,
                    'current' => $this->financePeriod($organizationId, $start, $end),
                    'comparison' => $this->financePeriod($organizationId, $previousFrom, $previousTo),
                ]) : null,
                'capacity' => $capacityAllowed ? $this->safeDomain(fn (): array => [
                    'available' => true,
                    'current' => $this->capacityPeriod($organizationId, $start, $end, $timezone),
                    'comparison' => $this->capacityPeriod($organizationId, $previousFrom, $previousTo, $timezone),
                ]) : null,
                'training_outcomes' => $trainingOutcomesAllowed ? $this->safeDomain(fn (): array => [
                    'available' => true,
                    'current' => $this->trainingOutcomesPeriod($organizationId, $start, $end),
                    'comparison' => $this->trainingOutcomesPeriod($organizationId, $previousFrom, $previousTo),
                ]) : null,
                'receivables' => $receivablesAllowed ? $this->safeDomain(fn (): array => [
                    'available' => true,
                    'current' => $this->receivablesSnapshot($organizationId, $end->addDay()->startOfDay()->utc()->subMicrosecond(), $timezone),
                    'comparison' => $this->receivablesSnapshot($organizationId, $previousTo->addDay()->startOfDay()->utc()->subMicrosecond(), $timezone),
                ]) : null,
                'formal_document_freshness' => $formalFreshnessRequested
                    ? $this->formalDocumentFreshness->get($sessionId, $organizationId, $asOf)
                    : null,
                'course_costs' => $courseCostsAllowed ? $this->safeDomain(fn (): array => [
                    'available' => true,
                    'current' => $this->courseCostsPeriod($organizationId, $start, $end),
                    'comparison' => $this->courseCostsPeriod($organizationId, $previousFrom, $previousTo),
                ]) : null,
            ];
        });
    }

    /** @param Closure():array<string,mixed> $projection
     * @return array<string,mixed>
     */
    private function safeDomain(callable $projection): array
    {
        try {
            return DB::transaction(function (Connection $connection) use ($projection): array {
                return $projection();
            });
        } catch (Throwable) {
            return ['available' => false, 'reason' => 'temporarily_unavailable'];
        }
    }

    /** @param list<string> $permissions */
    private function allowed(string $sessionId, string $organizationId, array $permissions): bool
    {
        try {
            foreach ($permissions as $permission) {
                $this->authorizer->requireOrganizationPermission($sessionId, $organizationId, $permission);
            }

            return true;
        } catch (AuthorizationException) {
            return false;
        }
    }

    /** @return array<string,mixed> */
    private function salesPeriod(string $organizationId, CarbonImmutable $from, CarbonImmutable $toExclusive, CarbonImmutable $asOf): array
    {
        if (! Schema::hasTable('sales_leads') || ! Schema::hasTable('sales_lead_lifecycle_events')) {
            return ['available' => false, 'reason' => 'source_unavailable'];
        }

        $cohort = DB::table('sales_leads')
            ->where('organization_id', $organizationId)->whereNull('archived_at')
            ->where('created_at', '>=', $from->utc())->where('created_at', '<', $toExclusive->utc());
        $leadIds = (clone $cohort)->select('id');
        $acquired = (clone $cohort)->count();

        $stageRows = DB::table('sales_lead_lifecycle_events as e')
            ->joinSub($leadIds, 'cohort', 'cohort.id', '=', 'e.sales_lead_id')
            ->where('e.organization_id', $organizationId)
            ->where('e.event_type', 'status_transitioned')
            ->where('e.occurred_at', '<=', $asOf)
            ->whereIn('e.to_status', ['qualified', 'offer_sent', 'enrolled'])
            ->selectRaw('e.to_status AS stage, COUNT(DISTINCT e.sales_lead_id) AS total')
            ->groupBy('e.to_status')->get()->keyBy('stage');

        $qualified = (int) ($stageRows['qualified']->total ?? 0);
        $offers = (int) ($stageRows['offer_sent']->total ?? 0);
        $enrolled = (int) ($stageRows['enrolled']->total ?? 0);
        $converted = (clone $cohort)->whereNotNull('converted_student_id')
            ->whereExists(function ($query) use ($organizationId, $asOf): void {
                $query->selectRaw('1')->from('sales_lead_lifecycle_events as converted_event')
                    ->whereColumn('converted_event.sales_lead_id', 'sales_leads.id')
                    ->where('converted_event.organization_id', $organizationId)
                    ->where('converted_event.event_type', 'status_transitioned')
                    ->where('converted_event.to_status', 'enrolled')
                    ->where('converted_event.occurred_at', '<=', $asOf);
            })->count();

        $bySource = (clone $cohort)->selectRaw('source_code, COUNT(*) AS total')
            ->groupBy('source_code')->orderBy('source_code')->get()
            ->map(static fn ($row): array => ['source' => $row->source_code, 'total' => (int) $row->total])->all();
        $byCategory = (clone $cohort)->leftJoin('driving_categories as dc', 'dc.id', '=', 'sales_leads.requested_category_id')
            ->selectRaw('dc.code, dc.label, COUNT(*) AS total')
            ->groupBy('dc.code', 'dc.label')->orderBy('dc.code')
            ->get()->map(static fn ($row): array => ['code' => $row->code, 'label' => $row->label, 'total' => (int) $row->total])->all();

        return [
            'available' => true,
            'acquired' => $acquired,
            'stages' => ['qualified' => $qualified, 'offer_sent' => $offers, 'enrolled' => $enrolled],
            'converted' => $converted,
            'conversion_rate_percent' => $acquired === 0 ? null : round(100 * $converted / $acquired, 2),
            'conversion_denominator' => $acquired,
            'by_source' => $bySource,
            'by_category' => $byCategory,
        ];
    }

    /** @return array<string,mixed> */
    private function capacityPeriod(string $organizationId, CarbonImmutable $from, CarbonImmutable $to, string $timezone): array
    {
        if (! Schema::hasTable('availability_slots')) {
            return ['available' => false, 'reason' => 'source_unavailable'];
        }

        $startUtc = $from->startOfDay()->utc();
        $endUtc = $to->addDay()->startOfDay()->utc();
        $aggregate = static function (string $resourceColumn) use ($organizationId, $startUtc, $endUtc): array {
            $row = DB::table('availability_slots')
                ->where('organization_id', $organizationId)
                ->whereNotNull($resourceColumn)
                ->whereIn('status', ['available', 'booked'])
                ->where('starts_at', '<', $endUtc)
                ->where('ends_at', '>', $startUtc)
                ->selectRaw('COALESCE(SUM(EXTRACT(EPOCH FROM (LEAST(ends_at, ?) - GREATEST(starts_at, ?))) / 60), 0) AS denominator_minutes', [$endUtc, $startUtc])
                ->selectRaw("COALESCE(SUM(CASE WHEN status = 'booked' THEN EXTRACT(EPOCH FROM (LEAST(ends_at, ?) - GREATEST(starts_at, ?))) / 60 ELSE 0 END), 0) AS numerator_minutes", [$endUtc, $startUtc])
                ->first();
            $denominator = (float) ($row->denominator_minutes ?? 0);
            $numerator = (float) ($row->numerator_minutes ?? 0);

            return [
                'numerator_minutes' => (int) round($numerator),
                'denominator_minutes' => (int) round($denominator),
                'occupancy_percent' => $denominator <= 0 ? null : round(100 * $numerator / $denominator, 2),
                'state' => $denominator <= 0 ? 'no_comparison_basis' : 'available',
            ];
        };

        return [
            'available' => true,
            'timezone' => $timezone,
            'instructor_slots' => $aggregate('instructor_id'),
            'vehicle_slots' => $aggregate('vehicle_id'),
            'definition' => 'Occupancy of recorded availability slots only; excludes unpublished working patterns, unrecorded work and sessions without an availability slot.',
        ];
    }

    /** @return array<string,mixed> */
    private function trainingOutcomesPeriod(string $organizationId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        if (! Schema::hasTable('internal_exam_attempts') || ! Schema::hasTable('internal_exam_results')) {
            return ['available' => false, 'reason' => 'source_unavailable'];
        }

        $startUtc = $from->startOfDay()->utc();
        $endUtc = $to->addDay()->startOfDay()->utc();
        $periodEvidence = DB::table('internal_exam_attempts as a')
            ->where('a.organization_id', $organizationId)
            ->where(function ($query) use ($startUtc, $endUtc): void {
                $query->where(function ($finished) use ($startUtc, $endUtc): void {
                    $finished->where('a.finished_at', '>=', $startUtc)->where('a.finished_at', '<', $endUtc);
                })->orWhere(function ($aborted) use ($startUtc, $endUtc): void {
                    $aborted->where('a.technical_aborted_at', '>=', $startUtc)->where('a.technical_aborted_at', '<', $endUtc);
                })->orWhere(function ($invalidated) use ($startUtc, $endUtc): void {
                    $invalidated->where('a.invalidated_at', '>=', $startUtc)->where('a.invalidated_at', '<', $endUtc);
                })->orWhere(function ($started) use ($startUtc, $endUtc): void {
                    $started->where('a.started_at', '>=', $startUtc)->where('a.started_at', '<', $endUtc);
                })->orWhere(function ($created) use ($startUtc, $endUtc): void {
                    $created->where('a.created_at', '>=', $startUtc)->where('a.created_at', '<', $endUtc);
                });
            });
        $cohort = DB::table('internal_exam_attempts as a')
            ->where('a.organization_id', $organizationId)
            ->whereNotNull('a.finished_at')
            ->where('a.finished_at', '>=', $startUtc)
            ->where('a.finished_at', '<', $endUtc);

        $valid = (clone $cohort)->join('internal_exam_results as r', function ($join): void {
            $join->on('r.organization_id', '=', 'a.organization_id')
                ->on('r.internal_exam_attempt_id', '=', 'a.id');
        })->whereIn('a.status', ['passed', 'failed'])
            ->whereRaw("a.status = CASE WHEN r.passed = TRUE THEN 'passed' ELSE 'failed' END");

        $firstSequenceByPart = DB::table('internal_exam_attempts')
            ->where('organization_id', $organizationId)
            ->select(['course_enrollment_id', 'exam_part'])
            ->selectRaw('MIN(course_attempt_sequence) AS first_sequence')
            ->groupBy('course_enrollment_id', 'exam_part');
        $first = (clone $valid)->joinSub($firstSequenceByPart, 'first_part_attempt', function ($join): void {
            $join->on('first_part_attempt.course_enrollment_id', '=', 'a.course_enrollment_id')
                ->on('first_part_attempt.exam_part', '=', 'a.exam_part')
                ->on('first_part_attempt.first_sequence', '=', 'a.course_attempt_sequence');
        });
        $aggregate = static function (Builder $query): array {
            $rows = (clone $query)->selectRaw('a.exam_part, dc.code AS category, COUNT(*) AS denominator, COUNT(*) FILTER (WHERE r.passed = TRUE) AS passed')
                ->leftJoin('driving_categories as dc', 'dc.id', '=', 'a.driving_category_id')
                ->groupBy('a.exam_part', 'dc.code')->orderBy('a.exam_part')->orderBy('dc.code')->get();

            return $rows->map(static function ($row): array {
                $denominator = (int) $row->denominator;
                $passed = (int) $row->passed;

                return [
                    'exam_part' => (string) $row->exam_part,
                    'category' => $row->category,
                    'passed' => $passed,
                    'failed' => $denominator - $passed,
                    'denominator' => $denominator,
                    'pass_rate_percent' => $denominator === 0 ? null : round(100 * $passed / $denominator, 2),
                    'state' => $denominator === 0 ? 'no_comparison_basis' : 'available',
                ];
            })->all();
        };

        $validCount = (clone $valid)->count('a.id');
        $allCount = (clone $periodEvidence)->count('a.id');

        return [
            'available' => true,
            'first_attempts' => $aggregate($first),
            'first_attempts_state' => $first->count() === 0 ? 'no_comparison_basis' : 'available',
            'all_valid_attempts' => $aggregate($valid),
            'all_valid_attempts_state' => $validCount === 0 ? 'no_comparison_basis' : 'available',
            'excluded_evidence_count' => max(0, $allCount - $validCount),
            'definition' => 'Attempt-level rates use immutable internal_exam_results for terminal passed/failed attempts. First attempts use course_attempt_sequence = 1. Excluded evidence is not treated as failure.',
        ];
    }

    /** @return array<string,mixed> */
    private function receivablesSnapshot(string $organizationId, CarbonImmutable $cutoff, string $timezone): array
    {
        if (! Schema::hasTable('student_charges') || ! Schema::hasTable('student_payments')) {
            return ['available' => false, 'reason' => 'source_unavailable'];
        }

        $payments = DB::table('student_payments as p')
            ->where('p.organization_id', $organizationId)
            ->where('p.paid_at', '<=', $cutoff)
            ->where(function ($query) use ($cutoff): void {
                $query->whereNull('p.reversed_at')->orWhere('p.reversed_at', '>', $cutoff);
            })
            ->select('p.organization_id', 'p.charge_id', 'p.student_id')
            ->selectRaw('SUM(p.amount_minor) AS paid_minor')
            ->groupBy('p.organization_id', 'p.charge_id', 'p.student_id');

        $charges = DB::table('student_charges as c')
            ->leftJoinSub($payments, 'eligible_payments', function ($join): void {
                $join->on('eligible_payments.organization_id', '=', 'c.organization_id')
                    ->on('eligible_payments.charge_id', '=', 'c.id')
                    ->on('eligible_payments.student_id', '=', 'c.student_id');
            })
            ->where('c.organization_id', $organizationId)
            ->where('c.created_at', '<=', $cutoff)
            ->where(function ($query) use ($cutoff): void {
                $query->whereNull('c.cancelled_at')->orWhere('c.cancelled_at', '>', $cutoff);
            })
            ->select(['c.currency', 'c.due_at'])
            ->selectRaw('c.amount_minor - COALESCE(eligible_payments.paid_minor, 0) AS outstanding_minor')
            ->get();

        $buckets = [
            'not_due' => ['amount_minor' => 0, 'charges' => 0],
            'due_today' => ['amount_minor' => 0, 'charges' => 0],
            'overdue_1_30' => ['amount_minor' => 0, 'charges' => 0],
            'overdue_31_60' => ['amount_minor' => 0, 'charges' => 0],
            'overdue_61_90' => ['amount_minor' => 0, 'charges' => 0],
            'overdue_over_90' => ['amount_minor' => 0, 'charges' => 0],
            'no_due_date' => ['amount_minor' => 0, 'charges' => 0],
        ];
        $snapshotDate = $cutoff->setTimezone($timezone)->toDateString();
        $snapshotDay = CarbonImmutable::createFromFormat('!Y-m-d', $snapshotDate, $timezone);
        if (! $snapshotDay instanceof CarbonImmutable) {
            return ['available' => false, 'reason' => 'invalid_snapshot_date'];
        }

        foreach ($charges as $charge) {
            if (trim((string) $charge->currency) !== 'PLN') {
                return ['available' => false, 'reason' => 'mixed_or_unsupported_currency'];
            }
            $amount = (int) $charge->outstanding_minor;
            if ($amount < 0) {
                return ['available' => false, 'reason' => 'ledger_integrity_error'];
            }
            if ($amount === 0) {
                continue;
            }

            if ($charge->due_at === null) {
                $bucket = 'no_due_date';
            } else {
                $dueDate = CarbonImmutable::createFromFormat('!Y-m-d', (string) $charge->due_at, $timezone);
                if (! $dueDate instanceof CarbonImmutable) {
                    return ['available' => false, 'reason' => 'invalid_due_date'];
                }
                if ($dueDate > $snapshotDay) {
                    $bucket = 'not_due';
                } else {
                    $daysOverdue = (int) $dueDate->diff($snapshotDay)->days;
                    $bucket = match (true) {
                        $daysOverdue === 0 => 'due_today',
                        $daysOverdue <= 30 => 'overdue_1_30',
                        $daysOverdue <= 60 => 'overdue_31_60',
                        $daysOverdue <= 90 => 'overdue_61_90',
                        default => 'overdue_over_90',
                    };
                }
            }

            $buckets[$bucket]['amount_minor'] += $amount;
            $buckets[$bucket]['charges']++;
        }

        $totalAmount = array_sum(array_column($buckets, 'amount_minor'));
        $totalCharges = array_sum(array_column($buckets, 'charges'));
        $overdueAmount = $buckets['overdue_1_30']['amount_minor']
            + $buckets['overdue_31_60']['amount_minor']
            + $buckets['overdue_61_90']['amount_minor']
            + $buckets['overdue_over_90']['amount_minor'];
        $overdueCharges = $buckets['overdue_1_30']['charges']
            + $buckets['overdue_31_60']['charges']
            + $buckets['overdue_61_90']['charges']
            + $buckets['overdue_over_90']['charges'];

        return [
            'available' => true,
            'snapshot_date' => $snapshotDate,
            'timezone' => $timezone,
            'currency' => 'PLN',
            'buckets' => $buckets,
            'total_open_minor' => $totalAmount,
            'total_open_charges' => $totalCharges,
            'overdue_minor' => $overdueAmount,
            'overdue_charges' => $overdueCharges,
            'definition' => 'Point-in-time student charge balances at local period end; payments and cancellations are reconstructed from their effective timestamps. Not cash received, accounting revenue or a debt-warning workflow.',
        ];
    }

    /** @return array<string,mixed> */
    private function courseCostsPeriod(string $organizationId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        if (! Schema::hasTable('organization_expenses') || ! Schema::hasTable('course_enrollments')) {
            return ['available' => false, 'reason' => 'source_unavailable'];
        }

        $orphaned = DB::table('organization_expenses as e')
            ->leftJoin('course_enrollments as c', function ($join): void {
                $join->on('c.organization_id', '=', 'e.organization_id')
                    ->on('c.id', '=', 'e.course_enrollment_id');
            })
            ->where('e.organization_id', $organizationId)
            ->whereNotNull('e.course_enrollment_id')
            ->whereNull('c.id')
            ->exists();

        if ($orphaned) {
            return ['available' => false, 'reason' => 'ledger_integrity_error'];
        }

        $expenses = DB::table('organization_expenses')
            ->where('organization_id', $organizationId)
            ->whereNull('cancelled_at')
            ->whereBetween('incurred_on', [$from->toDateString(), $to->toDateString()]);
        $currencies = (clone $expenses)->distinct()->pluck('currency')
            ->map(static fn ($value): string => trim((string) $value))->all();

        if (array_diff($currencies, ['PLN']) !== []) {
            return ['available' => false, 'reason' => 'mixed_or_unsupported_currency'];
        }

        $rows = (clone $expenses)
            ->selectRaw("CASE WHEN course_enrollment_id IS NULL THEN 'shared' ELSE 'direct' END AS attribution")
            ->addSelect('category')
            ->selectRaw('SUM(amount_minor) AS amount_minor, COUNT(*) AS entries')
            ->groupBy('attribution', 'category')
            ->orderBy('attribution')
            ->orderBy('category')
            ->get();

        $direct = ['amount_minor' => 0, 'entries' => 0];
        $shared = ['amount_minor' => 0, 'entries' => 0];
        $directByCategory = [];
        $sharedByCategory = [];

        foreach ($rows as $row) {
            $entry = [
                'category' => (string) $row->category,
                'amount_minor' => (int) $row->amount_minor,
                'entries' => (int) $row->entries,
            ];

            if ($row->attribution === 'direct') {
                $direct['amount_minor'] += $entry['amount_minor'];
                $direct['entries'] += $entry['entries'];
                $directByCategory[] = $entry;
            } else {
                $shared['amount_minor'] += $entry['amount_minor'];
                $shared['entries'] += $entry['entries'];
                $sharedByCategory[] = $entry;
            }
        }

        return [
            'available' => true,
            'currency' => 'PLN',
            'direct' => $direct,
            'shared_unallocated' => $shared,
            'direct_by_expense_category' => $directByCategory,
            'shared_by_expense_category' => $sharedByCategory,
            'definition' => 'Direct costs are active organization expense entries explicitly linked to a course by the operator. Shared costs remain unallocated. This is not course margin, profit or an accounting statement.',
        ];
    }

    /** @return array<string,mixed> */
    private function financePeriod(string $organizationId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        if (! Schema::hasTable('student_payments') || ! Schema::hasTable('student_charges') || ! Schema::hasTable('organization_expenses')) {
            return ['available' => false, 'reason' => 'source_unavailable'];
        }

        $startUtc = $from->startOfDay()->utc();
        $endUtc = $to->addDay()->startOfDay()->utc();
        $payments = DB::table('student_payments as p')
            ->join('student_charges as c', function ($join): void {
                $join->on('c.organization_id', '=', 'p.organization_id')
                    ->on('c.id', '=', 'p.charge_id')->on('c.student_id', '=', 'p.student_id');
            })
            ->where('p.organization_id', $organizationId)->whereNull('p.reversed_at')
            ->whereNull('c.cancelled_at')->where('p.paid_at', '>=', $startUtc)->where('p.paid_at', '<', $endUtc);
        $currencies = (clone $payments)->distinct()->pluck('p.currency')->map(static fn ($v): string => (string) $v)->all();
        $expenses = DB::table('organization_expenses')->where('organization_id', $organizationId)
            ->whereNull('cancelled_at')->whereBetween('incurred_on', [$from->toDateString(), $to->toDateString()]);
        $expenseCurrencies = (clone $expenses)->distinct()->pluck('currency')->map(static fn ($v): string => trim((string) $v))->all();
        if (array_diff($currencies, ['PLN']) !== [] || array_diff($expenseCurrencies, ['PLN']) !== []) {
            return ['available' => false, 'reason' => 'mixed_or_unsupported_currency'];
        }

        $received = (int) (clone $payments)->sum('p.amount_minor');
        $spent = (int) (clone $expenses)->sum('amount_minor');
        $bySource = (clone $payments)->selectRaw('p.payment_method AS source, SUM(p.amount_minor) AS amount_minor, COUNT(*) AS entries')
            ->groupBy('p.payment_method')->orderBy('p.payment_method')->get()
            ->map(static fn ($row): array => ['source' => $row->source, 'amount_minor' => (int) $row->amount_minor, 'entries' => (int) $row->entries])->all();
        $byCategory = (clone $expenses)->selectRaw('category, SUM(amount_minor) AS amount_minor, COUNT(*) AS entries')
            ->groupBy('category')->orderBy('category')->get()
            ->map(static fn ($row): array => ['category' => (string) $row->category, 'amount_minor' => (int) $row->amount_minor, 'entries' => (int) $row->entries])->all();

        return [
            'available' => true, 'currency' => 'PLN',
            'received_minor' => $received, 'recorded_expenses_minor' => $spent,
            'net_cash_flow_minor' => $received - $spent,
            'payments_by_method' => $bySource, 'expenses_by_category' => $byCategory,
            'definitions' => [
                'received' => 'Non-reversed student payments on non-cancelled charges grouped by paid_at; cash received, not revenue.',
                'expenses' => 'Non-cancelled organization expense records grouped by incurred_on; recorded expenses, not a complete accounting ledger.',
                'net_cash_flow' => 'Received student payments minus recorded organization expenses; not accounting profit.',
            ],
        ];
    }
}
