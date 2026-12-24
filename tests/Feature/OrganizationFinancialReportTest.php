<?php

namespace Tests\Feature;

use App\Modules\OrganizationFinancialReports\OrganizationFinancialReportService;
use App\Modules\StudentFinance\StudentFinanceService;
use App\Modules\StudentsCourses\StudentService;
use App\Support\Migrations\Stage5OrganizationExpensesMigrationPlan;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class OrganizationFinancialReportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FoundationSchema::reset();
    }

    public function test_report_uses_actual_receipt_and_expense_dates_and_excludes_reversed_or_cancelled_rows(): void
    {
        DB::beginTransaction();
        try {
            $plan = app(Stage5OrganizationExpensesMigrationPlan::class);
            $plan->validate();
            foreach (['preflight', 'expand', 'validate'] as $phase) {
                $this->assertSame(0, Artisan::call('migration:stage5:organization-expenses:controlled', [
                    '--plan' => $plan->identity(),
                    '--execution' => $plan->executionIdentity(),
                    '--phase' => $phase,
                    '--force' => true,
                ]), Artisan::output());
            }

            $actor = FoundationSchema::actor();
            foreach ([
                'students.view', 'students.create',
                'student_finance.view', 'student_finance.create_charge',
                'student_finance.record_payment', 'student_finance.reverse_payment',
                'student_finance.cancel_charge',
                'organization_expenses.view',
            ] as $permission) {
                FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
            }

            $url = '/api/v1/organization/financial-report?from=2027-01-01&to=2027-03-31';
            $session = ['auth_session_id' => $actor['session_id']];
            $this->withSession($session)->getJson($url)->assertOk();
            $this->withSession($session)->getJson($url, ['X-Office-Context' => str_repeat('0', 64)])
                ->assertStatus(409)->assertJsonPath('error.code', 'OFFICE_CONTEXT_CHANGED');
            foreach (['organization_expenses.view', 'student_finance.view'] as $required) {
                FoundationSchema::grant($actor['membership_id'], $required, []);
                $this->withSession($session)->getJson($url)->assertForbidden();
                FoundationSchema::grant($actor['membership_id'], $required, ['organization']);
            }

            $student = app(StudentService::class)->create($actor['session_id'], [
                'first_name' => 'Anna',
                'last_name' => 'Raportowa',
                'pesel' => '02070803628',
                'no_pesel' => false,
            ], (string) Str::uuid7());

            $finance = app(StudentFinanceService::class);
            $charge = $finance->createCharge($actor['session_id'], $student['id'], [
                'title' => 'Kurs kat. B',
                'amount' => ['amount_minor' => 50000, 'currency' => 'PLN'],
            ], (string) Str::uuid7());
            $included = $finance->recordPayment($actor['session_id'], $student['id'], [
                'charge_id' => $charge['id'],
                'amount' => ['amount_minor' => 30000, 'currency' => 'PLN'],
                // UTC instant falls in January in Warsaw: report groups by Warsaw civil date.
                'paid_at' => '2026-12-31T23:30:00-05:00',
            ], (string) Str::uuid7());

            $reversed = $finance->recordPayment($actor['session_id'], $student['id'], [
                'charge_id' => $charge['id'],
                'amount' => ['amount_minor' => 5000, 'currency' => 'PLN'],
                'paid_at' => '2027-01-12T10:00:00+01:00',
            ], (string) Str::uuid7());
            $finance->reversePayment($actor['session_id'], $student['id'], $reversed['id'], 'Test reversal', (string) Str::uuid7());

            // March's final Warsaw-local day is included; February deliberately stays empty.
            $finance->recordPayment($actor['session_id'], $student['id'], [
                'charge_id' => $charge['id'],
                'amount' => ['amount_minor' => 7000, 'currency' => 'PLN'],
                'paid_at' => '2027-03-31T23:59:00+02:00',
            ], (string) Str::uuid7());

            // A cancelled charge is excluded even when its historical payment was reversed first.
            $cancelledCharge = $finance->createCharge($actor['session_id'], $student['id'], [
                'title' => 'Anulowana należność',
                'amount' => ['amount_minor' => 4000, 'currency' => 'PLN'],
            ], (string) Str::uuid7());
            $cancelledPayment = $finance->recordPayment($actor['session_id'], $student['id'], [
                'charge_id' => $cancelledCharge['id'],
                'amount' => ['amount_minor' => 4000, 'currency' => 'PLN'],
                'paid_at' => '2027-02-10T12:00:00+01:00',
            ], (string) Str::uuid7());
            $finance->reversePayment($actor['session_id'], $student['id'], $cancelledPayment['id'], 'Charge cancellation', (string) Str::uuid7());
            $finance->cancelCharge($actor['session_id'], $student['id'], $cancelledCharge['id'], 'Cancelled in office', (string) Str::uuid7());

            DB::table('organization_expenses')->insert([
                'id' => (string) Str::uuid7(),
                'organization_id' => $actor['organization_id'],
                'category' => 'fuel',
                'description' => 'Paliwo styczeń',
                'amount_minor' => 12000,
                'currency' => 'PLN',
                'incurred_on' => '2027-01-05',
                'created_by_user_id' => $actor['user_id'],
                'created_at' => now(),
            ]);
            DB::table('organization_expenses')->insert([
                'id' => (string) Str::uuid7(),
                'organization_id' => $actor['organization_id'],
                'category' => 'vehicle_service',
                'description' => 'Anulowany serwis',
                'amount_minor' => 9000,
                'currency' => 'PLN',
                'incurred_on' => '2027-01-06',
                'created_by_user_id' => $actor['user_id'],
                'created_at' => now(),
                'cancelled_at' => now(),
                'cancelled_by_user_id' => $actor['user_id'],
                'cancellation_reason' => 'Błędny wpis',
            ]);

            DB::table('organization_expenses')->insert([
                'id' => (string) Str::uuid7(),
                'organization_id' => $actor['organization_id'],
                'category' => 'rent',
                'description' => 'Czynsz marzec',
                'amount_minor' => 5000,
                'currency' => 'PLN',
                'incurred_on' => '2027-03-01',
                'created_by_user_id' => $actor['user_id'],
                'created_at' => now(),
            ]);

            $report = app(OrganizationFinancialReportService::class)->report(
                $actor['session_id'], '2027-01-01', '2027-03-31',
            );

            $this->assertSame(37000, $report['received']['amount_minor']);
            $this->assertSame(17000, $report['expenses']['amount_minor']);
            $this->assertSame(20000, $report['net_cash_flow']['amount_minor']);
            $this->assertSame('Europe/Warsaw', $report['period']['timezone']);
            $this->assertCount(3, $report['monthly']);
            $this->assertSame(['2027-01', '2027-02', '2027-03'], array_column($report['monthly'], 'month'));
            $this->assertSame(30000, $report['monthly'][0]['received_minor']);
            $this->assertSame(12000, $report['monthly'][0]['expenses_minor']);
            $this->assertSame([
                'month' => '2027-02',
                'received_minor' => 0,
                'expenses_minor' => 0,
                'net_cash_flow_minor' => 0,
            ], $report['monthly'][1]);
            $this->assertSame(7000, $report['monthly'][2]['received_minor']);
            $this->assertSame(5000, $report['monthly'][2]['expenses_minor']);
            $this->assertSame([
                ['category' => 'fuel', 'amount_minor' => 12000, 'entries' => 1],
                ['category' => 'rent', 'amount_minor' => 5000, 'entries' => 1],
            ], $report['expenses_by_category']);
            $this->assertStringContainsString('not accounting profit', $report['definitions']['net_cash_flow']);
        } finally {
            DB::rollBack();
        }
    }

    public function test_report_groups_receipts_in_the_active_organization_timezone(): void
    {
        DB::beginTransaction();
        try {
            $plan = app(Stage5OrganizationExpensesMigrationPlan::class);
            $plan->validate();
            foreach (['preflight', 'expand', 'validate'] as $phase) {
                $this->assertSame(0, Artisan::call('migration:stage5:organization-expenses:controlled', [
                    '--plan' => $plan->identity(),
                    '--execution' => $plan->executionIdentity(),
                    '--phase' => $phase,
                    '--force' => true,
                ]), Artisan::output());
            }

            $actor = FoundationSchema::actor();
            DB::table('organizations')->where('id', $actor['organization_id'])
                ->update(['timezone' => 'America/Los_Angeles']);
            foreach ([
                'students.view', 'students.create', 'student_finance.view',
                'student_finance.create_charge', 'student_finance.record_payment',
                'organization_expenses.view',
            ] as $permission) {
                FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
            }

            $student = app(StudentService::class)->create($actor['session_id'], [
                'first_name' => 'Lena',
                'last_name' => 'Timezone',
                'pesel' => '02070803628',
                'no_pesel' => false,
            ], (string) Str::uuid7());
            $finance = app(StudentFinanceService::class);
            $charge = $finance->createCharge($actor['session_id'], $student['id'], [
                'title' => 'Timezone report',
                'amount' => ['amount_minor' => 10000, 'currency' => 'PLN'],
            ], (string) Str::uuid7());

            foreach ([
                ['amount_minor' => 1000, 'paid_at' => '2027-01-01T00:30:00Z'],
                ['amount_minor' => 2000, 'paid_at' => '2027-01-01T08:30:00Z'],
            ] as $payment) {
                $finance->recordPayment($actor['session_id'], $student['id'], [
                    'charge_id' => $charge['id'],
                    'amount' => ['amount_minor' => $payment['amount_minor'], 'currency' => 'PLN'],
                    'paid_at' => $payment['paid_at'],
                ], (string) Str::uuid7());
            }

            $report = app(OrganizationFinancialReportService::class)->report(
                $actor['session_id'], '2027-01-01', '2027-01-31',
            );

            $this->assertSame('America/Los_Angeles', $report['period']['timezone']);
            $this->assertSame(2000, $report['received']['amount_minor']);
            $this->assertSame(2000, $report['monthly'][0]['received_minor']);
        } finally {
            DB::rollBack();
        }
    }

    public function test_report_requires_both_organization_scoped_view_permissions(): void
    {
        DB::beginTransaction();
        try {
            $actor = FoundationSchema::actor();
            FoundationSchema::grant($actor['membership_id'], 'student_finance.view', ['organization']);
            try {
                app(OrganizationFinancialReportService::class)->report(
                    $actor['session_id'], '2027-01-01', '2027-01-31',
                );
                $this->fail('Financial reporting must require organization expense visibility too.');
            } catch (AuthorizationException) {
                $this->assertTrue(true);
            }
        } finally {
            DB::rollBack();
        }
    }
}
