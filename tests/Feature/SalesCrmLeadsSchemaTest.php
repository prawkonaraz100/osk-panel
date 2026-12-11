<?php

namespace Tests\Feature;

use App\Support\Migrations\Stage5SalesCrmLeadsMigrationPlan;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class SalesCrmLeadsSchemaTest extends TestCase
{
    public function test_controlled_schema_enforces_tenant_boundaries_and_append_only_evidence(): void
    {
        FoundationSchema::reset();
        $plan = app(Stage5SalesCrmLeadsMigrationPlan::class);
        $plan->validate();

        $this->assertSame(1, $plan->implementedNodeCount());
        $this->assertSame(3, $plan->implementedStepCount());
        $this->assertSame(0, Artisan::call('migration:stage5:sales-crm:plan:validate'));
        $this->assertStringContainsString('CORE_V1_STAGE5_SALES_CRM_LEADS_PLAN=PASS', Artisan::output());

        foreach (['preflight', 'expand', 'validate'] as $phase) {
            $this->assertSame(0, Artisan::call('migration:stage5:sales-crm:controlled', [
                '--plan' => $plan->identity(),
                '--execution' => $plan->executionIdentity(),
                '--phase' => $phase,
                '--force' => true,
            ]), Artisan::output());
        }

        foreach (['sales_leads', 'sales_lead_tasks', 'sales_lead_contact_consents', 'sales_lead_lifecycle_events'] as $table) {
            $this->assertTrue(DB::getSchemaBuilder()->hasTable($table));
        }
        $this->assertDatabaseHas('migrations', ['migration' => '2026_12_11_000030_validate_sales_crm_leads']);

        $owner = FoundationSchema::actor();
        $other = FoundationSchema::actor();
        $leadId = (string) Str::uuid7();
        $now = now();

        $lead = [
            'id' => $leadId,
            'organization_id' => $owner['organization_id'],
            'first_name' => 'Anna',
            'last_name' => 'Testowa',
            'phone_display' => '+48 500 100 200',
            'phone_normalized' => '+48500100200',
            'status' => 'new',
            'created_by_membership_id' => $owner['membership_id'],
            'version' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        DB::table('sales_leads')->insert($lead);

        $this->rejectConstraint(fn () => DB::table('sales_leads')->insert([
            ...$lead,
            'id' => (string) Str::uuid7(),
            'phone_display' => null,
            'phone_normalized' => null,
        ]), '23514');

        $this->rejectConstraint(fn () => DB::table('sales_leads')->insert([
            ...$lead,
            'id' => (string) Str::uuid7(),
            'assigned_membership_id' => $other['membership_id'],
        ]), '23503');

        $this->rejectConstraint(fn () => DB::table('sales_leads')->insert([
            ...$lead,
            'id' => (string) Str::uuid7(),
            'status' => 'enrolled',
        ]), '23514');

        DB::table('sales_lead_tasks')->insert([
            'id' => (string) Str::uuid7(),
            'organization_id' => $owner['organization_id'],
            'sales_lead_id' => $leadId,
            'title' => 'Oddzwonić w sprawie kursu',
            'due_at' => $now->addDay(),
            'status' => 'open',
            'assigned_membership_id' => $owner['membership_id'],
            'created_by_membership_id' => $owner['membership_id'],
            'version' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $consentId = (string) Str::uuid7();
        DB::table('sales_lead_contact_consents')->insert([
            'id' => $consentId,
            'organization_id' => $owner['organization_id'],
            'sales_lead_id' => $leadId,
            'purpose_code' => 'marketing',
            'channel_code' => 'email',
            'status' => 'granted',
            'wording_version' => 'v1',
            'source_code' => 'operator_ui',
            'evidence_recorded_at' => $now,
            'actor_membership_id' => $owner['membership_id'],
        ]);
        $this->rejectConstraint(fn () => DB::table('sales_lead_contact_consents')->where('id', $consentId)->update(['status' => 'revoked']), '23514');

        $eventId = (string) Str::uuid7();
        DB::table('sales_lead_lifecycle_events')->insert([
            'id' => $eventId,
            'organization_id' => $owner['organization_id'],
            'sales_lead_id' => $leadId,
            'event_type' => 'created',
            'to_status' => 'new',
            'actor_membership_id' => $owner['membership_id'],
            'request_id' => (string) Str::uuid7(),
            'occurred_at' => $now,
        ]);
        $this->rejectConstraint(fn () => DB::table('sales_lead_lifecycle_events')->where('id', $eventId)->update(['event_type' => 'edited']), '23514');
    }

    /** @param callable():mixed $operation */
    private function rejectConstraint(callable $operation, string $sqlState): void
    {
        try {
            DB::transaction($operation);
        } catch (QueryException $exception) {
            $this->assertSame($sqlState, (string) $exception->getCode());

            return;
        }

        $this->fail("Expected PostgreSQL constraint violation {$sqlState}.");
    }
}
