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
                ->groupBy('preferred_contact_channel')
                ->orderBy('preferred_contact_channel')
                ->get()
                ->map(static fn ($row): array => [
                    'preferred_contact_channel' => $row->preferred_contact_channel,
                    'total' => (int) $row->total,
                ])->all();
            $byCategory = (clone $leads)->leftJoin('driving_categories as dc', 'dc.id', '=', 'sales_leads.requested_category_id')
                ->selectRaw('sales_leads.requested_category_id, dc.code, dc.label, COUNT(*) AS total')
                ->groupBy('sales_leads.requested_category_id', 'dc.code', 'dc.label')
                ->orderBy('dc.code')
                ->orderBy('sales_leads.requested_category_id')
                ->get()
                ->map(static fn ($row): array => [
                    'requested_category_id' => $row->requested_category_id,
                    'code' => $row->code,
                    'label' => $row->label,
                    'total' => (int) $row->total,
                ])->all();
            $byAssignee = (clone $leads)->leftJoin('organization_memberships as m', function ($join): void {
                $join->on('m.id', '=', 'sales_leads.assigned_membership_id')->on('m.organization_id', '=', 'sales_leads.organization_id');
            })->leftJoin('users as u', 'u.id', '=', 'm.user_id')
                ->selectRaw('sales_leads.assigned_membership_id, u.first_name, u.last_name, COUNT(*) AS total')
                ->groupBy('sales_leads.assigned_membership_id', 'u.first_name', 'u.last_name')
                ->orderBy('sales_leads.assigned_membership_id')->get()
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

            return [
                'timezone' => $timezone,
                'as_of' => $asOf->toIso8601String(),
                'total' => $total,
                'converted' => $converted,
                'conversion_rate_percent' => $total === 0 ? 0.0 : round(100 * $converted / $total, 2),
                'overdue_tasks' => $overdue,
                'by_status' => $byStatus,
                'by_source' => $bySource,
                'by_contact_channel' => $byContactChannel,
                'by_category' => $byCategory,
                'by_assignee' => $byAssignee,
            ];
        });
    }
}
