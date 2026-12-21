<?php

namespace Tests\Feature;

use App\Modules\OrganizationExpenses\OrganizationExpenseService;
use App\Modules\ResourcesCore\ResourceDomainException;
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
