<?php

namespace Tests\Feature;

use App\Modules\OwnerCockpit\OwnerCockpitService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class SalesCrmOrganizationAccessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FoundationSchema::ensureMigrated();
    }

    public function test_crm_is_default_off_and_requires_explicit_audited_organization_opt_in_and_can_be_revoked(): void
    {
        $first = FoundationSchema::actor();
        FoundationSchema::grant($first['membership_id'], 'sales_leads.view', ['organization']);
        FoundationSchema::grant($first['membership_id'], 'sales_lead_tasks.view', ['organization']);
        $firstSession = ['auth_session_id' => $first['session_id']];
        $accessUrl = '/api/v1/organization/settings/sales-crm-access';

        $this->withSession($firstSession)->getJson('/api/v1/sales/leads')
            ->assertForbidden()->assertJsonPath('error.code', 'FEATURE_DISABLED');
        $this->assertNull(app(OwnerCockpitService::class)->report($first['session_id'], null, null, 'sales')['sales']);

        $this->withSession($firstSession)->getJson($accessUrl)
            ->assertOk()->assertJsonPath('enabled', false)->assertJsonPath('version', 0)->assertJsonPath('can_manage', true);

        $enableKey = (string) Str::uuid7();
        $enabled = $this->withSession($firstSession)->putJson($accessUrl, ['enabled' => true], [
            'If-Match' => '"v0"',
            'Idempotency-Key' => $enableKey,
        ])->assertOk()->assertJsonPath('enabled', true)->assertJsonPath('version', 1)->json();

        $this->withSession($firstSession)->getJson('/api/v1/sales/leads')->assertOk()->assertJsonPath('meta.total', 0);
        $this->assertNotNull(app(OwnerCockpitService::class)->report($first['session_id'], null, null, 'sales')['sales']);

        $this->withSession($firstSession)->putJson($accessUrl, ['enabled' => true], [
            'If-Match' => '"v0"',
            'Idempotency-Key' => $enableKey,
        ])->assertExactJson($enabled);

        $second = FoundationSchema::actor();
        FoundationSchema::grant($second['membership_id'], 'sales_leads.view', ['organization']);
        $this->withSession(['auth_session_id' => $second['session_id']])->getJson('/api/v1/sales/leads')
            ->assertForbidden()->assertJsonPath('error.code', 'FEATURE_DISABLED');

        $disabled = $this->withSession($firstSession)->putJson($accessUrl, ['enabled' => false], [
            'If-Match' => '"v1"',
            'Idempotency-Key' => (string) Str::uuid7(),
        ])->assertOk()->assertJsonPath('enabled', false)->assertJsonPath('version', 2)->json();

        $this->withSession($firstSession)->getJson('/api/v1/sales/leads')
            ->assertForbidden()->assertJsonPath('error.code', 'FEATURE_DISABLED');
        $this->assertNull(app(OwnerCockpitService::class)->report($first['session_id'], null, null, 'sales')['sales']);

        $feature = DB::table('organization_feature_access')
            ->where('organization_id', $first['organization_id'])
            ->where('feature_code', 'sales_crm')
            ->first();
        $this->assertNotNull($feature);
        $this->assertFalse((bool) $feature->enabled);
        $this->assertSame(2, (int) $feature->version);
        $this->assertSame(false, $disabled['enabled']);
        $this->assertSame(2, DB::table('audit_logs')
            ->where('organization_id', $first['organization_id'])
            ->where('action', 'organization.sales_crm_access_updated')
            ->count());
        $this->assertSame(2, DB::table('domain_events')
            ->where('organization_id', $first['organization_id'])
            ->where('event_type', 'organization.sales_crm_access_updated')
            ->count());
    }

    public function test_only_current_organization_settings_managers_can_change_crm_access_and_stale_versions_fail(): void
    {
        $actor = FoundationSchema::actor(false);
        $session = ['auth_session_id' => $actor['session_id']];
        $accessUrl = '/api/v1/organization/settings/sales-crm-access';

        DB::table('membership_permissions')
            ->where('membership_id', $actor['membership_id'])
            ->where('permission_code', 'organization.settings.manage')
            ->update(['granted' => false]);

        $this->withSession($session)->getJson($accessUrl)->assertForbidden();
        $this->withSession($session)->putJson($accessUrl, ['enabled' => true], [
            'If-Match' => '"v0"',
            'Idempotency-Key' => (string) Str::uuid7(),
        ])->assertForbidden();

        $manager = FoundationSchema::actor();
        $managerSession = ['auth_session_id' => $manager['session_id']];
        $this->withSession($managerSession)->getJson($accessUrl)->assertOk()->assertJsonPath('enabled', false);
        $this->withSession($managerSession)->putJson($accessUrl, ['enabled' => true], [
            'If-Match' => '"v1"',
            'Idempotency-Key' => (string) Str::uuid7(),
        ])->assertStatus(409);
        $this->assertSame(0, DB::table('organization_feature_access')
            ->where('organization_id', $manager['organization_id'])->where('feature_code', 'sales_crm')->count());
    }
}
