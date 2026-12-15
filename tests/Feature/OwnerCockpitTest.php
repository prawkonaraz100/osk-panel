<?php

namespace Tests\Feature;

use App\Modules\OwnerCockpit\OwnerCockpitService;
use App\Modules\SalesCrm\SalesLeadService;
use App\Modules\ResourcesCore\StaffService;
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
            self::assertNull($report['capacity']);
            self::assertNull($report['training_outcomes']);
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

    public function test_a22_2_capacity_is_default_deny_clipped_and_excludes_cancelled_slots(): void
    {
        $actor = FoundationSchema::actor();
        FoundationSchema::grant($actor['membership_id'], 'staff.create', ['organization']);
        FoundationSchema::grant($actor['membership_id'], 'owner_cockpit.capacity.view', ['organization']);
        DB::table('organizations')->where('id', $actor['organization_id'])->update(['timezone' => 'Europe/Warsaw']);
        $instructor = app(StaffService::class)->create($actor['session_id'], [
            'email' => 'cockpit.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
            'first_name' => 'Jan', 'last_name' => 'Grafik', 'staff_type_codes' => ['Instructor'],
            'category_ids' => [], 'location_ids' => [],
        ], (string) Str::uuid7());
        $now = CarbonImmutable::parse('2027-03-28T20:00:00Z');
        foreach ([
            ['starts_at' => '2027-03-28T21:30:00Z', 'ends_at' => '2027-03-28T22:30:00Z', 'status' => 'booked'],
            ['starts_at' => '2027-03-28T21:00:00Z', 'ends_at' => '2027-03-28T22:00:00Z', 'status' => 'available'],
            ['starts_at' => '2027-03-28T20:00:00Z', 'ends_at' => '2027-03-28T21:30:00Z', 'status' => 'cancelled'],
        ] as $slot) {
            DB::table('availability_slots')->insert([
                'id' => (string) Str::uuid7(), 'organization_id' => $actor['organization_id'],
                'instructor_id' => $instructor['id'], 'vehicle_id' => null, 'location_id' => null,
                ...$slot, 'booked_student_id' => null, 'booked_at' => null, 'training_session_id' => null,
                'version' => 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $foreign = FoundationSchema::actor();
        FoundationSchema::grant($foreign['membership_id'], 'staff.create', ['organization']);
        $foreignInstructor = app(StaffService::class)->create($foreign['session_id'], [
            'email' => 'foreign.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
            'first_name' => 'Obcy', 'last_name' => 'Instruktor', 'staff_type_codes' => ['Instructor'],
            'category_ids' => [], 'location_ids' => [],
        ], (string) Str::uuid7());
        DB::table('availability_slots')->insert([
            'id' => (string) Str::uuid7(), 'organization_id' => $foreign['organization_id'],
            'instructor_id' => $foreignInstructor['id'], 'vehicle_id' => null, 'location_id' => null,
            'starts_at' => '2027-03-28T21:00:00Z', 'ends_at' => '2027-03-28T22:00:00Z', 'status' => 'booked',
            'booked_student_id' => null, 'booked_at' => null, 'training_session_id' => null,
            'version' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $report = app(OwnerCockpitService::class)->report($actor['session_id'], '2027-03-28', '2027-03-28');
        self::assertTrue($report['capacity']['current']['available']);
        self::assertSame(30, $report['capacity']['current']['instructor_slots']['numerator_minutes']);
        self::assertSame(90, $report['capacity']['current']['instructor_slots']['denominator_minutes']);
        self::assertSame(33.33, $report['capacity']['current']['instructor_slots']['occupancy_percent']);
        self::assertNull($report['capacity']['current']['vehicle_slots']['occupancy_percent']);
        self::assertSame('no_comparison_basis', $report['capacity']['current']['vehicle_slots']['state']);
        self::assertNull($report['training_outcomes']);
        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/owner-cockpit?from=2027-03-28&to=2027-03-28&domain=capacity')
            ->assertOk()->assertJsonPath('capacity.current.instructor_slots.occupancy_percent', 33.33)
            ->assertJsonPath('training_outcomes', null)->assertJsonPath('sales', null)->assertJsonPath('finance', null);
        $capacityOnly = app(OwnerCockpitService::class)->report($actor['session_id'], '2027-03-28', '2027-03-28', 'capacity');
        self::assertTrue($capacityOnly['capacity']['current']['available']);
        self::assertNull($capacityOnly['sales']);
        self::assertNull($capacityOnly['finance']);
        self::assertNull($capacityOnly['training_outcomes']);

        FoundationSchema::grant($actor['membership_id'], 'owner_cockpit.training_outcomes.view', ['organization']);
        $withOutcomes = app(OwnerCockpitService::class)->report($actor['session_id'], '2027-03-28', '2027-03-28');
        self::assertTrue($withOutcomes['training_outcomes']['current']['available']);
        self::assertSame([], $withOutcomes['training_outcomes']['current']['first_attempts']);
        self::assertSame('no_comparison_basis', $withOutcomes['training_outcomes']['current']['first_attempts_state']);
        self::assertSame([], $withOutcomes['training_outcomes']['current']['all_valid_attempts']);
        self::assertSame('no_comparison_basis', $withOutcomes['training_outcomes']['current']['all_valid_attempts_state']);
        self::assertSame(0, $withOutcomes['training_outcomes']['current']['excluded_evidence_count']);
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
