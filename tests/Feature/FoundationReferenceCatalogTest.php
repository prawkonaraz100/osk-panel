<?php

namespace Tests\Feature;

use App\Modules\ResourcesCore\ResourceCatalogService;
use Database\Seeders\FoundationReferenceCatalogSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class FoundationReferenceCatalogTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FoundationSchema::reset();
    }

    public function test_legal_driving_entitlement_dictionary_keeps_tram_permit_alias_out_of_rule_engine_catalog(): void
    {
        $expected = [
            'AM', 'A1', 'A2', 'A', 'B1', 'B', 'B+E', 'C1',
            'C', 'C1+E', 'C+E', 'D1', 'D', 'D1+E', 'D+E', 'T',
        ];
        sort($expected);

        $actual = DB::table('driving_categories')
            ->where('active', true)
            ->pluck('code')
            ->map(static fn ($code): string => (string) $code)
            ->all();
        sort($actual);

        $this->assertSame($expected, $actual);
        $this->assertCount(16, $actual);

        $tramAlias = DB::table('driving_categories')->where('code', 'PT')->firstOrFail();
        $metadata = json_decode((string) $tramAlias->metadata, true, 512, JSON_THROW_ON_ERROR);

        $this->assertFalse((bool) $tramAlias->active);
        $this->assertSame('tram_permit', $metadata['entitlement_kind']);
        $this->assertSame('Pozwolenie na kierowanie tramwajem', $metadata['official_label']);
        $this->assertFalse($metadata['is_driving_licence_category']);
        $this->assertFalse($metadata['rule_engine_eligible']);
        $this->assertSame('USER_CONFIRMED_AUTH_SCREEN_ALIAS', $metadata['preservation_status']);

        $actor = FoundationSchema::actor();
        $catalog = app(ResourceCatalogService::class)->drivingCategories($actor['session_id']);
        $codes = array_column($catalog, 'code');

        $this->assertCount(16, $codes);
        $this->assertNotContains('PT', $codes);
    }

    public function test_production_seeder_materializes_permission_scope_and_audit_policy_catalogs(): void
    {
        $this->assertTrue(DB::table('permissions')->where('code', 'organization.settings.manage')->exists());
        $this->assertTrue(DB::table('permissions')->where('code', 'students.create')->exists());
        $this->assertTrue(DB::table('permissions')->where('code', 'exams.stations.view')->exists());
        $this->assertTrue(DB::table('permissions')->where('code', 'exams.stations.manage')->exists());
        $this->assertTrue(DB::table('permission_scope_options')
            ->where('permission_code', 'exams.stations.manage')
            ->where('scope_code', 'organization')
            ->exists());
        $this->assertSame(4, DB::table('data_scopes')->count());
        $this->assertSame(
            'tenant_resource',
            DB::table('permission_scope_options')
                ->where('permission_code', 'organization.settings.manage')
                ->where('scope_code', 'organization')
                ->value('resolver_code'),
        );
        $this->assertTrue(DB::table('permission_scope_options')
            ->where('permission_code', 'students.view')
            ->where('scope_code', 'assigned_students')
            ->exists());
        $this->assertSame(136, DB::table('audit_action_policy_currents')->count());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'organization.sales_crm_access_updated')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'sales_lead_task.snoozed')->exists());
        foreach (['crm.note.created', 'crm.note.redacted', 'crm.attachment.deleted', 'crm.communication_template.created', 'crm.communication_template.updated', 'crm.communication_template.archived', 'sales_segment.created', 'sales_segment.renamed', 'sales_segment.snapshot_created', 'sales_segment.archived', 'sales_segment.bulk_action.executed', 'sales_lead.tag_assigned', 'sales_lead.tag_removed', 'sales_office_segment.bulk_action.record_succeeded', 'sales_office_segment.bulk_action.record_failed', 'sales_office_segment.bulk_action.record_conflicted', 'sales_office_segment.bulk_action.record_denied', 'course.interrupted', 'course.resumed', 'student.owner_assigned'] as $action) {
            $this->assertSame(1, (int) DB::table('audit_action_policy_currents')->where('action', $action)->value('policy_version'));
            $policy = DB::table('audit_action_policy_revisions')->where('action', $action)->where('policy_version', 1)->firstOrFail();
            $this->assertSame('resources.lifecycle.v1', $policy->payload_validator_code);
            $this->assertSame('required', $policy->before_payload_requirement);
            $this->assertSame('required', $policy->after_payload_requirement);
            $this->assertSame(hash('sha256', $action.'|1|resources.lifecycle.v1'), $policy->policy_hash);
        }
        foreach ([
            'sales_lead.privacy_policy_updated',
            'sales_lead.archived',
            'sales_lead.restored',
            'sales_lead.marketing_consent_granted',
            'sales_lead.marketing_consent_revoked',
            'sales_lead.privacy_hold_created',
            'sales_lead.privacy_hold_released',
            'sales_lead.anonymized',
        ] as $action) {
            $this->assertSame(1, (int) DB::table('audit_action_policy_currents')->where('action', $action)->value('policy_version'));
            $policy = DB::table('audit_action_policy_revisions')->where('action', $action)->where('policy_version', 1)->firstOrFail();
            $this->assertSame('sales.crm.privacy.v1', $policy->payload_validator_code);
            $this->assertSame('required', $policy->before_payload_requirement);
            $this->assertSame('required', $policy->after_payload_requirement);
            $this->assertSame(hash('sha256', $action.'|1|sales.crm.privacy.v1'), $policy->policy_hash);
        }
        foreach ([
            'sales_lead.created',
            'sales_lead.updated',
            'sales_lead.assigned',
            'sales_lead.status_changed',
            'sales_lead.converted',
            'sales_lead_task.created',
            'sales_lead_task.completed',
            'sales_lead_task.cancelled',
        ] as $action) {
            $this->assertSame(1, (int) DB::table('audit_action_policy_currents')->where('action', $action)->value('policy_version'));
            $policy = DB::table('audit_action_policy_revisions')->where('action', $action)->where('policy_version', 1)->firstOrFail();
            $this->assertSame('resources.lifecycle.v1', $policy->payload_validator_code);
            $this->assertSame('required', $policy->before_payload_requirement);
            $this->assertSame('required', $policy->after_payload_requirement);
            $this->assertSame(hash('sha256', $action.'|1|resources.lifecycle.v1'), $policy->policy_hash);
        }
        foreach ([
            'uploads.reservation.created',
            'uploads.asset.ready',
            'uploads.asset.rejected',
            'uploads.reservation.expired',
        ] as $action) {
            $this->assertSame(1, (int) DB::table('audit_action_policy_currents')->where('action', $action)->value('policy_version'));
            $policy = DB::table('audit_action_policy_revisions')->where('action', $action)->where('policy_version', 1)->firstOrFail();
            $this->assertSame('resources.lifecycle.v1', $policy->payload_validator_code);
            $this->assertSame('required', $policy->before_payload_requirement);
            $this->assertSame('required', $policy->after_payload_requirement);
            $this->assertSame(hash('sha256', $action.'|1|resources.lifecycle.v1'), $policy->policy_hash);
        }
        foreach (['worktime.entry.created', 'worktime.entry.updated', 'worktime.entry.voided'] as $action) {
            $this->assertSame(1, (int) DB::table('audit_action_policy_currents')->where('action', $action)->value('policy_version'));
            $policy = DB::table('audit_action_policy_revisions')->where('action', $action)->where('policy_version', 1)->firstOrFail();
            $this->assertSame('resources.lifecycle.v1', $policy->payload_validator_code);
            $this->assertSame('required', $policy->before_payload_requirement);
            $this->assertSame('required', $policy->after_payload_requirement);
            $this->assertSame(hash('sha256', $action.'|1|resources.lifecycle.v1'), $policy->policy_hash);
        }
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'auth.account_closure.requested')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'auth.registration.completed')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'student.created')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'course.created')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'course.completed')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'training.session.completed')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'training.hours.corrected')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'calendar.event.completed')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'availability.slot.booked')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'availability.slot.formalized')->exists());
        foreach ([
            'availability.learner_booking_request.submitted',
            'availability.learner_booking_request.withdrawn',
            'availability.learner_booking_request.approved',
            'availability.learner_booking_request.rejected',
            'availability.learner_booking_request.conflict',
        ] as $action) {
            $this->assertSame(1, (int) DB::table('audit_action_policy_currents')->where('action', $action)->value('policy_version'));
        }
        foreach (['availability.learner_publication.published', 'availability.learner_publication.withdrawn'] as $action) {
            $this->assertSame(1, (int) DB::table('audit_action_policy_currents')->where('action', $action)->value('policy_version'));
            $policy = DB::table('audit_action_policy_revisions')->where('action', $action)->where('policy_version', 1)->firstOrFail();
            $this->assertSame('resources.lifecycle.v1', $policy->payload_validator_code);
            $this->assertSame('required', $policy->before_payload_requirement);
            $this->assertSame('required', $policy->after_payload_requirement);
            $this->assertSame(hash('sha256', $action.'|1|resources.lifecycle.v1'), $policy->policy_hash);
        }
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'student_charge_created')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'student_charge_cancelled')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'student_payment_recorded')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'student_payment_reversed')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'organization_expense_created')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'organization_expense_cancelled')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'commerce.payment.started')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'commerce.license_order.created')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'commerce.internal_exam_order.created')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'commerce.service_entitlement.activated')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'learning_account_created')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'learning_account_updated')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'learning_account_password_reset')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'learning_account_handoff_created')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'learning_account_credentials_pdf_downloaded')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'license_assignment_created')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'license_assignment_activated')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'license_assignment_revoked')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'internal_exam.attempt.created')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'internal_exam.access.created')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'internal_exam.access.sent')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'internal_exam.access.delivery_failed')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'internal_exam.access.revoked')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'internal_exam.started')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'internal_exam.submitted')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'internal_exam.technical_aborted')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'internal_exam.station_transferred')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'internal_exam.station.registered')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'internal_exam.station_credential.provisioned')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'internal_exam.station_credential.rotated')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'internal_exam.answer_sheet.downloaded')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'internal_exam.inventory.adjusted')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'formal_document.approved')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'formal_document.downloaded')->exists());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'formal_document.delivery_recorded')->exists());

        app(FoundationReferenceCatalogSeeder::class)->run();

        foreach (['crm.note.created', 'crm.note.redacted', 'crm.attachment.deleted', 'sales_office_segment.bulk_action.record_succeeded', 'sales_office_segment.bulk_action.record_failed', 'sales_office_segment.bulk_action.record_conflicted', 'sales_office_segment.bulk_action.record_denied'] as $action) {
            $this->assertSame(1, (int) DB::table('audit_action_policy_currents')->where('action', $action)->value('policy_version'));
            $policy = DB::table('audit_action_policy_revisions')->where('action', $action)->where('policy_version', 1)->firstOrFail();
            $this->assertSame('resources.lifecycle.v1', $policy->payload_validator_code);
            $this->assertSame('required', $policy->before_payload_requirement);
            $this->assertSame('required', $policy->after_payload_requirement);
            $this->assertSame(hash('sha256', $action.'|1|resources.lifecycle.v1'), $policy->policy_hash);
        }

        $this->assertSame(4, DB::table('data_scopes')->count());
        $this->assertSame(136, DB::table('audit_action_policy_currents')->count());
        $this->assertTrue(DB::table('audit_action_policy_currents')->where('action', 'organization.sales_crm_access_updated')->exists());
    }
}
