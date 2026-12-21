<?php

namespace Tests\Feature;

use App\Modules\ResourcesCore\ResourceDomainException;
use App\Modules\SalesCrm\CrmRecordNotesService;
use App\Modules\SalesCrm\SalesLeadPrivacyService;
use App\Modules\SalesCrm\SalesLeadService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class CrmRecordNotesApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FoundationSchema::reset();
    }

    public function test_note_permissions_are_default_deny_and_audited_add_and_redaction_are_append_only(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach (['sales_leads.create', 'sales_leads.view', 'sales_leads.edit'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $lead = app(SalesLeadService::class)->create($actor['session_id'], [
            'first_name' => 'Alicja', 'last_name' => 'Notatka', 'phone' => '500111222',
        ], (string) Str::uuid7());

        try {
            app(CrmRecordNotesService::class)->notes($actor['session_id'], 'sales_lead', $lead['id']);
            $this->fail('CRM note access must be denied before an explicit grant.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }
        try {
            app(CrmRecordNotesService::class)->attachments($actor['session_id'], 'sales_lead', $lead['id']);
            $this->fail('CRM attachment access must be denied before an explicit grant.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        FoundationSchema::grant($actor['membership_id'], 'crm_notes.view', ['organization']);
        FoundationSchema::grant($actor['membership_id'], 'crm_notes.manage', ['organization']);
        $service = app(CrmRecordNotesService::class);
        $created = $service->addNote($actor['session_id'], 'sales_lead', $lead['id'], 'Oddzwonić po godzinie 16.', (string) Str::uuid7());
        $this->assertSame('Oddzwonić po godzinie 16.', $service->notes($actor['session_id'], 'sales_lead', $lead['id'])['data'][0]['body']);
        $event = DB::table('crm_record_note_events')->where('note_id', $created['id'])->firstOrFail();
        $this->assertSame($actor['membership_id'], $event->actor_membership_id);
        $this->assertSame('created', $event->event_type);
        $this->assertNotSame('', (string) $event->request_id);
        $this->assertNotNull($event->occurred_at);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'crm.note.created')->where('entity_id', $created['id'])->count());
        $otherTenant = FoundationSchema::actorWithSalesCrm();
        FoundationSchema::grant($otherTenant['membership_id'], 'crm_notes.view', ['organization']);
        FoundationSchema::grant($otherTenant['membership_id'], 'sales_leads.view', ['organization']);
        try {
            $service->notes($otherTenant['session_id'], 'sales_lead', $lead['id']);
            $this->fail('A CRM note lookup must not cross organization boundaries.');
        } catch (ResourceDomainException) {
            $this->assertTrue(true);
        }

        $service->redactNote($actor['session_id'], 'sales_lead', $lead['id'], $created['id'], 'Żądanie usunięcia danych', (string) Str::uuid7());
        $notes = $service->notes($actor['session_id'], 'sales_lead', $lead['id'])['data'];
        $this->assertSame('[Treść zanonimizowana]', $notes[0]['body']);
        $this->assertTrue($notes[0]['redacted']);
        $events = DB::table('crm_record_note_events')->where('note_id', $created['id'])->orderBy('occurred_at')->get();
        $this->assertSame(['created', 'redacted'], $events->pluck('event_type')->all());
        $this->assertSame($actor['membership_id'], $events[1]->actor_membership_id);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'crm.note.redacted')->where('entity_id', $created['id'])->count());

        $this->expectException(QueryException::class);
        DB::table('crm_record_note_events')->where('note_id', $created['id'])->delete();
    }

    public function test_lead_retention_anonymization_redacts_notes_without_deleting_audit_evidence(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach (['sales_leads.create', 'sales_leads.view', 'sales_leads.edit', 'sales_leads.archive', 'sales_leads.privacy.manage', 'crm_notes.view', 'crm_notes.manage'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $lead = app(SalesLeadService::class)->create($actor['session_id'], [
            'first_name' => 'Jan', 'last_name' => 'Retencja', 'phone' => '500222333',
        ], (string) Str::uuid7());
        $notes = app(CrmRecordNotesService::class);
        $note = $notes->addNote($actor['session_id'], 'sales_lead', $lead['id'], 'Dane kontaktowe do anonimizacji', (string) Str::uuid7());
        $privacy = app(SalesLeadPrivacyService::class);
        $archived = $privacy->archive($actor['session_id'], $lead['id'], 'retention_test', (string) Str::uuid7(), '"v1"');
        DB::table('sales_leads')->where('id', $lead['id'])->update(['archived_at' => now()->subMonths(3)]);
        $privacy->updatePolicy($actor['session_id'], [
            'retention_months' => 1, 'policy_reference' => 'OSK-PRIVACY-A28', 'effective_at' => '2026-01-01T00:00:00Z',
        ], 0, (string) Str::uuid7());
        $privacy->anonymize($actor['session_id'], $lead['id'], 'retention_elapsed', (int) $archived['version'], (string) Str::uuid7());
        $projection = $notes->notes($actor['session_id'], 'sales_lead', $lead['id'])['data'];
        $this->assertSame('[Treść zanonimizowana]', $projection[0]['body']);
        $this->assertTrue($projection[0]['redacted']);
        $this->assertSame(2, DB::table('crm_record_note_events')->where('note_id', $note['id'])->count());
    }
}
