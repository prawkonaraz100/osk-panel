<?php

namespace Tests\Feature;

use App\Support\Migrations\Stage5CrmCommunicationTemplatesMigrationPlan;
use Tests\TestCase;

final class CrmCommunicationTemplatesContractTest extends TestCase
{
    public function test_controlled_stage5_plan_and_registry_are_exact(): void
    {
        $plan = app(Stage5CrmCommunicationTemplatesMigrationPlan::class);
        $plan->validate();

        $this->assertSame(3, count($plan->phaseSteps('preflight')) + count($plan->phaseSteps('expand')) + count($plan->phaseSteps('validate')));
        $this->assertSame('crm-communication-templates-v1-2026-12-21', $plan->executionIdentity());
    }

    public function test_permissions_are_separate_and_delivery_is_not_implemented(): void
    {
        $permissions = file_get_contents(base_path('specs/security/permissions.yml'));
        $authority = file_get_contents(base_path('specs/database/crm-communication-templates.yml'));
        $service = file_get_contents(base_path('app/Modules/SalesCrm/CrmCommunicationTemplatesService.php'));
        $ui = file_get_contents(base_path('resources/js/modules/SalesCrm/CommunicationTemplatesPanel.vue'));
        $view = file_get_contents(base_path('resources/views/app.blade.php'));
        $foundation = file_get_contents(base_path('database/seeders/FoundationReferenceCatalogSeeder.php'));

        $this->assertStringContainsString('crm_communication_templates.view', $permissions);
        $this->assertStringContainsString('crm_communication_templates.manage', $permissions);
        $this->assertStringContainsString('crm_communication_templates.view', $view);
        $this->assertStringContainsString('crm_communication_templates.manage', $view);
        $this->assertStringContainsString('crm_communication_templates.view: organization_only', $permissions);
        $this->assertStringContainsString("'crm.communication_template.created' => 'resources.lifecycle.v1'", $foundation);
        $this->assertStringContainsString('default_grant: false', $authority);
        $this->assertStringContainsString('auto_grant: false', $authority);
        $this->assertStringContainsString('side_effect_free: true', $authority);
        $this->assertStringNotContainsString('Mail::', $service);
        $this->assertStringNotContainsString('Notification::', $service);
        $this->assertStringNotContainsString('Http::', $service);
        $this->assertStringContainsString('Nie wysyła SMS, e-maili ani powiadomień push', $ui);
    }
}
