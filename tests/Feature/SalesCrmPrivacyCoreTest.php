<?php

namespace Tests\Feature;

use App\Modules\ResourcesCore\ResourceDomainException;
use App\Modules\SalesCrm\SalesLeadPrivacyService;
use App\Modules\SalesCrm\SalesLeadService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class SalesCrmPrivacyCoreTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FoundationSchema::reset();
        FoundationSchema::ensurePrivacyMigrated();
    }

    public function test_privacy_and_consent_permissions_remain_default_deny_for_existing_memberships(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        FoundationSchema::grant($actor['membership_id'], 'sales_leads.create', ['organization']);
        FoundationSchema::grant($actor['membership_id'], 'sales_leads.view', ['organization']);
        $lead = app(SalesLeadService::class)->create($actor['session_id'], [
            'first_name' => 'Anna', 'last_name' => 'BezGrantu', 'phone' => '500333221',
        ], (string) Str::uuid7());
        $privacy = app(SalesLeadPrivacyService::class);

        foreach ([
            fn () => $privacy->policy($actor['session_id']),
            fn () => $privacy->grantMarketingConsent(
                $actor['session_id'], $lead['id'], 'email', 'marketing-pl-2026-01', 'paper-form', (string) Str::uuid7(),
            ),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Privacy and marketing consent reads/writes must remain default-deny.');
            } catch (AuthorizationException $exception) {
                $this->assertSame('Permission denied.', $exception->getMessage());
            }
        }

        $this->assertSame([], $privacy->consentHistory($actor['session_id'], $lead['id'])['current']);
        $this->assertSame(0, DB::table('sales_lead_contact_consents')->where('sales_lead_id', $lead['id'])->count());
        $this->assertSame(0, DB::table('sales_crm_privacy_policies')->where('organization_id', $actor['organization_id'])->count());
    }

    public function test_retention_is_disabled_without_an_explicit_organization_policy_and_policy_is_versioned(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        FoundationSchema::grant($actor['membership_id'], 'sales_leads.privacy.manage', ['organization']);
        $service = app(SalesLeadPrivacyService::class);

        $this->assertFalse($service->policy($actor['session_id'])['enabled']);
        $this->assertNull($service->policy($actor['session_id'])['retention_months']);

        $policy = $service->updatePolicy($actor['session_id'], [
            'retention_months' => 12,
            'policy_reference' => 'OSK-PRIVACY-POLICY-2026-01',
            'effective_at' => '2026-01-01T00:00:00Z',
        ], 0, (string) Str::uuid7());

        $this->assertSame(1, $policy['policy_version']);
        $this->assertTrue($policy['enabled']);
        $this->assertSame(12, $policy['retention_months']);

        $this->expectException(ResourceDomainException::class);
        $service->updatePolicy($actor['session_id'], [
            'retention_months' => 18,
            'policy_reference' => 'OSK-PRIVACY-POLICY-2026-02',
            'effective_at' => '2026-01-01T00:00:00Z',
        ], 0, (string) Str::uuid7());
    }

    public function test_marketing_consent_is_absent_by_default_and_grant_and_withdrawal_are_append_only(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach (['sales_leads.create', 'sales_leads.view', 'sales_leads.consent.manage'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $lead = app(SalesLeadService::class)->create($actor['session_id'], [
            'first_name' => 'Anna', 'last_name' => 'Próba', 'phone' => '500333222',
        ], (string) Str::uuid7());
        $privacy = app(SalesLeadPrivacyService::class);

        $this->assertSame([], $privacy->consentHistory($actor['session_id'], $lead['id'])['current']);
        $grant = $privacy->grantMarketingConsent(
            $actor['session_id'], $lead['id'], 'email', 'marketing-pl-2026-01', 'paper-form', (string) Str::uuid7(),
        );
        $this->assertSame('granted', $grant['status']);
        $this->assertTrue($privacy->consentHistory($actor['session_id'], $lead['id'])['current']['email']['granted']);
        $grantEvidence = DB::table('sales_lead_contact_consents')->where('id', $grant['id'])->first();
        $this->assertSame('marketing', $grantEvidence->purpose_code);
        $this->assertSame('email', $grantEvidence->channel_code);
        $this->assertSame('granted', $grantEvidence->status);
        $this->assertSame('marketing-pl-2026-01', $grantEvidence->wording_version);
        $this->assertSame('paper-form', $grantEvidence->source_code);
        $this->assertSame($actor['membership_id'], $grantEvidence->actor_membership_id);
        $this->assertNotNull($grantEvidence->evidence_recorded_at);
        $this->assertNull($grantEvidence->revoked_at);

        $revoke = $privacy->revokeMarketingConsent(
            $actor['session_id'], $lead['id'], 'email', 'withdrawal-request', (string) Str::uuid7(),
        );
        $this->assertSame('revoked', $revoke['status']);
        $history = $privacy->consentHistory($actor['session_id'], $lead['id']);
        $this->assertFalse($history['current']['email']['granted']);
        $this->assertCount(2, $history['history']);
        $revokeEvidence = DB::table('sales_lead_contact_consents')->where('id', $revoke['id'])->first();
        $this->assertSame('marketing', $revokeEvidence->purpose_code);
        $this->assertSame('email', $revokeEvidence->channel_code);
        $this->assertSame('revoked', $revokeEvidence->status);
        $this->assertSame('marketing-pl-2026-01', $revokeEvidence->wording_version);
        $this->assertSame('withdrawal-request', $revokeEvidence->source_code);
        $this->assertSame($actor['membership_id'], $revokeEvidence->actor_membership_id);
        $this->assertNotNull($revokeEvidence->evidence_recorded_at);
        $this->assertNotNull($revokeEvidence->revoked_at);

        $this->expectException(QueryException::class);
        DB::table('sales_lead_contact_consents')->where('id', $grant['id'])->update(['status' => 'revoked']);
    }

    public function test_privacy_hold_projection_is_tenant_scoped_and_exposes_audited_release_history(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        $other = FoundationSchema::actorWithSalesCrm();
        foreach (['sales_leads.create', 'sales_leads.view', 'sales_leads.privacy.manage'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        FoundationSchema::grant($other['membership_id'], 'sales_leads.view', ['organization']);
        FoundationSchema::grant($other['membership_id'], 'sales_leads.privacy.manage', ['organization']);

        $lead = app(SalesLeadService::class)->create($actor['session_id'], [
            'first_name' => 'Maria', 'last_name' => 'Wstrzymanie', 'phone' => '500222111',
        ], (string) Str::uuid7());
        $privacy = app(SalesLeadPrivacyService::class);

        $this->assertSame(['active' => null, 'history' => []], $privacy->privacyHolds($actor['session_id'], $lead['id']));

        $hold = $privacy->addHold($actor['session_id'], $lead['id'], 'investigation', 'Weryfikacja dokumentów źródłowych', (string) Str::uuid7());
        $active = $privacy->privacyHolds($actor['session_id'], $lead['id']);
        $this->assertSame($hold['id'], $active['active']['id']);
        $this->assertSame('investigation', $active['active']['hold_code']);
        $this->assertSame('Weryfikacja dokumentów źródłowych', $active['active']['reason']);
        $this->assertSame(['created'], array_column($active['history'], 'event_type'));
        $this->assertArrayNotHasKey('actor_membership_id', $active['history'][0]);

        $privacy->releaseHold($actor['session_id'], $lead['id'], $hold['id'], (string) Str::uuid7());
        $released = $privacy->privacyHolds($actor['session_id'], $lead['id']);
        $this->assertNull($released['active']);
        $this->assertSame(['created', 'released'], array_column($released['history'], 'event_type'));

        try {
            $privacy->privacyHolds($other['session_id'], $lead['id']);
            $this->fail('A different organization must not read another tenant privacy hold history.');
        } catch (ResourceDomainException $exception) {
            $this->assertSame(404, $exception->httpStatus);
        }
    }

    public function test_archived_lead_register_searches_and_paginates_only_the_active_organization(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        $other = FoundationSchema::actorWithSalesCrm();
        foreach (['sales_leads.create', 'sales_leads.archive'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
            FoundationSchema::grant($other['membership_id'], $permission, ['organization']);
        }
        $leads = app(SalesLeadService::class);
        $privacy = app(SalesLeadPrivacyService::class);

        for ($index = 1; $index <= 11; $index++) {
            $lead = $leads->create($actor['session_id'], [
                'first_name' => 'Archiwum',
                'last_name' => 'Rekord '.$index,
                'email' => 'archiwum-'.$index.'@example.test',
            ], (string) Str::uuid7());
            $privacy->archive($actor['session_id'], $lead['id'], 'archive_test', (string) Str::uuid7(), '"v1"');
        }
        $foreign = $leads->create($other['session_id'], [
            'first_name' => 'Obca', 'last_name' => 'Szkoła', 'email' => 'obca@example.test',
        ], (string) Str::uuid7());
        $privacy->archive($other['session_id'], $foreign['id'], 'archive_test', (string) Str::uuid7(), '"v1"');

        $firstPage = $privacy->archivedLeads($actor['session_id'], null, 1, 10);
        $secondPage = $privacy->archivedLeads($actor['session_id'], null, 2, 10);
        $searched = $privacy->archivedLeads($actor['session_id'], 'Rekord 11', 1, 10);
        $foreignPage = $privacy->archivedLeads($other['session_id'], null, 1, 10);

        $this->assertCount(10, $firstPage['data']);
        $this->assertSame(11, $firstPage['total']);
        $this->assertSame(1, $firstPage['page']);
        $this->assertSame(2, $firstPage['last_page']);
        $this->assertCount(1, $secondPage['data']);
        $this->assertSame(2, $secondPage['page']);
        $this->assertSame(11, $secondPage['total']);
        $this->assertSame(1, $searched['total']);
        $this->assertSame('Rekord 11', $searched['data'][0]['last_name']);
        $this->assertSame(1, $foreignPage['total']);
        $this->assertSame('Obca', $foreignPage['data'][0]['first_name']);
    }

    public function test_archive_restore_and_retention_anonymization_preserve_evidence_and_never_touch_student_documents(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach ([
            'sales_leads.create', 'sales_leads.view', 'sales_leads.archive',
            'sales_leads.privacy.manage', 'sales_leads.consent.manage',
        ] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $leadService = app(SalesLeadService::class);
        $privacy = app(SalesLeadPrivacyService::class);
        $lead = $leadService->create($actor['session_id'], [
            'first_name' => 'Jan', 'last_name' => 'Testowy', 'phone' => '500444555',
        ], (string) Str::uuid7());
        $privacy->grantMarketingConsent(
            $actor['session_id'], $lead['id'], 'phone', 'marketing-pl-2026-01', 'signed-form', (string) Str::uuid7(),
        );

        $archived = $privacy->archive($actor['session_id'], $lead['id'], 'enquiry_closed', (string) Str::uuid7(), '"v1"');
        $this->assertNotNull($archived['archived_at']);
        $this->assertSame(1, DB::table('sales_lead_lifecycle_events')->where('sales_lead_id', $lead['id'])->where('event_type', 'archived')->count());

        $restored = $privacy->restore($actor['session_id'], $lead['id'], 'operator_review', (string) Str::uuid7(), '"v2"');
        $this->assertNull($restored['archived_at']);
        $this->assertSame(3, (int) DB::table('sales_leads')->where('id', $lead['id'])->value('version'));

        $privacy->archive($actor['session_id'], $lead['id'], 'retention_test', (string) Str::uuid7(), '"v3"');
        DB::table('sales_leads')->where('id', $lead['id'])->update(['archived_at' => now()->subMonths(3)]);
        $privacy->updatePolicy($actor['session_id'], [
            'retention_months' => 1,
            'policy_reference' => 'OSK-PRIVACY-POLICY-2026-01',
            'effective_at' => '2026-01-01T00:00:00Z',
        ], 0, (string) Str::uuid7());

        $taskId = (string) Str::uuid7();
        $now = now();
        DB::table('sales_lead_tasks')->insert([
            'id' => $taskId,
            'organization_id' => $actor['organization_id'],
            'sales_lead_id' => $lead['id'],
            'title' => 'Oddzwonić do Jana Testowego',
            'due_at' => $now->subDay(),
            'status' => 'completed',
            'assigned_membership_id' => $actor['membership_id'],
            'created_by_membership_id' => $actor['membership_id'],
            'completed_at' => $now,
            'version' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('sales_lead_tasks')->where('id', $taskId)->update(['status' => 'open', 'completed_at' => null]);
        $this->assertSame(0, $privacy->retentionPreview($actor['session_id'])['eligible_count']);
        try {
            $privacy->anonymize($actor['session_id'], $lead['id'], 'retention_elapsed', 4, (string) Str::uuid7());
            $this->fail('An open contact task must block anonymization even after the retention period.');
        } catch (ResourceDomainException $exception) {
            $this->assertSame(409, $exception->httpStatus);
        }
        $this->assertNull(DB::table('sales_leads')->where('id', $lead['id'])->value('anonymized_at'));
        DB::table('sales_lead_tasks')->where('id', $taskId)->update(['status' => 'completed', 'completed_at' => now()]);

        $hold = $privacy->addHold($actor['session_id'], $lead['id'], 'legal_hold', 'Wstrzymanie do weryfikacji', (string) Str::uuid7());
        $this->assertSame(0, $privacy->retentionPreview($actor['session_id'])['eligible_count']);
        $privacy->releaseHold($actor['session_id'], $lead['id'], $hold['id'], (string) Str::uuid7());
        $this->assertSame(1, $privacy->retentionPreview($actor['session_id'])['eligible_count']);
        $this->assertSame(2, DB::table('sales_lead_privacy_hold_events')->where('hold_id', $hold['id'])->count());
        $this->assertSame(1, $privacy->archivedLeads($actor['session_id'])['total']);

        $beforeConsentCount = DB::table('sales_lead_contact_consents')->where('sales_lead_id', $lead['id'])->count();
        $beforeFormalDocuments = DB::table('formal_training_documents')->count();
        $result = $privacy->anonymize($actor['session_id'], $lead['id'], 'retention_elapsed', 4, (string) Str::uuid7());

        $row = DB::table('sales_leads')->where('id', $lead['id'])->first();
        $this->assertSame('[Zanonimizowano]', $row->first_name);
        $this->assertSame('[Zanonimizowano]', $row->last_name);
        $this->assertNull($row->phone_display);
        $this->assertNull($row->email_display);
        $this->assertNotNull($row->anonymized_at);
        $this->assertSame(5, (int) $row->version);
        $this->assertSame('[Zadanie zanonimizowane]', DB::table('sales_lead_tasks')->where('id', $taskId)->value('title'));
        $this->assertSame($beforeConsentCount, DB::table('sales_lead_contact_consents')->where('sales_lead_id', $lead['id'])->count());
        $this->assertSame($beforeFormalDocuments, DB::table('formal_training_documents')->count());
        $this->assertSame(1, DB::table('sales_lead_lifecycle_events')->where('sales_lead_id', $lead['id'])->where('event_type', 'anonymized')->count());
        $this->assertNotNull($result['anonymized_at']);

        $this->expectException(QueryException::class);
        DB::table('sales_lead_privacy_hold_events')->where('hold_id', $hold['id'])->delete();
    }
}
