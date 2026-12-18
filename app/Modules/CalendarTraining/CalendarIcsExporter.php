<?php

namespace App\Modules\CalendarTraining;

use App\Modules\ResourcesCore\ResourceDomainException;
use Carbon\CarbonImmutable;

final class CalendarIcsExporter
{
    public function __construct(private readonly CalendarEventService $calendar) {}

    public function export(string $sessionId, string $from, string $to, ?string $staffId): string
    {
        $timezone = $this->calendar->context($sessionId)['timezone'];
        $start = CarbonImmutable::parse($from, $timezone)->startOfDay();
        $end = CarbonImmutable::parse($to, $timezone)->startOfDay()->addDay();
        if ($end <= $start || $end > $start->addDays(93)) {
            throw ResourceDomainException::rule('Select a calendar range of 1–93 days.');
        }
        $events = $this->calendar->list($sessionId, [
            'from' => $start->utc()->toIso8601String(),
            'to' => $end->utc()->toIso8601String(),
            'staff_id' => $staffId,
            'event_type' => ['general_event', 'driving_lesson', 'group_theory_session'],
        ]);

        return $this->render($events);
    }

    /** @param  list<array<string,mixed>>  $events */
    public function render(array $events): string
    {
        $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//OSK Panel//Calendar Export//PL', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH'];
        $stamp = CarbonImmutable::now('UTC')->format('Ymd\\THis\\Z');
        foreach ($events as $event) {
            if (($event['status'] ?? null) === 'cancelled') {
                continue;
            }
            $lines[] = 'BEGIN:VEVENT';
            $lines[] = 'UID:'.hash('sha256', (string) $event['id']).'@osk-panel';
            $lines[] = 'DTSTAMP:'.$stamp;
            $lines[] = 'DTSTART:'.CarbonImmutable::parse((string) $event['starts_at'])->utc()->format('Ymd\\THis\\Z');
            $lines[] = 'DTEND:'.CarbonImmutable::parse((string) $event['ends_at'])->utc()->format('Ymd\\THis\\Z');
            $summary = match ($event['event_type']) {
                'driving_lesson' => 'Jazda szkoleniowa',
                'group_theory_session' => 'Teoria grupowa',
                default => 'Wydarzenie OSK',
            };
            $lines[] = 'SUMMARY:'.$summary;
            $lines[] = 'CLASS:PRIVATE';
            $lines[] = 'END:VEVENT';
        }
        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", array_map(static fn (string $line): string => strlen($line) <= 75 ? $line : substr($line, 0, 75)."\r\n ".substr($line, 75), $lines))."\r\n";
    }
}
