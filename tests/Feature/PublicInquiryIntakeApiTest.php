<?php

namespace Tests\Feature;

use App\Support\Migrations\Stage5PublicInquiriesMigrationPlan;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class PublicInquiryIntakeApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FoundationSchema::reset();
    }

    public function test_public_intake_has_an_independent_default_deny_gate_and_submission_never_creates_a_lead(): void
    {
        $actor = FoundationSchema::actor();
        $url = '/api/v1/organization/settings/public-inquiries';
        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson($url)->assertOk()->assertJsonPath('enabled', false)->assertJsonPath('token_configured', false);

        $this->postJson('/api/v1/public/inquiries', $this->payload(), [
            'Idempotency-Key' => (string) Str::uuid7(),
            'X-Public-Inquiry-Token' => Str::random(48),
        ])->assertNotFound();

        $enabled = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->putJson($url, ['enabled' => true])->assertOk()->json();
        $this->assertTrue($enabled['enabled']);
        $this->assertTrue($enabled['token_configured']);
        $this->assertIsString($enabled['public_token']);
        $this->assertSame(48, strlen($enabled['public_token']));
        $this->assertDatabaseHas('public_inquiry_access', [
            'organization_id' => $actor['organization_id'],
            'enabled' => true,
            'token_hash' => hash('sha256', $enabled['public_token']),
        ]);

        $key = (string) Str::uuid7();
        $headers = [
            'Idempotency-Key' => $key,
            'X-Public-Inquiry-Token' => $enabled['public_token'],
        ];
        $first = $this->postJson('/api/v1/public/inquiries', $this->payload(), $headers)
            ->assertStatus(202)->assertJsonPath('data.status', 'pending')->json('data');
        $this->assertSame($first['id'], $this->postJson('/api/v1/public/inquiries', $this->payload(), $headers)
            ->assertStatus(202)->json('data.id'));

        $this->postJson('/api/v1/public/inquiries', $this->payload(['message' => 'Zmieniona treść']), $headers)
            ->assertStatus(409);
        $this->postJson('/api/v1/public/inquiries', $this->payload(['consent' => false]), [
            'Idempotency-Key' => (string) Str::uuid7(),
            'X-Public-Inquiry-Token' => $enabled['public_token'],
        ])->assertStatus(422);

        $this->assertSame(1, DB::table('public_inquiries')->where('organization_id', $actor['organization_id'])->count());
        $this->assertSame(0, DB::table('sales_leads')->where('organization_id', $actor['organization_id'])->count());
        $this->assertSame(['submitted'], DB::table('public_inquiry_events')->where('public_inquiry_id', $first['id'])->pluck('event_type')->all());

        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/public-inquiries')->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $first['id']);
        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->postJson('/api/v1/public-inquiries/'.$first['id'].'/approve')->assertForbidden();

        $disabled = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->putJson($url, ['enabled' => false])->assertOk()->json();
        $this->assertFalse($disabled['enabled']);
        $this->postJson('/api/v1/public/inquiries', $this->payload(), [
            'Idempotency-Key' => (string) Str::uuid7(),
            'X-Public-Inquiry-Token' => $enabled['public_token'],
        ])->assertNotFound();
    }

    public function test_staff_acceptance_is_explicit_idempotent_and_requires_the_independent_sales_crm_gate(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        FoundationSchema::grant($actor['membership_id'], 'sales_leads.create', ['organization']);
        $settingsUrl = '/api/v1/organization/settings/public-inquiries';
        $settings = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->putJson($settingsUrl, ['enabled' => true])->assertOk()->json();
        $submission = $this->postJson('/api/v1/public/inquiries', $this->payload(), [
            'Idempotency-Key' => (string) Str::uuid7(),
            'X-Public-Inquiry-Token' => $settings['public_token'],
        ])->assertStatus(202)->json('data');

        $url = '/api/v1/public-inquiries/'.$submission['id'].'/approve';
        $accepted = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->postJson($url)->assertOk()->assertJsonPath('status', 'accepted')->json();
        $this->assertNotEmpty($accepted['lead_id']);
        $this->assertDatabaseHas('sales_leads', [
            'id' => $accepted['lead_id'],
            'organization_id' => $actor['organization_id'],
            'source_code' => 'public_inquiry',
        ]);
        $again = $this->withSession(['auth_session_id' => $actor['session_id']])->postJson($url)->assertOk()->json();
        $this->assertSame($accepted['lead_id'], $again['lead_id']);
        $this->assertSame(1, DB::table('sales_leads')->where('organization_id', $actor['organization_id'])->count());
        $this->assertSame(['submitted', 'accepted'], DB::table('public_inquiry_events')
            ->where('public_inquiry_id', $submission['id'])->orderBy('occurred_at')->pluck('event_type')->all());
    }

    public function test_rejection_is_audited_and_never_creates_a_lead_and_queue_is_tenant_scoped(): void
    {
        $actor = FoundationSchema::actor();
        $settings = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->putJson('/api/v1/organization/settings/public-inquiries', ['enabled' => true])->assertOk()->json();
        $submission = $this->postJson('/api/v1/public/inquiries', $this->payload(), [
            'Idempotency-Key' => (string) Str::uuid7(),
            'X-Public-Inquiry-Token' => $settings['public_token'],
        ])->assertStatus(202)->json('data');

        $other = FoundationSchema::actor();
        $foreignQueue = $this->withSession(['auth_session_id' => $other['session_id']])
            ->getJson('/api/v1/public-inquiries')->assertOk();
        $foreignQueue->assertJsonPath('meta.total', 0);
        $this->withSession(['auth_session_id' => $other['session_id']])
            ->postJson('/api/v1/public-inquiries/'.$submission['id'].'/reject', ['reason' => 'Nie dotyczy'])->assertNotFound();

        $url = '/api/v1/public-inquiries/'.$submission['id'].'/reject';
        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->postJson($url, ['reason' => 'Brak wymaganej kategorii'])->assertOk()->assertJsonPath('status', 'rejected');
        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->postJson($url, ['reason' => 'Inny powód'])->assertOk()->assertJsonPath('status', 'rejected');
        $this->assertSame(0, DB::table('sales_leads')->where('organization_id', $actor['organization_id'])->count());
        $this->assertSame(['submitted', 'rejected'], DB::table('public_inquiry_events')
            ->where('public_inquiry_id', $submission['id'])->orderBy('occurred_at')->pluck('event_type')->all());

        $this->expectException(QueryException::class);
        DB::table('public_inquiry_events')->where('public_inquiry_id', $submission['id'])->delete();
    }

    public function test_public_inquiry_migration_plan_is_separate_and_has_three_controlled_phases(): void
    {
        $plan = app(Stage5PublicInquiriesMigrationPlan::class);
        $plan->validate();
        $this->assertSame(1, $plan->nodeCount());
        $this->assertSame(1, $plan->implementedNodeCount());
        $this->assertSame(3, $plan->implementedStepCount());
        $this->assertSame(['preflight', 'expand', 'validate'], array_map(
            static fn (string $phase): string => $plan->phaseSteps($phase)[0]['phase'],
            ['preflight', 'expand', 'validate'],
        ));
    }

    /** @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_replace([
            'first_name' => 'Anna',
            'last_name' => 'Kowalska',
            'phone' => '500 111 222',
            'email' => 'anna@example.test',
            'message' => 'Proszę o informację o kursie kategorii B.',
            'consent' => true,
        ], $overrides);
    }
}
