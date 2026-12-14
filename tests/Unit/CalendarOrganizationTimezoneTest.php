<?php

namespace Tests\Unit;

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

    public function test_repeated_local_minute_is_rejected_without_rejecting_a_normal_minute(): void
    {
        $repeated = CarbonImmutable::parse('2026-11-01T01:30:00-07:00');
        $normal = CarbonImmutable::parse('2026-11-02T01:30:00-08:00');

        $this->assertFalse(CalendarOrganizationTimezone::isUniqueLocalMinute($repeated, 'America/Los_Angeles'));
        $this->assertTrue(CalendarOrganizationTimezone::isUniqueLocalMinute($normal, 'America/Los_Angeles'));
    }
}
