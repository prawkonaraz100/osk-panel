<?php

namespace Tests\Unit;

use App\Modules\CalendarTraining\CalendarIcsExporter;
use App\Modules\CalendarTraining\CalendarOrganizationTimezone;
use Carbon\CarbonImmutable;
use Tests\TestCase;

final class CalendarOrganizationTimezoneTest extends TestCase
{
    public function test_organization_local_calendar_days_keep_their_23_and_25_hour_dst_lengths(): void
    {
        $springStart = CarbonImmutable::parse('2026-03-08', 'America/Los_Angeles')->startOfDay();
        $fallStart = CarbonImmutable::parse('2026-11-01', 'America/Los_Angeles')->startOfDay();

        $this->assertSame(23, intdiv($springStart->addDay()->getTimestamp() - $springStart->getTimestamp(), 3600));
        $this->assertSame(25, intdiv($fallStart->addDay()->getTimestamp() - $fallStart->getTimestamp(), 3600));
    }

    public function test_ics_export_preserves_both_sides_of_organization_dst_transitions_as_utc_instants(): void
    {
        $ics = app(CalendarIcsExporter::class)->render([
            [
                'id' => 'spring-forward',
                'event_type' => 'driving_lesson',
                'status' => 'planned',
                'starts_at' => '2026-03-29T00:30:00+01:00',
                'ends_at' => '2026-03-29T03:30:00+02:00',
            ],
            [
                'id' => 'fall-first-occurrence',
                'event_type' => 'driving_lesson',
                'status' => 'planned',
                'starts_at' => '2026-10-25T02:30:00+02:00',
                'ends_at' => '2026-10-25T03:00:00+01:00',
            ],
            [
                'id' => 'fall-second-occurrence',
                'event_type' => 'driving_lesson',
                'status' => 'planned',
                'starts_at' => '2026-10-25T02:30:00+01:00',
                'ends_at' => '2026-10-25T03:00:00+01:00',
            ],
            [
                'id' => 'cancelled',
                'event_type' => 'driving_lesson',
                'status' => 'cancelled',
                'starts_at' => '2026-10-25T02:30:00+02:00',
                'ends_at' => '2026-10-25T03:00:00+01:00',
            ],
        ]);

        $this->assertStringContainsString('DTSTART:20260328T233000Z', $ics);
        $this->assertStringContainsString('DTEND:20260329T013000Z', $ics);
        $this->assertStringContainsString('DTSTART:20261025T003000Z', $ics);
        $this->assertStringContainsString('DTSTART:20261025T013000Z', $ics);
        $this->assertStringNotContainsString(hash('sha256', 'cancelled'), $ics);
        $this->assertSame(3, substr_count($ics, 'BEGIN:VEVENT'));
    }

    public function test_repeated_local_minute_is_rejected_without_rejecting_a_normal_minute(): void
    {
        $repeated = CarbonImmutable::parse('2026-11-01T01:30:00-07:00');
        $normal = CarbonImmutable::parse('2026-11-02T01:30:00-08:00');

        $this->assertFalse(CalendarOrganizationTimezone::isUniqueLocalMinute($repeated, 'America/Los_Angeles'));
        $this->assertTrue(CalendarOrganizationTimezone::isUniqueLocalMinute($normal, 'America/Los_Angeles'));
    }
}
