<?php

namespace Tests\Feature;

use App\Support\Migrations\Stage5SalesCrmSegmentsMigrationPlan;
use Tests\TestCase;

final class SalesCrmSegmentsContractTest extends TestCase
{
    public function test_controlled_stage5_plan_has_exact_registered_phases_and_manual_recovery(): void
    {
        $plan = app(Stage5SalesCrmSegmentsMigrationPlan::class);
        $plan->validate();

        $this->assertSame('sales-crm-segments-v1-2026-12-26', $plan->executionIdentity());
        $this->assertSame(2, $plan->nodeCount());
        $this->assertSame(2, $plan->implementedNodeCount());
        $this->assertSame(12, $plan->implementedStepCount());
        $this->assertSame(['preflight', 'expand', 'expand', 'expand', 'expand', 'expand', 'expand', 'expand', 'expand', 'expand', 'expand', 'validate'], array_merge(
            array_column($plan->phaseSteps('preflight'), 'phase'),
            array_column($plan->phaseSteps('expand'), 'phase'),
            array_column($plan->phaseSteps('validate'), 'phase'),
        ));
        foreach (['preflight', 'expand', 'validate'] as $phase) {
            foreach ($plan->phaseSteps($phase) as $step) {
                $this->assertSame('manual_review', $step['restart_classification']);
                $this->assertFalse($step['safe_down']);
            }
        }
    }

    public function test_a29_permissions_are_default_deny_and_bulk_delete_or_send_are_not_capabilities(): void
    {
        $permissions = file_get_contents(base_path('specs/security/permissions.yml'));
        $authority = file_get_contents(base_path('specs/database/sales-crm-segments.yml'));
        $service = file_get_contents(base_path('app/Modules/SalesCrm/SalesCrmSegmentsService.php'));
        $controller = file_get_contents(base_path('app/Modules/SalesCrm/SalesCrmSegmentsController.php'));
        $panel = file_get_contents(base_path('resources/js/modules/SalesCrm/SalesCrmSegmentsPanel.vue'));
        $openapi = file_get_contents(base_path('specs/api/paths/sales-crm-segments.yaml'));

        foreach ([
            'sales_segments.view', 'sales_segments.manage', 'sales_segments.view_all',
            'sales_segments.manage_all', 'sales_segment_actions.execute',
            'sales_segment_actions.execute_all', 'sales_lead_tags.manage',
        ] as $permission) {
            $this->assertStringContainsString('    - '.$permission, $permissions);
            $this->assertStringContainsString('  '.$permission.': organization_only', $permissions);
        }
        $this->assertStringContainsString('all_permissions_default_deny: true', $authority);
        $this->assertStringContainsString('no_role_template_auto_grants: true', $authority);
        $this->assertStringContainsString('segment_visibility_defaults_to_owner_only: true', $authority);
        $this->assertStringContainsString('bulk_action_preview_is_required: true', $authority);
        $this->assertStringContainsString('bulk_action_is_one_database_transaction: true', $authority);
        $this->assertStringContainsString('sales_segment_actions.execute', $service);
        $this->assertStringNotContainsString("'delete'", $service);
        $this->assertStringNotContainsString("'send'", $service);
        $this->assertStringNotContainsString('Mail::', $service);
        $this->assertStringNotContainsString('Notification::', $service);
        $this->assertStringNotContainsString('Http::', $service);
        $this->assertStringContainsString('Idempotency-Key', $controller);
        $this->assertStringContainsString('bulk delete and bulk send are not supported', strtolower($openapi));
        $this->assertStringNotContainsString('Usuń wszystkie leady', $panel);
        $this->assertStringNotContainsString('Wyślij do wszystkich', $panel);
    }
}
