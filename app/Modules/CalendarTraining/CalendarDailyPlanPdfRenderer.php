<?php

namespace App\\Modules\\CalendarTraining;

/**
 * @phpstan-type DailyPlanMetadata array{organization_name:string,date:string,timezone:string,generated_at:string}
 * @phpstan-type DailyPlanRow array{time:string,type:string,status:string,title:string,student:string,instructor:string,vehicle:string,location:string}
 */
/**
 * @phpstan-type DailyPlanMetadata array{organization_name:string,date:string,timezone:string,generated_at:string}
 * @phpstan-type DailyPlanRow array{time:string,type:string,status:string,title:string,student:string,instructor:string,vehicle:string,location:string}
 */
final class CalendarDailyPlanPdfRenderer
{
    private const PAGE_WIDTH = 842;
    private const PAGE_HEIGHT = 595;
    private const LEFT = 24;
    private const TOP = 535;
    private const FONT_SIZE = 7.5;
    private const LINE_HEIGHT = 9.5;

    /** @var list<array{label:string,width:float,key:string}> */
    private const COLUMNS = [
        ['label' => 'Czas', 'width' => 76.0, 'key' => 'time'],
        ['label' => 'Rodzaj', 'width' => 70.0, 'key' => 'type'],
        ['label' => 'Status', 'width' => 80.0, 'key' => 'status'],
        ['label' => 'Wydarzenie', 'width' => 150.0, 'key' => 'title'],
        ['label' => 'Kursant', 'width' => 110.0, 'key' => 'student'],
        ['label' => 'Instruktor', 'width' => 110.0, 'key' => 'instructor'],
        ['label' => 'Pojazd', 'width' => 100.0, 'key' => 'vehicle'],
        ['label' => 'Miejsce', 'width' => 80.0, 'key' => 'location'],
    ];

    /** @var array<string,int> */
    private const POLISH_BYTES = [
        'Ą' => 128, 'Ć' => 129, 'Ę' => 130, 'Ł' => 131, 'Ń' => 132,
        'Ó' => 133, 'Ś' => 134, 'Ź' => 135, 'Ż' => 136,
        'ą' => 137, 'ć' => 138, 'ę' => 139, 'ł' => 140, 'ń' => 141,
        'ó' => 142, 'ś' => 143, 'ź' => 144, 'ż' => 145,
    ];

    /**
     * @param  DailyPlanMetadata  $metadata
     * @param  list<DailyPlanRow>  $rows
     */
    public function render(array $metadata, array $rows): string
    {
        $pages = [];
        $commands = [];
        $y = 0.0;
        $this->startPage($commands, $y, $metadata, count($rows), false);

        if ($rows === []) {
            $this->text($commands, 32, $y - 28, 10, 'Brak wpisów w wybranym dniu.');
        } else {
            foreach ($rows as $row) {
                $wrapped = [];
                $lineCount = 1;
                foreach (self::COLUMNS as $column) {
                    $lines = $this->wrap($row[$column['key']], $column['width']);
                    $wrapped[] = $lines;
                    $lineCount = max($lineCount, count($lines));
                }
                $rowHeight = max(20.0, ($lineCount * self::LINE_HEIGHT) + 8.0);
                if ($y - $rowHeight < 38) {
                    $this->footer($commands, count($pages) + 1, 0);
                    $pages[] = implode("\n", $commands)."\n";
                    $commands = [];
                    $this->startPage($commands, $y, $metadata, count($rows), true);
                }

                $x = (float) self::LEFT;
                $this->rectangle($commands, $x, $y - $rowHeight, array_sum(array_column(self::COLUMNS, 'width')), $rowHeight);
                foreach (self::COLUMNS as $index => $column) {
                    $cellLines = $wrapped[$index];
                    foreach ($cellLines as $lineIndex => $line) {
                        $this->text(
                            $commands,
                            $x + 4,
                            $y - 12 - ($lineIndex * self::LINE_HEIGHT),
                            self::FONT_SIZE,
                            $line,
                        );
                    }
                    $x += $column['width'];
                    if ($index < count(self::COLUMNS) - 1) {
                        $this->line($commands, $x, $y, $x, $y - $rowHeight);
                    }
                }
                $y -= $rowHeight;
            }
        }

        $pages[] = implode("\n", $commands)."\n";
        $pageCount = count($pages);
        foreach ($pages as $index => $stream) {
            $footer = [];
            $this->text($footer, 24, 20, 7, 'Plan dnia · '.$metadata['date'].' · '.$metadata['timezone']);
            $this->text($footer, 750, 20, 7, 'Strona '.($index + 1).' / '.$pageCount);
            $pages[$index] = $stream.implode("\n", $footer)."\n";
        }

        return $this->buildPdf($pages);
    }

