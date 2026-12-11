<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class FormalTrainingDocumentOperatorGuideTest extends TestCase
{
    public function test_operator_guide_covers_issuance_revisions_history_and_verified_download(): void
    {
        $root = dirname(__DIR__, 2);
        $guide = file_get_contents($root.'/docs/149-formal-training-document-operator-guide.md');

        $this->assertIsString($guide);

        foreach ([
            '## Wystawienie dokumentu',
            '## Rewizje i korekty',
            '## Historia dokumentów',
            '## Dołączanie podpisanego skanu i odzyskiwanie po błędzie',
            '## Pobieranie i kontrola PDF',
            'formal_documents.view',
            'formal_documents.approve',
            'formal_documents.download',
            'formal_documents.deliver',
            'signed_scan_attached',
            'maksymalnie **25 MB**',
            'Dodaj podpisany skan',
            'Ponów podpięcie',
            'nie wykonuj ponownego uploadu',
            'electronic_presented',
            'SHA-256',
            'Nie oznacza podpisu kwalifikowanego',
            'PKK/PWPW',
        ] as $requiredSectionOrContract) {
            $this->assertStringContainsString($requiredSectionOrContract, $guide);
        }
    }
}
