<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class CrmReleaseAcceptanceContractTest extends TestCase
{
    public function test_release_program_keeps_cross_domain_scope_and_no_go_boundaries_explicit(): void
    {
        $root = dirname(__DIR__, 2);
        $acceptance = (string) file_get_contents($root.'/docs/crm-release-acceptance.md');
        $runbook = (string) file_get_contents($root.'/docs/runbooks/crm-operations.md');
        $audit = (string) file_get_contents($root.'/docs/sales-crm-release-audit.md');

        foreach ([
            'Kursanci',
            'postępy',
            'szkolenia',
            'egzaminy',
            'dokumenty',
            'finanse',
            'uprawnienia',
            'A19',
            'A20',
            'A21',
            'NIE WYDAWAĆ',
            'default deny',
            'PKK/PWPW',
            'Brak SMS',
            'Brak produkcji',
        ] as $required) {
            self::assertStringContainsString($required, $acceptance);
        }

        self::assertStringContainsString('wyłącznie środowiska testowe', $runbook);
        self::assertStringContainsString('odtworzenie', $runbook);
        self::assertStringContainsString('NIE WYDAWAĆ', $runbook);
        self::assertStringContainsString('B2', $audit);
        self::assertStringContainsString('A15', $audit);
        self::assertStringContainsString('A16', $audit);
    }
}
