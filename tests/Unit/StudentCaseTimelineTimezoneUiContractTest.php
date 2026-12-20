<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class StudentCaseTimelineTimezoneUiContractTest extends TestCase
{
    public function test_case_timeline_uses_the_timezone_from_its_organization_scoped_projection(): void
    {
        $root = dirname(__DIR__, 2);
        $component = (string) file_get_contents($root.'/resources/js/modules/StudentsCourses/StudentCaseTimeline.vue');
        $backend = (string) file_get_contents($root.'/app/Modules/StudentsCourses/StudentCaseTimeline.php');

        self::assertStringContainsString('organization_timezone: string', $component);
        self::assertStringContainsString('timeZone: timezone', $component);
        self::assertStringContainsString('CalendarOrganizationTimezone::forOrganization($organization)', $backend);
        self::assertStringNotContainsString('Europe/Warsaw', $component);
    }
}
