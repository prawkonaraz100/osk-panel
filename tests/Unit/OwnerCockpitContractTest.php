<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class OwnerCockpitContractTest extends TestCase
{
    public function test_a22_owner_cockpit_contract_preserves_metric_truth_and_release_boundaries(): void
    {
        $root = dirname(__DIR__, 2);
        $document = (string) file_get_contents($root.'/docs/383-crm-owner-cockpit-a22.md');
        $screen = (string) file_get_contents($root.'/specs/screens/owner-cockpit.yml');
        $a22 = (string) file_get_contents($root.'/docs/385-crm-owner-cockpit-a22-2-contract.md');
        $permissions = (string) file_get_contents($root.'/specs/security/permissions.yml');

        foreach ([
            'inclusive OSK-local reporting period',
            'equal calendar-day length',
            'distinct leads',
            'immutable lifecycle history',
            'non-reversed student payments',
            'not accounting profit',
            'Brak podstawy do porównania',
            'missing data as zero',
            'NIE WYDAWAĆ',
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

        foreach ([
            'availability_slots', 'internal_exam_attempts', 'internal_exam_results',
            'minimum `course_attempt_sequence` within each exact course and exam-part cohort', 'no_comparison_basis', 'excluded_evidence_count',
            'owner_cockpit.capacity.view', 'owner_cockpit.training_outcomes.view',
            'CRM remains **NIE WYDAWAĆ**', 'A21 remains `BLOCKED_EXTERNAL_EVIDENCE`',
        ] as $required) {
            self::assertStringContainsString($required, $a22);
        }
        foreach ([
            'owner_cockpit.capacity.view: organization_only',
            'owner_cockpit.training_outcomes.view: organization_only',
            'owner_cockpit.capacity.view, owner_cockpit.training_outcomes.view',
        ] as $required) {
            self::assertStringContainsString($required, $permissions);
        }
        self::assertStringNotContainsString('automatic CRM activation: true', $document);
    }
}
