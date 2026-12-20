<?php

namespace Tests\Feature;

use App\Modules\SalesCrm\SalesLeadService;
use App\Modules\SalesCrm\SalesReportService;
use App\Support\Migrations\Stage5SalesCrmLeadsMigrationPlan;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class SalesCrmFunnelAnalyticsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FoundationSchema::reset();
        $plan = app(Stage5SalesCrmLeadsMigrationPlan::class);
        $plan->validate();
        foreach (['preflight', 'expand', 'validate'] as $phase) {
            $exit = Artisan::call('migration:stage5:sales-crm:controlled', [
                '--plan' => $plan->identity(),
                '--execution' => $plan->executionIdentity(),
                '--phase' => $phase,
                '--force' => true,
            ]);
            $this->assertSame(0, $exit, Artisan::output());
        }
    }

    public function test_funnel_counts_distinct_historical_stages_and_osk_local_cohorts(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        $other = FoundationSchema::actorWithSalesCrm();
        foreach (['sales_leads.view', 'sales_lead_tasks.view', 'sales_lead_tasks.manage', 'sales_leads.create', 'sales_leads.transition'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        DB::table('organizations')->where('id', $actor['organization_id'])->update(['timezone' => 'Europe/Warsaw']);

        $session = $actor['session_id'];
        $service = app(SalesLeadService::class);
        Carbon::setTestNow('2026-03-20T09:00:00Z');
        CarbonImmutable::setTestNow('2026-03-20T09:00:00Z');
        try {
            $lead = $service->create($session, [
                'first_name' => 'Alicja', 'last_name' => 'Kohorta', 'phone' => '500100101',
            ], (string) Str::uuid7());
            Carbon::setTestNow('2026-03-21T09:00:00Z');
            CarbonImmutable::setTestNow('2026-03-21T09:00:00Z');
            $service->transition($session, $lead['id'], 'contacted', null, (string) Str::uuid7(), '"v1"');
            Carbon::setTestNow('2026-03-22T09:00:00Z');
            CarbonImmutable::setTestNow('2026-03-22T09:00:00Z');
            $service->transition($session, $lead['id'], 'qualified', null, (string) Str::uuid7(), '"v2"');
            Carbon::setTestNow('2026-03-23T09:00:00Z');
            CarbonImmutable::setTestNow('2026-03-23T09:00:00Z');
            $service->transition($session, $lead['id'], 'offer_sent', null, (string) Str::uuid7(), '"v3"');
            Carbon::setTestNow('2026-03-25T09:00:00Z');
            CarbonImmutable::setTestNow('2026-03-25T09:00:00Z');
            $service->create($session, [
                'first_name' => 'Beata', 'last_name' => 'Nowa', 'phone' => '500100102',
            ], (string) Str::uuid7());
            $this->withSession(['auth_session_id' => $session])
                ->postJson('/api/v1/sales/leads/'.$lead['id'].'/tasks', [
                    'title' => 'Oddzwonić dzisiaj',
                    'due_at' => '2026-03-27T10:30:00+01:00',
                    'assigned_membership_id' => $actor['membership_id'],
                ], ['Idempotency-Key' => (string) Str::uuid7()])
                ->assertCreated();
            Carbon::setTestNow('2026-03-27T09:00:00Z');
            CarbonImmutable::setTestNow('2026-03-27T09:00:00Z');

            $report = app(SalesReportService::class)->summary($session);
            $stages = collect($report['funnel']['stages'])->keyBy('stage');
            $this->assertSame(2, $stages['new']['total']);
            $this->assertSame(1, $stages['contacted']['total']);
            $this->assertSame(1, $stages['qualified']['total']);
            $this->assertSame(1, $stages['offer_sent']['total']);

            $ages = collect($report['funnel']['stage_ages'])->keyBy('stage');
            $this->assertSame(1, $ages['offer_sent']['lead_count']);
            $this->assertSame(4.0, $ages['offer_sent']['average_days_in_stage']);
            $this->assertSame(1, $ages['new']['lead_count']);
            $this->assertSame(2.0, $ages['new']['average_days_in_stage']);

            $transitions = collect($report['funnel']['transitions']);
            $this->assertSame(1, $transitions->where('from_status', 'new')->where('to_status', 'contacted')->sum('total'));
            $this->assertSame(1, $transitions->where('from_status', 'contacted')->where('to_status', 'qualified')->sum('total'));
            $this->assertSame(1, $transitions->where('from_status', 'qualified')->where('to_status', 'offer_sent')->sum('total'));

            $this->assertSame('distinct_non_archived_leads_ever_reaching_stage', $report['funnel']['basis']);
            $this->assertSame(12, $report['funnel']['cohort_window_months']);
            $march = collect($report['funnel']['cohorts'])->firstWhere('month', '2026-03');
            $this->assertNotNull($march);
            $this->assertSame(2, $march['leads']);
            $this->assertSame(1, $march['qualified']);
            $this->assertSame(1, $march['offers']);
            $this->assertSame(0, $march['converted']);
            $this->assertSame(0.0, $march['conversion_rate_percent']);
            $this->assertSame(1, $report['next_actions']['unplanned_leads']);
            $this->assertSame(2, $report['next_actions']['unassigned_active_leads']);
            $this->assertSame(1, $report['next_actions']['today_tasks']);
            $this->assertSame('Europe/Warsaw', $report['timezone']);

            $this->expectException(AuthorizationException::class);
            app(SalesReportService::class)->summary($other['session_id']);
        } finally {
            Carbon::setTestNow();
            CarbonImmutable::setTestNow();
        }
    }

    public function test_funnel_excludes_archived_and_foreign_organization_leads(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        $other = FoundationSchema::actorWithSalesCrm();
        foreach ([$actor, $other] as $user) {
            foreach (['sales_leads.view', 'sales_lead_tasks.view', 'sales_leads.create'] as $permission) {
                FoundationSchema::grant($user['membership_id'], $permission, ['organization']);
            }
        }
        $service = app(SalesLeadService::class);
        $visible = $service->create($actor['session_id'], [
            'first_name' => 'Widoczny', 'last_name' => 'Lead', 'phone' => '500200101',
        ], (string) Str::uuid7());
        $service->create($other['session_id'], [
            'first_name' => 'Obcy', 'last_name' => 'Lead', 'phone' => '500200102',
        ], (string) Str::uuid7());
        DB::table('sales_leads')->where('id', $visible['id'])->update(['archived_at' => now()]);

        $report = app(SalesReportService::class)->summary($actor['session_id']);
        $this->assertSame(0, $report['total']);
        $this->assertSame([], $report['funnel']['stages']);
        $this->assertSame([], $report['funnel']['cohorts']);
    }
}
