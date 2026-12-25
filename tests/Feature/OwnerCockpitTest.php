<?php

namespace Tests\Feature;

use App\Modules\OrganizationExpenses\OrganizationExpenseService;
use App\Modules\OwnerCockpit\OwnerCockpitService;
use App\Modules\ResourcesCore\StaffService;
use App\Modules\SalesCrm\SalesLeadService;
use App\Modules\StudentFinance\StudentFinanceService;
use App\Modules\StudentsCourses\CourseEnrollmentService;
use App\Modules\StudentsCourses\StudentService;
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
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach (['sales_leads.view', 'sales_lead_tasks.view', 'sales_leads.create', 'sales_leads.transition'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        DB::table('organizations')->where('id', $actor['organization_id'])->update(['timezone' => 'Europe/Warsaw']);
        Carbon::setTestNow('2027-03-28T08:00:00Z');
        CarbonImmutable::setTestNow('2027-03-28T08:00:00Z');
        try {
            $leadService = app(SalesLeadService::class);
            $lead = $leadService->create($actor['session_id'], [
                'first_name' => 'Alicja', 'last_name' => 'Kohorta', 'phone' => '500600701',
            ], (string) Str::uuid7());
            $leadService->transition($actor['session_id'], $lead['id'], 'contacted', null, (string) Str::uuid7(), '"v1"');
            $leadService->transition($actor['session_id'], $lead['id'], 'qualified', null, (string) Str::uuid7(), '"v2"');

            $foreign = FoundationSchema::actorWithSalesCrm();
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
        $actor = FoundationSchema::actorWithSalesCrm();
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

        $foreign = FoundationSchema::actorWithSalesCrm();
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

    public function test_a22_3_receivables_are_historically_reconstructed_and_independently_default_deny(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach ([
            'students.view', 'students.create',
            'student_finance.create_charge', 'student_finance.cancel_charge',
            'student_finance.record_payment', 'student_finance.reverse_payment',
            'owner_cockpit.receivables.view',
        ] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        DB::table('organizations')->where('id', $actor['organization_id'])->update(['timezone' => 'Europe/Warsaw']);
        Carbon::setTestNow('2027-03-28T10:00:00Z');
        CarbonImmutable::setTestNow('2027-03-28T10:00:00Z');
        try {
            $student = app(StudentService::class)->create($actor['session_id'], [
                'first_name' => 'Alicja', 'last_name' => 'Należności',
                'pesel' => '02070803628', 'no_pesel' => false,
            ], (string) Str::uuid7());
            $finance = app(StudentFinanceService::class);
            $create = static fn (?string $due, int $amount = 1000): array => $finance->createCharge(
                $actor['session_id'], $student['id'], [
                    'title' => 'Syntetyczna należność',
                    'amount' => ['amount_minor' => $amount, 'currency' => 'PLN'],
                    'due_at' => $due,
                ], (string) Str::uuid7(),
            );

            $notDue = $create('2027-03-29');
            $dueToday = $create('2027-03-28');
            $oneDay = $create('2027-03-27', 10000);
            $thirtyDays = $create('2027-02-26');
            $thirtyOneDays = $create('2027-02-25');
            $sixtyDays = $create('2027-01-27');
            $sixtyOneDays = $create('2027-01-26');
            $ninetyDays = $create('2026-12-28');
            $ninetyOneDays = $create('2026-12-27');
            $noDueDate = $create(null);
            $cancelled = $create('2027-03-27');
            $finance->cancelCharge($actor['session_id'], $student['id'], $cancelled['id'], 'Syntetyczna korekta', (string) Str::uuid7());

            Carbon::setTestNow('2027-03-28T10:00:00Z');
            CarbonImmutable::setTestNow('2027-03-28T10:00:00Z');
            $paymentBeforeCutoff = $finance->recordPayment($actor['session_id'], $student['id'], [
                'charge_id' => $oneDay['id'],
                'amount' => ['amount_minor' => 3000, 'currency' => 'PLN'],
                'paid_at' => '2027-03-28T09:00:00Z',
            ], (string) Str::uuid7());
            $reversedBeforeCutoff = $finance->recordPayment($actor['session_id'], $student['id'], [
                'charge_id' => $thirtyDays['id'],
                'amount' => ['amount_minor' => 500, 'currency' => 'PLN'],
                'paid_at' => '2027-03-27T09:00:00Z',
            ], (string) Str::uuid7());
            $finance->reversePayment($actor['session_id'], $student['id'], $reversedBeforeCutoff['id'], 'Odwrócenie przed końcem raportu', (string) Str::uuid7());
            Carbon::setTestNow('2027-03-29T10:00:00Z');
            CarbonImmutable::setTestNow('2027-03-29T10:00:00Z');
            $finance->reversePayment($actor['session_id'], $student['id'], $paymentBeforeCutoff['id'], 'Odwrócenie po dacie raportu', (string) Str::uuid7());
            $finance->cancelCharge($actor['session_id'], $student['id'], $dueToday['id'], 'Anulowanie po dacie raportu', (string) Str::uuid7());

            $foreign = FoundationSchema::actorWithSalesCrm();
            foreach (['students.view', 'students.create', 'student_finance.create_charge'] as $permission) {
                FoundationSchema::grant($foreign['membership_id'], $permission, ['organization']);
            }
            $foreignStudent = app(StudentService::class)->create($foreign['session_id'], [
                'first_name' => 'Obcy', 'last_name' => 'Tenant',
                'pesel' => '03070803629', 'no_pesel' => false,
            ], (string) Str::uuid7());
            app(StudentFinanceService::class)->createCharge($foreign['session_id'], $foreignStudent['id'], [
                'title' => 'Obca należność',
                'amount' => ['amount_minor' => 990000, 'currency' => 'PLN'],
                'due_at' => '2027-03-01',
            ], (string) Str::uuid7());

            $report = app(OwnerCockpitService::class)->report($actor['session_id'], '2027-03-28', '2027-03-28');
            self::assertTrue($report['receivables']['current']['available']);
            $snapshot = $report['receivables']['current'];
            self::assertSame('2027-03-28', $snapshot['snapshot_date']);
            self::assertSame(1000, $snapshot['buckets']['not_due']['amount_minor']);
            self::assertSame(1, $snapshot['buckets']['not_due']['charges']);
            self::assertSame(1000, $snapshot['buckets']['due_today']['amount_minor']);
            self::assertSame(8000, $snapshot['buckets']['overdue_1_30']['amount_minor']);
            self::assertSame(2, $snapshot['buckets']['overdue_1_30']['charges']);
            self::assertSame(2000, $snapshot['buckets']['overdue_31_60']['amount_minor']);
            self::assertSame(2000, $snapshot['buckets']['overdue_61_90']['amount_minor']);
            self::assertSame(1000, $snapshot['buckets']['overdue_over_90']['amount_minor']);
            self::assertSame(1000, $snapshot['buckets']['no_due_date']['amount_minor']);
            self::assertSame(16000, $snapshot['total_open_minor']);
            self::assertSame(10, $snapshot['total_open_charges']);
            self::assertSame(13000, $snapshot['overdue_minor']);
            self::assertArrayNotHasKey('student_id', $snapshot);
            self::assertArrayNotHasKey('charge_id', $snapshot);
            self::assertNull($report['sales']);
            self::assertNull($report['finance']);
            self::assertNull($report['capacity']);
            self::assertNull($report['training_outcomes']);

            $this->withSession(['auth_session_id' => $actor['session_id']])
                ->getJson('/api/v1/owner-cockpit?from=2027-03-28&to=2027-03-28&domain=receivables')
                ->assertOk()
                ->assertJsonPath('receivables.current.total_open_minor', 16000)
                ->assertJsonPath('sales', null)
                ->assertJsonPath('finance', null)
                ->assertJsonPath('capacity', null)
                ->assertJsonPath('training_outcomes', null);

            DB::table('membership_permissions')->where('membership_id', $actor['membership_id'])
                ->where('permission_code', 'owner_cockpit.receivables.view')->update(['granted' => false]);
            self::assertNull(app(OwnerCockpitService::class)->report($actor['session_id'], '2027-03-28', '2027-03-28')['receivables']);
        } finally {
            Carbon::setTestNow();
            CarbonImmutable::setTestNow();
        }
    }

    public function test_default_period_is_derived_from_the_organization_timezone(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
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

    public function test_a23_2_formal_document_freshness_is_aggregate_only_default_deny_and_read_only(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        DB::table('organizations')->where('id', $actor['organization_id'])->update(['timezone' => 'Europe/Warsaw']);

        self::assertNull(app(OwnerCockpitService::class)->report($actor['session_id'], '2027-03-28', '2027-03-28')['formal_document_freshness']);

        foreach (['students.create', 'courses.create', 'staff.create', 'formal_documents.view'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }

        $student = app(StudentService::class)->create($actor['session_id'], [
            'first_name' => 'Alicja',
            'last_name' => 'Dokumenty',
            'pesel' => '02070803628',
            'no_pesel' => false,
        ], (string) Str::uuid7());
        $instructor = app(StaffService::class)->create($actor['session_id'], [
            'email' => 'a23-2.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
            'first_name' => 'Jan',
            'last_name' => 'Instruktor',
            'staff_type_codes' => ['Instructor'],
            'category_ids' => [],
            'location_ids' => [],
        ], (string) Str::uuid7());
        app(CourseEnrollmentService::class)->create($actor['session_id'], $student['id'], [
            'training_type' => 'basic',
            'driving_category_code' => 'B',
            'started_at' => '2027-03-01',
            'lead_instructor_id' => $instructor['id'],
            'pkk_number' => 'SYNTHETIC-A23-2',
        ], (string) Str::uuid7());

        $eventsBefore = DB::table('formal_training_document_events')->count();
        $documentsBefore = DB::table('formal_training_documents')->count();
        $report = app(OwnerCockpitService::class)->report($actor['session_id'], '2027-03-28', '2027-03-28');
        $freshness = $report['formal_document_freshness'];

        self::assertTrue($freshness['available']);
        self::assertSame(1, $freshness['population_count']);
        self::assertTrue($freshness['counts_are_non_additive']);
        self::assertSame(1, $freshness['document_types']['training_record_card']['missing']);
        self::assertSame(1, $freshness['document_types']['theory_delivery_journal']['missing']);
        self::assertSame(1, $freshness['courses_requiring_regeneration']);
        self::assertSame(0, $freshness['courses_both_fresh']);
        self::assertSame(0, $freshness['courses_freshness_unavailable']);
        self::assertArrayNotHasKey('student_id', $freshness);
        self::assertArrayNotHasKey('course_enrollment_id', $freshness);
        self::assertArrayNotHasKey('document_id', $freshness);
        self::assertSame($eventsBefore, DB::table('formal_training_document_events')->count());
        self::assertSame($documentsBefore, DB::table('formal_training_documents')->count());

        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/owner-cockpit?from=2027-03-28&to=2027-03-28&domain=formal_document_freshness')
            ->assertOk()
            ->assertJsonPath('formal_document_freshness.population_count', 1)
            ->assertJsonPath('sales', null)
            ->assertJsonPath('finance', null)
            ->assertJsonPath('capacity', null)
            ->assertJsonPath('training_outcomes', null)
            ->assertJsonPath('receivables', null);

        DB::table('membership_permissions')
            ->where('membership_id', $actor['membership_id'])
            ->where('permission_code', 'formal_documents.view')
            ->update(['granted' => false]);
        self::assertNull(app(OwnerCockpitService::class)->report($actor['session_id'], '2027-03-28', '2027-03-28')['formal_document_freshness']);
    }

    public function test_a22_4_course_costs_are_separately_reported_without_allocating_shared_expenses(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach ([
            'students.create',
            'staff.create',
            'courses.create',
            'organization_expenses.manage',
            'owner_cockpit.course_costs.view',
        ] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }

        DB::table('organizations')
            ->where('id', $actor['organization_id'])
            ->update(['timezone' => 'Europe/Warsaw']);

        $student = app(StudentService::class)->create($actor['session_id'], [
            'first_name' => 'Alicja',
            'last_name' => 'Koszty',
            'pesel' => '02070803628',
            'no_pesel' => false,
        ], (string) Str::uuid7());
        $instructor = app(StaffService::class)->create($actor['session_id'], [
            'email' => 'a22-4.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
            'first_name' => 'Jan',
            'last_name' => 'Instruktor',
            'staff_type_codes' => ['Instructor'],
            'category_ids' => [],
            'location_ids' => [],
        ], (string) Str::uuid7());
        $course = app(CourseEnrollmentService::class)->create($actor['session_id'], $student['id'], [
            'training_type' => 'basic',
            'driving_category_code' => 'B',
            'started_at' => '2027-03-01',
            'lead_instructor_id' => $instructor['id'],
            'pkk_number' => 'SYNTHETIC-A22-4',
        ], (string) Str::uuid7());

        $expenses = app(OrganizationExpenseService::class);
        $expenses->create($actor['session_id'], [
            'category' => 'fuel',
            'description' => 'Bezpośredni koszt kursu',
            'amount_minor' => 2500,
            'incurred_on' => '2027-03-28',
            'course_enrollment_id' => $course['id'],
        ], (string) Str::uuid7());
        $expenses->create($actor['session_id'], [
            'category' => 'rent',
            'description' => 'Koszt wspólny',
            'amount_minor' => 3000,
            'incurred_on' => '2027-03-28',
            'course_enrollment_id' => null,
        ], (string) Str::uuid7());
        $cancelled = $expenses->create($actor['session_id'], [
            'category' => 'fuel',
            'description' => 'Anulowany koszt',
            'amount_minor' => 9000,
            'incurred_on' => '2027-03-28',
            'course_enrollment_id' => $course['id'],
        ], (string) Str::uuid7());
        $expenses->cancel($actor['session_id'], $cancelled['id'], 'Błędny wpis', (string) Str::uuid7());

        $report = app(OwnerCockpitService::class)->report($actor['session_id'], '2027-03-28', '2027-03-28');
        self::assertTrue($report['course_costs']['available']);
        self::assertSame(2500, $report['course_costs']['current']['direct']['amount_minor']);
        self::assertSame(3000, $report['course_costs']['current']['shared_unallocated']['amount_minor']);
        self::assertArrayNotHasKey('course_enrollment_id', $report['course_costs']['current']);
        self::assertArrayNotHasKey('student_id', $report['course_costs']['current']);

        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/owner-cockpit?from=2027-03-28&to=2027-03-28&domain=course_costs')
            ->assertOk()
            ->assertJsonPath('course_costs.current.direct.amount_minor', 2500)
            ->assertJsonPath('sales', null)
            ->assertJsonPath('finance', null);

        DB::table('membership_permissions')
            ->where('membership_id', $actor['membership_id'])
            ->where('permission_code', 'owner_cockpit.course_costs.view')
            ->update(['granted' => false]);

        self::assertNull(app(OwnerCockpitService::class)->report($actor['session_id'], '2027-03-28', '2027-03-28')['course_costs']);
    }
}
