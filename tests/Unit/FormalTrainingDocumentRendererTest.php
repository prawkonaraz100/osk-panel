<?php

namespace Tests\Unit;

use App\Modules\FormalDocuments\FormalTrainingDocumentRenderer;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class FormalTrainingDocumentRendererTest extends TestCase
{
    public function test_legacy_bytes_are_stable_and_localized_card_preserves_source_facts(): void
    {
        $renderer = new FormalTrainingDocumentRenderer;
        $payload = $this->payload();
        $legacy = $renderer->render($payload);

        // Golden digest measured on the accepted d6990 renderer with this exact synthetic payload.
        $this->assertSame('1b9c2f03d94d85adb6ac3804139d7f01aa59a449469d5e5214aceb1fc8df2874', hash('sha256', $legacy));
        $this->assertStringContainsString('Rodzaj szkolenia: basic', $this->text($legacy));
        $this->assertStringContainsString('2026-12-02 | PRACTICAL | 60 min | Jan Instruktor', $this->text($legacy));

        $localized = [
            ...$payload,
            'template_version' => 'v2',
            'renderer_version' => 'formal-training-v2',
            'template_content_hash' => hash('sha256', 'synthetic-fixture-template-formal-training-v2'),
        ];
        $beforeRender = $localized;
        $pdf = $renderer->render($localized);
        $this->assertSame($beforeRender, $localized);
        $this->assertSame($pdf, $renderer->render($localized));
        $this->assertSame($legacy, $renderer->render($payload));
        $this->assertStringContainsString('% PNR-EVIDENCE '.$payload['evidence_bundle_hash'], $pdf);
        $text = $this->text($pdf);
        foreach ([
            'Data urodzenia: 17.05.1999',
            'Rodzaj szkolenia: Podstawowe',
            'Data rozpoczęcia: 30.11.2026, 09:00 (czas polski)',
            'Tryb dokumentacji: Papierowy',
            '01.12.2026 | Teoria | 45 min | Jan Instruktor',
            '02.12.2026 | Praktyka | 60 min | Jan Instruktor',
            'Praktyka | 120 min | OSK-TEST',
            'Razem praktyka: 180 min',
            'Razem teoria: 45 min',
            'Teoria: 1350 min',
            'Praktyka: 1800 min',
        ] as $line) {
            $this->assertStringContainsString($line, $text);
        }
        foreach (['basic', 'PAPER', 'PRACTICAL', 'THEORY', '1999-05-17', '2026-11-30T', '2026-12-02'] as $technical) {
            $this->assertStringNotContainsString($technical, $text);
        }
    }

    public function test_supplementary_electronic_card_formats_summer_time_without_shifting_date_only_values(): void
    {
        $payload = $this->payload();
        $payload['template_version'] = 'v2';
        $payload['renderer_version'] = 'formal-training-v2';
        $payload['template_content_hash'] = hash('sha256', 'synthetic-fixture-template-formal-training-v2');
        $payload['course']['training_type'] = 'supplementary';
        $payload['course']['document_mode'] = 'electronic';
        $payload['course']['started_at'] = '2026-06-30T23:15:12.123000Z';
        $payload['ledger'][0]['date'] = '2026-06-30';
        $payload['external_training'][0]['training_part'] = 'theory';
        $text = $this->text((new FormalTrainingDocumentRenderer)->render($payload));

        $this->assertStringContainsString('Rodzaj szkolenia: Uzupełniające', $text);
        $this->assertStringContainsString('Tryb dokumentacji: Elektroniczny', $text);
        $this->assertStringContainsString('01.07.2026, 01:15:12,123 (czas polski)', $text);
        $this->assertStringContainsString('30.06.2026 | Teoria | 45 min', $text);
        $this->assertStringContainsString('Teoria | 120 min | OSK-TEST', $text);
    }

    public function test_new_renderer_cannot_be_used_for_theory_journal(): void
    {
        $payload = $this->payload();
        $payload['document_type'] = 'theory_delivery_journal';
        $payload['renderer_version'] = 'formal-training-v2';

        $this->expectException(InvalidArgumentException::class);
        (new FormalTrainingDocumentRenderer)->render($payload);
    }

    /** @return array<string,mixed> */
    private function payload(): array
    {
        return [
            'document_type' => 'training_record_card',
            'template_version' => 'v1',
            'renderer_version' => 'formal-training-v1',
            'template_content_hash' => hash('sha256', 'synthetic-fixture-template-formal-training-v1'),
            'evidence_bundle_hash' => hash('sha256', 'synthetic-fixture-evidence'),
            'student' => ['first_name' => 'Maria', 'last_name' => 'Kalendarzowa', 'birth_date' => '1999-05-17'],
            'course' => ['training_type' => 'basic', 'document_mode' => 'paper', 'driving_category_code' => 'B', 'started_at' => '2026-11-30T08:00:00.000000Z'],
            'lead_instructor' => ['first_name' => 'Jan', 'last_name' => 'Instruktor'],
            'requirements' => ['minimum_theory_minutes' => 1350, 'minimum_practical_minutes' => 1800],
            'totals' => ['osk_theory_minutes' => 45, 'osk_practical_minutes' => 60, 'external_theory_minutes' => 0, 'external_practical_minutes' => 120, 'combined_theory_minutes' => 45, 'combined_practical_minutes' => 180],
            'ledger' => [
                ['date' => '2026-12-01', 'training_part' => 'theory', 'minutes' => 45, 'instructor_name' => 'Jan Instruktor'],
                ['date' => '2026-12-02', 'training_part' => 'practical', 'minutes' => 60, 'instructor_name' => 'Jan Instruktor'],
            ],
            'external_training' => [['training_part' => 'practical', 'recognized_minutes' => 120, 'source_school_reference' => 'OSK-TEST']],
        ];
    }

    private function text(string $pdf): string
    {
        preg_match_all('/<([0-9a-f]*)> Tj ET/', $pdf, $matches);
        $text = implode("\n", array_map(static fn (string $hex): string => (string) hex2bin($hex), $matches[1]));

        // The renderer defines a Type1 Differences encoding for Polish glyphs.
        return strtr($text, array_combine(
            array_map(chr(...), range(128, 145)),
            ['Ą', 'Ć', 'Ę', 'Ł', 'Ń', 'Ó', 'Ś', 'Ź', 'Ż', 'ą', 'ć', 'ę', 'ł', 'ń', 'ó', 'ś', 'ź', 'ż'],
        ));
    }
}
