<?php

namespace Tests\Feature;

use App\Modules\OrganizationExpenses\OrganizationExpenseService;
use App\Modules\OrganizationFinancialReports\OrganizationFinancialReportService;
use App\Modules\ResourcesCore\ResourceDomainException;
use App\Modules\ResourcesCore\StaffService;
use App\Modules\StudentsCourses\CourseEnrollmentService;
use App\Modules\StudentsCourses\StudentService;
use App\Support\Migrations\Stage5OrganizationExpensesMigrationPlan;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class OrganizationExpenseSchemaTest extends TestCase
{
    public function test_expense_constraints_and_write_once_cancellation(): void
    {
        FoundationSchema::reset();
        $actor = FoundationSchema::actor();
        DB::beginTransaction();
        try {
            $plan = app(Stage5OrganizationExpensesMigrationPlan::class);
            $plan->validate();
            $options = [
                '--plan' => $plan->identity(),
                '--execution' => $plan->executionIdentity(),
                '--force' => true,
            ];
            $command = 'migration:stage5:organization-expenses:controlled';
            $this->assertSame(1, Artisan::call($command, [...$options, '--plan' => 'invalid', '--phase' => 'preflight']));
            $this->assertFalse(Schema::hasTable('organization_expenses'));
            foreach (['preflight', 'expand', 'validate'] as $phase) {
                $this->assertSame(0, Artisan::call($command, [...$options, '--phase' => $phase]), Artisan::output());
                $this->assertDatabaseHas('migrations', ['migration' => $plan->phaseSteps($phase)[0]['migration_name']]);
            }
            $this->assertTrue(Schema::hasTable('organization_expenses'));
            $this->assertSame(0, Artisan::call($command, [...$options, '--phase' => 'expand']), Artisan::output());
            $id = (string) Str::uuid7();
            $row = [
                'id' => $id,
                'organization_id' => $actor['organization_id'],
                'category' => 'fuel',
                'description' => 'Paliwo testowe',
                'amount_minor' => 15000,
                'currency' => 'PLN',
                'incurred_on' => '2026-12-10',
                'created_by_user_id' => $actor['user_id'],
                'created_at' => now(),
            ];
            DB::table('organization_expenses')->insert($row);
            $this->reject(fn () => DB::table('organization_expenses')->insert([...$row, 'id' => (string) Str::uuid7(), 'amount_minor' => 0]));
            $this->reject(fn () => DB::table('organization_expenses')->insert([...$row, 'id' => (string) Str::uuid7(), 'currency' => 'EUR']));
            $this->reject(fn () => DB::table('organization_expenses')->insert([...$row, 'id' => (string) Str::uuid7(), 'category' => 'invalid']));
            $this->reject(fn () => DB::table('organization_expenses')->where('id', $id)->update(['amount_minor' => 1]));
            $this->reject(fn () => DB::table('organization_expenses')->where('id', $id)->delete());
            $this->reject(fn () => DB::table('organization_expenses')->where('id', $id)->update(['cancelled_at' => now()]));
            DB::table('organization_expenses')->where('id', $id)->update([
                'cancelled_at' => now(),
                'cancelled_by_user_id' => $actor['user_id'],
                'cancellation_reason' => 'Korekta',
            ]);
            $this->assertSame(15000, (int) DB::table('organization_expenses')->where('id', $id)->value('amount_minor'));
            $this->reject(fn () => DB::table('organization_expenses')->where('id', $id)->update(['cancellation_reason' => 'Zmiana']));
        } finally {
            DB::rollBack();
        }
    }

    public function test_expense_service_is_tenant_scoped_audited_and_requires_separate_permissions(): void
    {
        FoundationSchema::reset();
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
            $owner = FoundationSchema::actor();
            FoundationSchema::grant($owner['membership_id'], 'organization_expenses.view', ['organization']);
            FoundationSchema::grant($owner['membership_id'], 'organization_expenses.manage', ['organization']);
            $service = app(OrganizationExpenseService::class);
            $created = $service->create($owner['session_id'], [
                'category' => 'fuel', 'description' => 'Tankowanie pojazdu',
                'amount_minor' => 24500, 'incurred_on' => '2026-12-10',
            ], (string) Str::uuid7());
            $this->assertSame(24500, $created['amount']['amount_minor']);
            $this->assertCount(1, $service->list($owner['session_id']));
            $this->assertNull($created['course_enrollment_id']);
            try {
                $service->create($owner['session_id'], [
                    'category' => 'fuel',
                    'description' => 'Kurs z innej organizacji',
                    'amount_minor' => 1000,
                    'incurred_on' => '2026-12-10',
                    'course_enrollment_id' => (string) Str::uuid7(),
                ], (string) Str::uuid7());
                $this->fail('A course outside the active organization must not be attributable.');
            } catch (ResourceDomainException $exception) {
                $this->assertSame('VALIDATION_FAILED', $exception->machineCode);
            }

            $viewer = FoundationSchema::actor();
            FoundationSchema::grant($viewer['membership_id'], 'organization_expenses.view', ['organization']);
            try {
                $service->create($viewer['session_id'], [
                    'category' => 'fuel',
                    'description' => 'Brak uprawnienia',
                    'amount_minor' => 1000,
                    'incurred_on' => '2026-12-10',
                ], (string) Str::uuid7());
                $this->fail('Viewing expenses must not grant permission to create them.');
            } catch (AuthorizationException) {
                $this->assertCount(1, $service->list($owner['session_id']));
            }

            try {
                $service->courseOptions($viewer['session_id']);
                $this->fail('Course options require the independent courses.view permission.');
            } catch (AuthorizationException) {
                $this->assertTrue(true);
            }

            $foreign = FoundationSchema::actor();
            FoundationSchema::grant($foreign['membership_id'], 'organization_expenses.view', ['organization']);
            FoundationSchema::grant($foreign['membership_id'], 'organization_expenses.manage', ['organization']);
            $this->assertCount(0, $service->list($foreign['session_id']));
            $cancelled = $service->cancel($owner['session_id'], $created['id'], 'Błędny wpis', (string) Str::uuid7());
            $this->assertSame($created['id'], $cancelled['id']);
            $this->assertCount(0, $service->list($owner['session_id']));
            try {
                $service->cancel($foreign['session_id'], $created['id'], 'Próba obca', (string) Str::uuid7());
                $this->fail('Cross-tenant expense cancellation must fail.');
            } catch (ResourceDomainException $exception) {
                $this->assertSame('RESOURCE_NOT_FOUND', $exception->machineCode);
            }
        } finally {
            DB::rollBack();
        }
    }


    public function test_direct_course_expenses_and_shared_costs_are_separate_tenant_scoped_and_audited(): void
    {
        FoundationSchema::reset();
        $owner = FoundationSchema::actor();
        foreach ([
            'organization_expenses.view', 'organization_expenses.manage', 'student_finance.view',
            'students.create', 'courses.view', 'courses.create', 'staff.create',
        ] as $permission) {
            FoundationSchema::grant($owner['membership_id'], $permission, ['organization']);
        }

        $student = app(StudentService::class)->create($owner['session_id'], [
            'first_name' => 'Anna',
            'last_name' => 'Kursowa',
            'pesel' => '02070803628',
            'no_pesel' => false,
        ], (string) Str::uuid7());
        $instructor = app(StaffService::class)->create($owner['session_id'], [
            'email' => 'course-expense.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
            'first_name' => 'Jan',
            'last_name' => 'Instruktor',
            'staff_type_codes' => ['Instructor'],
            'category_ids' => [],
            'location_ids' => [],
        ], (string) Str::uuid7());
        $course = app(CourseEnrollmentService::class)->create($owner['session_id'], $student['id'], [
            'training_type' => 'basic',
            'driving_category_code' => 'B',
            'pkk_number' => 'PKK-'.str_replace('-', '', (string) Str::uuid7()),
            'started_at' => '2026-09-11T08:00:00+02:00',
            'declared_theory_minutes' => 0,
            'declared_practical_minutes' => 0,
            'recognized_external_theory_minutes' => 0,
            'recognized_external_practical_minutes' => 0,
            'lead_instructor_id' => $instructor['id'],
            'location_id' => null,
        ], (string) Str::uuid7());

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

            $expenses = app(OrganizationExpenseService::class);
            $direct = $expenses->create($owner['session_id'], [
                'category' => 'fuel', 'description' => 'Paliwo dla kursu',
                'amount_minor' => 10000, 'incurred_on' => '2026-12-10',
                'course_enrollment_id' => $course['id'],
            ], (string) Str::uuid7());
            $shared = $expenses->create($owner['session_id'], [
                'category' => 'rent', 'description' => 'Czynsz OSK',
                'amount_minor' => 2500, 'incurred_on' => '2026-12-10',
            ], (string) Str::uuid7());

            $this->assertSame($course['id'], $direct['course_enrollment_id']);
            $this->assertNull($shared['course_enrollment_id']);
            $this->assertSame($course['id'], $expenses->courseOptions($owner['session_id'])[0]['id']);
            $audit = DB::table('audit_logs')->where('entity_id', $direct['id'])->value('after_redacted_json');
            $this->assertStringContainsString('course_enrollment_id', (string) $audit);

            $report = app(OrganizationFinancialReportService::class)->courseExpenses(
                $owner['session_id'], $course['id'], '2026-12-01', '2026-12-31',
            );
            $this->assertSame(10000, $report['direct_expenses']['amount_minor']);
            $this->assertSame(1, $report['direct_expenses']['entries']);
            $this->assertSame(2500, $report['shared_expenses']['amount_minor']);
            $this->assertSame(1, $report['shared_expenses']['entries']);
            $this->assertSame('forbidden', $report['allocation']);
            $organizationReport = app(OrganizationFinancialReportService::class)->report(
                $owner['session_id'], '2026-12-01', '2026-12-31',
            );
            $this->assertSame(12500, $organizationReport['expenses']['amount_minor']);
            $this->assertSame(2500, $organizationReport['unassigned_expenses']['amount_minor']);
            $this->assertSame(10000, array_sum(array_column($organizationReport['expenses_by_course'], 'amount_minor')));

            $this->withSession(['auth_session_id' => $owner['session_id']])
                ->getJson('/api/v1/organization-expenses/course-options')
                ->assertOk()
                ->assertJsonPath('0.id', $course['id']);
            $this->withSession(['auth_session_id' => $owner['session_id']])
                ->getJson('/api/v1/organization/financial-report/courses/'.$course['id'].'/expenses?from=2026-12-01&to=2026-12-31')
                ->assertOk()
                ->assertJsonPath('direct_expenses.amount_minor', 10000)
                ->assertJsonPath('shared_expenses.amount_minor', 2500);

            $foreign = FoundationSchema::actor();
            foreach ([
                'organization_expenses.view', 'organization_expenses.manage', 'student_finance.view',
                'students.create', 'courses.view', 'courses.create', 'staff.create',
            ] as $permission) {
                FoundationSchema::grant($foreign['membership_id'], $permission, ['organization']);
            }
            $foreignStudent = app(StudentService::class)->create($foreign['session_id'], [
                'first_name' => 'Piotr', 'last_name' => 'Obcy', 'pesel' => '44051401458', 'no_pesel' => false,
            ], (string) Str::uuid7());
            $foreignInstructor = app(StaffService::class)->create($foreign['session_id'], [
                'email' => 'foreign-course.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
                'first_name' => 'Adam', 'last_name' => 'Instruktor', 'staff_type_codes' => ['Instructor'],
                'category_ids' => [], 'location_ids' => [],
            ], (string) Str::uuid7());
            $foreignCourse = app(CourseEnrollmentService::class)->create($foreign['session_id'], $foreignStudent['id'], [
                'training_type' => 'basic', 'driving_category_code' => 'B',
                'pkk_number' => 'PKK-'.str_replace('-', '', (string) Str::uuid7()),
                'started_at' => '2026-09-11T08:00:00+02:00', 'declared_theory_minutes' => 0,
                'declared_practical_minutes' => 0, 'recognized_external_theory_minutes' => 0,
                'recognized_external_practical_minutes' => 0, 'lead_instructor_id' => $foreignInstructor['id'], 'location_id' => null,
            ], (string) Str::uuid7());
            try {
                $expenses->create($owner['session_id'], [
                    'category' => 'fuel', 'description' => 'Obcy kurs',
                    'amount_minor' => 1000, 'incurred_on' => '2026-12-10',
                    'course_enrollment_id' => $foreignCourse['id'],
                ], (string) Str::uuid7());
                $this->fail('A foreign or unknown course must not be accepted.');
            } catch (ResourceDomainException $exception) {
                $this->assertSame('VALIDATION_FAILED', $exception->machineCode);
            }
            $this->assertSame('RESOURCE_NOT_FOUND', $this->captureNotFound(
                fn () => app(OrganizationFinancialReportService::class)->courseExpenses(
                    $foreign['session_id'], $course['id'], '2026-12-01', '2026-12-31',
                ),
            ));
        } finally {
            DB::rollBack();
        }
    }

    /** @param callable():mixed $operation */
    private function captureNotFound(callable $operation): string
    {
        try {
            $operation();
        } catch (ResourceDomainException $exception) {
            return $exception->machineCode;
        }

        $this->fail('Expected tenant-scoped course not-found response.');
    }

    /** @param callable():mixed $operation */
    private function reject(callable $operation): void
    {
        try {
            DB::transaction($operation);
        } catch (QueryException $exception) {
            $this->assertSame('23514', (string) $exception->getCode());

            return;
        }

        $this->fail('Expected database check violation.');
    }
}
