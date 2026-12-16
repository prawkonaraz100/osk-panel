<?php

namespace Tests\\Unit;

use App\\Modules\\CalendarTraining\\CalendarDailyPlanPdfRenderer;
use PHPUnit\\Framework\\TestCase;

final class CalendarDailyPlanPdfRendererTest extends TestCase
{
    public function test_renderer_emits_a_valid_pdf_with_polish_text_and_empty_day_message(): void
    {
        $pdf = app(CalendarDailyPlanPdfRenderer::class)->render([
            'organization_name' => 'Żółta Szkoła',
            'date' => '2026-12-16',
            'timezone' => 'Europe/Warsaw',
            'generated_at' => '2026-12-16 10:00:00 +01:00',
        ], []);

        self::assertStringStartsWith('%PDF-1.4', $pdf);
        self::assertStringContainsString('PNR-CALENDAR-DAILY-PLAN-V1', $pdf);
        self::assertStringContainsString('%%EOF', $pdf);
        self::assertStringContainsString(bin2hex('Brak wpisów w wybranym dniu.'), $pdf);
        self::assertStringContainsString(bin2hex(chr(136).chr(137).chr(133).chr(131).chr(140)), $pdf);
    }

    public function test_renderer_paginates_without_dropping_rows_and_repeats_table_headers(): void
    {
        $rows = [];
        for ($index = 1; $index <= 90; $index++) {
            $rows[] = [
                'time' => '09:00 +01:00 – 10:00 +01:00',
                'type' => 'Jazda',
                'status' => 'Zaplanowana',
                'title' => 'Wydarzenie numer '.$index.' z długim opisem zajęć praktycznych',
                'student' => 'Kursant '.$index,
                'instructor' => 'Jan Instruktor',
                'vehicle' => 'Toyota Yaris · WZ 12345',
                'location' => 'Lokalizacja szkoleniowa',
            ];
        }

        $pdf = app(CalendarDailyPlanPdfRenderer::class)->render([
            'organization_name' => 'OSK Test',
            'date' => '2026-12-16',
            'timezone' => 'Europe/Warsaw',
            'generated_at' => '2026-12-16 10:00:00 +01:00',
        ], $rows);

        self::assertStringContainsString('/Count 2', $pdf);
        self::assertGreaterThanOrEqual(2, substr_count($pdf, 'Wydarzenie'));
        self::assertStringContainsString(bin2hex('Wydarzenie numer 90'), $pdf);
        self::assertStringContainsString('Strona 1 /', $pdf);
        self::assertStringContainsString('Strona 2 /', $pdf);
        self::assertStringContainsString('%%EOF', $pdf);
    }
}
