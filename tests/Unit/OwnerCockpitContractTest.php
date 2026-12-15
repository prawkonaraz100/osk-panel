<?php

namespace Tests\\Unit;

use PHPUnit\\Framework\\TestCase;

final class OwnerCockpitContractTest extends TestCase
{
    public function test_a22_owner_cockpit_contract_preserves_metric_truth_and_release_boundaries(): void
    {
        $root = dirname(__DIR__, 2);
        $document = (string) file_get_contents($root.'/docs/383-crm-owner-cockpit-a22.md');
        $screen = (string) file_get_contents($root.'/specs/screens/owner-cockpit.yml');

        foreach ([
            'inclusive OSK-local period',
            'equal calendar-day length',
            'distinct leads',
            'immutable lifecycle history',
            'Non-reversed student payments',
            'not accounting profit',
            'Brak podstawy do porównania',
            'missing data as zero',
            'CRM remains NIE WYDAWAĆ',
            'A21',
            'No release decision',
        ] as $required) {
            self::assertStringContainsString($required, $document);
        }

        foreach ([
            'independently_authorized_domains: true',
            'default_deny: true',
            'student_payments.paid_at',
            'organization_expenses.incurred_on',
            'no_cross_tenant_aggregate_leakage',
            'production_or_demo_deployment',
        ] as $required) {
            self::assertStringContainsString($required, $screen);
        }

        self::assertStringNotContainsString('automatic CRM activation: true', $document);
    }
}
