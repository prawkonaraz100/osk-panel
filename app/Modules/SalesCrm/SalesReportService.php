<?php

namespace App\Modules\SalesCrm;

use App\Modules\IdentityTenant\TenantAuthorizer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class SalesReportService
{
    public function __construct(private readonly TenantAuthorizer $authorizer) {}

    /** @return array<string, mixed> */
    public function summary(string $sessionId): array
    {
        $organizationId = $this->authorizer->activeMembershipForSession($sessionId)['organization_id'];
        $this->authorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.view');
        $this->authorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_lead_tasks.view');

        return DB::transaction(function () use ($organizationId): array {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $timezone = (string) DB::table('organizations')->where('id', $organizationId)->value('timezone');
            $asOfUtc = CarbonImmutable::now('UTC');
            $asOf = $asOfUtc->setTimezone($timezone);
            $leads = DB::table('sales_leads')->where('sales_leads.organization_id', $organizationId)->whereNull('sales_leads.archived_at');
            $byStatus = (clone $leads)->selectRaw('status, COUNT(*) AS total')->groupBy('status')->orderBy('status')->get()
                ->map(static fn ($row): array => ['status' => (string) $row->status, 'total' => (int) $row->total])->all();
            $bySource = (clone $leads)->selectRaw('source_code, COUNT(*) AS total')->groupBy('source_code')->orderBy('source_code')->get()
                ->map(static fn ($row): array => ['source_code' => $row->source_code, 'total' => (int) $row->total])->all();
            $byContactChannel = (clone $leads)->selectRaw('preferred_contact_channel, COUNT(*) AS total')
                ->groupBy('preferred_contact_channel')->orderBy('preferred_contact_channel')->get()
                ->map(static fn ($row): array => ['preferred_contact_channel' => $row->preferred_contact_channel, 'total' => (int) $row->total])->all();
            $byCategory = (clone $leads)->leftJoin('driving_categories as dc', 'dc.id', '=', 'sales_leads.requested_category_id')
                ->selectRaw('sales_leads.requested_category_id, dc.code, dc.label, COUNT(*) AS total')
                ->groupBy('sales_leads.requested_category_id', 'dc.code', 'dc.label')->orderBy('dc.code')->orderBy('sales_leads.requested_category_id')->get()
                ->map(static fn ($row): array => [
                    'requested_category_id' => $row->requested_category_id, 'code' => $row->code,
                    'label' => $row->label, 'total' => (int) $row->total,
                ])->all();
            $byAssignee = (clone $leads)->leftJoin('organization_memberships as m', function ($join): void {
                $join->on('m.id', '=', 'sales_leads.assigned_membership_id')->on('m.organization_id', '=', 'sales_leads.organization_id');
            })->leftJoin('users as u', 'u.id', '=', 'm.user_id')
                ->selectRaw('sales_leads.assigned_membership_id, u.first_name, u.last_name, COUNT(*) AS total')
                ->groupBy('sales_leads.assigned_membership_id', 'u.first_name', 'u.last_name')->orderBy('sales_leads.assigned_membership_id')->get()
                ->map(static fn ($row): array => [
                    'assigned_membership_id' => $row->assigned_membership_id,
                    'label' => $row->assigned_membership_id === null ? null : trim((string) $row->first_name.' '.(string) $row->last_name),
                    'total' => (int) $row->total,
                ])->all();

            $total = (clone $leads)->count();
            $converted = (clone $leads)->where('status', 'enrolled')->whereNotNull('converted_student_id')->count();
            $overdue = DB::table('sales_lead_tasks as t')->join('sales_leads as l', function ($join): void {
                $join->on('l.id', '=', 't.sales_lead_id')->on('l.organization_id', '=', 't.organization_id');
            })->where('t.organization_id', $organizationId)->whereNull('l.archived_at')
                ->where('t.status', 'open')->where('t.due_at', '<', $asOfUtc)->count();

            $dayStartUtc = $asOf->startOfDay()->utc();
            $dayEndUtc = $asOf->addDay()->startOfDay()->utc();
            $todayTasks = DB::table('sales_lead_tasks as t')->join('sales_leads as l', function ($join): void {
                $join->on('l.id', '=', 't.sales_lead_id')->on('l.organization_id', '=', 't.organization_id');
            })->where('t.organization_id', $organizationId)->whereNull('l.archived_at')
                ->where('t.status', 'open')->where('t.due_at', '>=', $dayStartUtc)->where('t.due_at', '<', $dayEndUtc)->count();
            $unassignedActiveLeads = (clone $leads)->whereNull('assigned_membership_id')
                ->whereIn('status', ['new', 'contacted', 'qualified', 'offer_sent'])->count();

            // Build stage reach from immutable transitions plus the current state. A lead is counted once per stage.
            $stageReach = DB::table('sales_lead_lifecycle_events')
                ->where('organization_id', $organizationId)->where('event_type', 'status_transitioned')
                ->whereNotNull('to_status')->select('sales_lead_id', 'to_status as stage')
                ->unionAll(DB::table('sales_lead_lifecycle_events')
                    ->where('organization_id', $organizationId)->where('event_type', 'status_transitioned')
                    ->whereNotNull('from_status')->select('sales_lead_id', 'from_status as stage'))
                ->unionAll(DB::table('sales_leads')->where('organization_id', $organizationId)
                    ->whereNull('archived_at')->select('id as sales_lead_id', 'status as stage'));
            $reached = DB::query()->fromSub($stageReach, 'reach')
                ->join('sales_leads as l', 'l.id', '=', 'reach.sales_lead_id')
                ->where('l.organization_id', $organizationId)->whereNull('l.archived_at')
                ->selectRaw('reach.stage, COUNT(DISTINCT l.id) AS total')
                ->groupBy('reach.stage')->orderBy('reach.stage')->get()
                ->map(static fn ($row): array => ['stage' => (string) $row->stage, 'total' => (int) $row->total])->all();

            $transitions = DB::table('sales_lead_lifecycle_events')
                ->where('organization_id', $organizationId)->where('event_type', 'status_transitioned')
                ->whereNotNull('from_status')->whereNotNull('to_status')
                ->selectRaw('from_status, to_status, COUNT(*) AS total')
                ->groupBy('from_status', 'to_status')->orderBy('from_status')->orderBy('to_status')->get()
                ->map(static fn ($row): array => [
                    'from_status' => (string) $row->from_status, 'to_status' => (string) $row->to_status,
                    'total' => (int) $row->total,
                ])->all();

            $latestStage = DB::table('sales_lead_lifecycle_events as e')
                ->selectRaw('DISTINCT ON (e.sales_lead_id) e.sales_lead_id, e.to_status, e.event_type, e.occurred_at')
                ->where('e.organization_id', $organizationId)->whereIn('e.event_type', ['created', 'status_transitioned'])
                ->orderBy('e.sales_lead_id')->orderByDesc('e.occurred_at')->orderByDesc('e.id');
            $stageAges = DB::table('sales_leads as l')->leftJoinSub($latestStage, 's', 's.sales_lead_id', '=', 'l.id')
                ->where('l.organization_id', $organizationId)->whereNull('l.archived_at')
                ->selectRaw('COALESCE(s.to_status, l.status) AS stage, COUNT(*) AS lead_count, AVG(EXTRACT(EPOCH FROM (?::timestamptz - COALESCE(s.occurred_at, l.created_at)))) AS average_seconds', [$asOfUtc->toIso8601String()])
                ->groupByRaw('COALESCE(s.to_status, l.status)')->orderByRaw('COALESCE(s.to_status, l.status)')->get()
                ->map(static fn ($row): array => [
                    'stage' => (string) $row->stage, 'lead_count' => (int) $row->lead_count,
                    'average_days_in_stage' => round(max(0, (float) $row->average_seconds) / 86400, 2),
                ])->all();

            $cohortStartUtc = $asOf->subMonths(11)->startOfMonth()->utc();
            $cohorts = DB::table('sales_leads as l')
                ->leftJoinSub($stageReach, 'reach', 'reach.sales_lead_id', '=', 'l.id')
                ->where('l.organization_id', $organizationId)->whereNull('l.archived_at')
                ->where('l.created_at', '>=', $cohortStartUtc)
                ->selectRaw("to_char(date_trunc('month', l.created_at AT TIME ZONE ?), 'YYYY-MM') AS cohort_month", [$timezone])
                ->selectRaw('COUNT(DISTINCT l.id) AS leads')
                ->selectRaw("COUNT(DISTINCT l.id) FILTER (WHERE reach.stage = 'qualified') AS qualified")
                ->selectRaw("COUNT(DISTINCT l.id) FILTER (WHERE reach.stage = 'offer_sent') AS offers")
                ->selectRaw("COUNT(DISTINCT l.id) FILTER (WHERE reach.stage = 'enrolled' AND l.converted_student_id IS NOT NULL) AS converted")
                ->groupBy('cohort_month')->orderBy('cohort_month')->get()
                ->map(static function ($row): array {
                    $leads = (int) $row->leads;
                    $convertedCohort = (int) $row->converted;

                    return [
                        'month' => (string) $row->cohort_month, 'leads' => $leads,
                        'qualified' => (int) $row->qualified, 'offers' => (int) $row->offers,
                        'converted' => $convertedCohort,
                        'conversion_rate_percent' => $leads === 0 ? 0.0 : round(100 * $convertedCohort / $leads, 2),
                    ];
                })->all();

            $nextFollowUps = (clone $leads)->whereNotIn('status', ['enrolled', 'lost', 'withdrawn'])
                ->selectRaw("COUNT(*) FILTER (WHERE next_follow_up_at IS NULL AND NOT EXISTS (SELECT 1 FROM sales_lead_tasks t WHERE t.organization_id = sales_leads.organization_id AND t.sales_lead_id = sales_leads.id AND t.status = 'open')) AS unplanned")
                ->selectRaw('COUNT(*) FILTER (WHERE next_follow_up_at < ?::timestamptz) AS overdue', [$asOfUtc->toIso8601String()])
                ->selectRaw('COUNT(*) FILTER (WHERE next_follow_up_at >= ?::timestamptz) AS upcoming', [$asOfUtc->toIso8601String()])
                ->first();

            return [
                'timezone' => $timezone, 'as_of' => $asOf->toIso8601String(),
                'total' => $total, 'converted' => $converted,
                'conversion_rate_percent' => $total === 0 ? 0.0 : round(100 * $converted / $total, 2),
                'overdue_tasks' => $overdue,
                'by_status' => $byStatus, 'by_source' => $bySource, 'by_contact_channel' => $byContactChannel,
                'by_category' => $byCategory, 'by_assignee' => $byAssignee,
                'funnel' => [
                    'basis' => 'distinct_non_archived_leads_ever_reaching_stage',
                    'stages' => $reached, 'transitions' => $transitions, 'stage_ages' => $stageAges,
                    'cohort_window_months' => 12, 'cohorts' => $cohorts,
                ],
                'next_actions' => [
                    'unplanned_leads' => (int) ($nextFollowUps->unplanned ?? 0),
                    'overdue_leads' => (int) ($nextFollowUps->overdue ?? 0),
                    'upcoming_leads' => (int) ($nextFollowUps->upcoming ?? 0),
                    'overdue_tasks' => $overdue,
                    'today_tasks' => $todayTasks,
                    'unassigned_active_leads' => $unassignedActiveLeads,
                ],
            ];
        });
    }
}
