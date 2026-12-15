<?php

namespace Tests\Feature;

use App\Modules\OwnerCockpit\OwnerCockpitService;
use App\Modules\SalesCrm\SalesLeadService;
use App\Support\Migrations\Stage5OrganizationExpensesMigrationPlan;
use App\Support\Migrations\Stage5SalesCrmLeadsMigrationPlan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class OwnerCockpitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FoundationSchema::reset();
        foreach ([
            [app(Stage5SalesCrmLeadsMigrationPlan::class), 'migration:stage5:sales-crm:controlled'],
            [app(Stage5OrganizationExpensesMigrationPlan::class), 'migration:stage5:organization-expenses:controlled'],
        ] as [$plan, $command]) {
            $plan->validate();
            foreach (['preflight', 'expand', 'validate'] as $phase) {
                self::assertSame(0, Artisan::call($command, [
                    '--plan' => $plan->identity(),
                    '--execution' => $plan->executionIdentity(),
                    '--phase' => $phase,
                    '--force' => true,
                ]), Artisan::output());
            }
        }
    }

    public function test_owner_cockpit_uses_equal_adjacent_local_periods_and_independent_domain_permissions(): void
    {
        $actor = FoundationSchema::actor();
        foreach (['sales_leads.view', 'sales_lead_tasks.view', 'sales_leads.create', 'sales_leads.transition'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        DB::table('organizations')->where('id', $actor['organization_id'])->update(['timezone' => 'Europe/Warsaw']);
        Carbon::setTestNow('2027-03-28T10:00:00Z');
        CarbonImmutable::setTestNow('2027-03-28T10:00:00Z');
        try {
            $leadService = app(SalesLeadService::class);
            $lead = $leadService->create($actor['session_id'], [
                'first_name' => 'Alicja', 'last_name' => 'Kohorta', 'phone' => '500600701',
            ], (string) Str::uuid7());
            $leadService->transition($actor['session_id'], $lead['id'], 'contacted', null, (string) Str::uuid7(), '"v1"');
            $leadService->transition($actor['session_id'], $lead['id'], 'qualified', null, (string) Str::uuid7(), '"v2"');

            $foreign = FoundationSchema::actor();
            foreach (['sales_leads.view', 'sales_lead_tasks.view', 'sales_leads.create'] as $permission) {
                FoundationSchema::grant($foreign['membership_id'], $permission, ['organization']);
            }
            $leadService->create($foreign['session_id'], [
                'first_name' => 'Obcy', 'last_name' => 'Tenant', 'phone' => '500600702',
            ], (string) Str::uuid7());

            $report = app(OwnerCockpitService::class)->report($actor['session_id'], '2027-03-28', '2027-03-28');
            self::assertSame('2027-03-28', $report['period']['from']);
            self::assertSame('2027-03-28', $report['period']['to']);
            self::assertSame('2027-03-27', $report['period']['comparison_from']);
            self::assertSame('2027-03-27', $report['period']['comparison_to']);
            self::assertSame('Europe/Warsaw', $report['period']['timezone']);
            self::assertSame(1, $report['sales']['current']['acquired']);
            self::assertSame(1, $report['sales']['current']['stages']['qualified']);
            self::assertSame(0, $report['sales']['current']['converted']);
            self::assertSame(0.0, $report['sales']['current']['conversion_rate_percent']);
            self::assertNull($report['finance']);
            $this->withSession(['auth_session_id' => $actor['session_id']])
                ->getJson('/api/v1/owner-cockpit?from=2027-03-28&to=2027-03-28')
                ->assertOk()->assertJsonPath('sales.current.acquired', 1)->assertJsonPath('finance', null);
            $this->withSession(['auth_session_id' => $actor['session_id']])
                ->getJson('/api/v1/owner-cockpit?from=2027-03-29&to=2027-03-28')
                ->assertUnprocessable();

            FoundationSchema::grant($actor['membership_id'], 'student_finance.view', ['organization']);
            FoundationSchema::grant($actor['membership_id'], 'organization_expenses.view', ['organization']);
            FoundationSchema::grant($actor['membership_id'], 'sales_lead_tasks.view', []);
            $financeOnly = app(OwnerCockpitService::class)->report($actor['session_id'], '2027-03-28', '2027-03-28');
            self::assertNull($financeOnly['sales']);
            self::assertTrue($financeOnly['finance']['current']['available']);
            self::assertSame(0, $financeOnly['finance']['current']['received_minor']);
            self::assertSame(0, $financeOnly['finance']['current']['recorded_expenses_minor']);
        } finally {
            Carbon::setTestNow();
            CarbonImmutable::setTestNow();
        }
    }

    public function test_default_period_is_derived_from_the_organization_timezone(): void
    {
        $actor = FoundationSchema::actor();
        DB::table('organizations')->where('id', $actor['organization_id'])->update(['timezone' => 'Pacific/Auckland']);
        Carbon::setTestNow('2027-01-01T10:30:00Z');
        CarbonImmutable::setTestNow('2027-01-01T10:30:00Z');
        try {
            $report = app(OwnerCockpitService::class)->report($actor['session_id'], null, null);
            self::assertSame('2027-01-01', $report['period']['to']);
            self::assertSame('2026-12-03', $report['period']['from']);
            self::assertSame('Pacific/Auckland', $report['period']['timezone']);
            self::assertNull($report['sales']);
            self::assertNull($report['finance']);
        } finally {
            Carbon::setTestNow();
            CarbonImmutable::setTestNow();
        }
    }
}