    /**
     * @param  list<string>  $commands
     * @param  DailyPlanMetadata  $metadata
     */
    private function startPage(array &$commands, float &$y, array $metadata, int $count, bool $continued): void
    {
        $this->text($commands, 24, 570, 15, $continued ? 'Plan dnia — ciąg dalszy' : 'Plan dnia OSK', true);
        $this->text($commands, 24, 550, 9, $metadata['organization_name'].' · '.$metadata['date'].' · '.$metadata['timezone']);
        $this->text($commands, 24, 536, 8, 'Wygenerowano: '.$metadata['generated_at'].' · Wpisów: '.$count);
        $y = self::TOP - 16;
        $x = (float) self::LEFT;
        $height = 20.0;
        $totalWidth = array_sum(array_column(self::COLUMNS, 'width'));
        $this->rectangle($commands, $x, $y - $height, $totalWidth, $height);
        foreach (self::COLUMNS as $index => $column) {
            $this->text($commands, $x + 4, $y - 13, 7.5, $column['label'], true);
            $x += $column['width'];
            if ($index < count(self::COLUMNS) - 1) {
                $this->line($commands, $x, $y, $x, $y - $height);
            }
        }
        $y -= $height;
    }

    /** @param list<string> $commands */
    private function footer(array &$commands, int $page, int $total): void
    {
        // Page numbering is added after all page streams are known.
    }

    /** @return list<string> */
    private function wrap(string $value, float $width): array
    {
        $limit = max(8, (int) floor(($width - 8) / 4.1));
        $words = preg_split('/\\s+/u', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            return ['—'];
        }
        $lines = [];
        $line = '';
        foreach ($words as $word) {
            $candidate = $line === '' ? $word : $line.' '.$word;
            if (mb_strlen($candidate) <= $limit) {
                $line = $candidate;
                continue;
            }
            if ($line !== '') {
                $lines[] = $line;
            }
            while (mb_strlen($word) > $limit) {
                $lines[] = mb_substr($word, 0, $limit);
                $word = mb_substr($word, $limit);
            }
            $line = $word;
        }
        if ($line !== '') {
            $lines[] = $line;
        }

        return $lines;
    }

    /** @param list<string> $commands */
    private function text(array &$commands, float $x, float $y, float $size, string $value, bool $bold = false): void
    {
        $commands[] = sprintf(
            'BT /%s %.2F Tf 1 0 0 1 %.2F %.2F Tm <%s> Tj ET',
            $bold ? 'F2' : 'F1',
            $size,
            $x,
            $y,
            bin2hex($this->encodeText($value)),
        );
    }

    /** @param list<string> $commands */
    private function rectangle(array &$commands, float $x, float $y, float $width, float $height): void
    {
        $commands[] = sprintf('%.2F %.2F %.2F %.2F re S', $x, $y, $width, $height);
    }

    /** @param list<string> $commands */
    private function line(array &$commands, float $x1, float $y1, float $x2, float $y2): void
    {
        $commands[] = sprintf('%.2F %.2F m %.2F %.2F l S', $x1, $y1, $x2, $y2);
    }

    private function encodeText(string $value): string
    {
        $chars = preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY);
        if ($chars === false) {
            return '?';
        }
        $bytes = '';
        foreach ($chars as $char) {
            if (isset(self::POLISH_BYTES[$char])) {
                $bytes .= chr(self::POLISH_BYTES[$char]);
                continue;
            }
            if (strlen($char) === 1 && ord($char) >= 32 && ord($char) <= 126) {
                $bytes .= $char;
                continue;
            }
            $bytes .= match ($char) {
                '–', '—' => '-',
                '„', '”', '“' => '"',
                '’', '‘' => "'",
                '·' => '|',
                default => '?',
            };
        }
        return $bytes;
    }

    /** @param list<string> $pages */
    private function buildPdf(array $pages): string
    {
        $encoding = '<< /Type /Encoding /BaseEncoding /WinAnsiEncoding /Differences ['
            . '128 /Aogonek /Cacute /Eogonek /Lslash /Nacute /Oacute /Sacute /Zacute /Zdotaccent '
            . '/aogonek /cacute /eogonek /lslash /nacute /oacute /sacute /zacute /zdotaccent] >>';
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            3 => $encoding,
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding 3 0 R >>',
            5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding 3 0 R >>',
        ];
        $kids = [];
        $next = 6;
        foreach ($pages as $stream) {
            $pageId = $next++;
            $contentId = $next++;
            $kids[] = $pageId.' 0 R';
            $objects[$pageId] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '.self::PAGE_WIDTH.' '.self::PAGE_HEIGHT.'] /Resources << /Font << /F1 4 0 R /F2 5 0 R >> >> /Contents '.$contentId.' 0 R >>';
            $objects[$contentId] = '<< /Length '.strlen($stream).">>\nstream\n".$stream.'endstream';
        }
        $objects[2] = '<< /Type /Pages /Count '.count($pages).' /Kids ['.implode(' ', $kids).'] >>';
        ksort($objects);
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n% PNR-CALENDAR-DAILY-PLAN-V1\n";
        $offsets = [0 => 0];
        foreach ($objects as $id => $object) {
            $offsets[$id] = strlen($pdf);
            $pdf .= $id." 0 obj\n".$object."\nendobj\n";
        }
        $size = max(array_keys($objects)) + 1;
        $xref = strlen($pdf);
        $pdf .= "xref\n0 ".$size."\n0000000000 65535 f \n";
        for ($id = 1; $id < $size; $id++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$id] ?? 0);
        }
        $pdf .= "trailer\n<< /Size ".$size." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n";
        return $pdf;
    }
}
