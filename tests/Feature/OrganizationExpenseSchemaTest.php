<?php

namespace Tests\Feature;

use App\Support\Migrations\Stage5OrganizationExpensesMigrationPlan;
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
