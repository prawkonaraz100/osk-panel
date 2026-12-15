<?php

namespace App\Modules\OwnerCockpit;

use App\Modules\IdentityTenant\TenantAuthorizer;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class OwnerCockpitService
{
    public function __construct(private readonly TenantAuthorizer $authorizer) {}

    /** @return array<string,mixed> */
    public function report(string $sessionId, ?string $from, ?string $to): array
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

        return DB::transaction(function () use ($sessionId, $organizationId, $from, $to, $timezone, $start, $end, $previousFrom, $previousTo): array {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $asOf = CarbonImmutable::now('UTC');
            $salesAllowed = $this->allowed($sessionId, $organizationId, ['sales_leads.view', 'sales_lead_tasks.view']);
            $financeAllowed = $this->allowed($sessionId, $organizationId, ['student_finance.view', 'organization_expenses.view']);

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
