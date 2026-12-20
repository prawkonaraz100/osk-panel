<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class CalendarWorktimeUiContractTest extends TestCase
{
    public function test_calendar_worktime_view_and_owner_activation_controls_are_present(): void
    {
        $calendar = file_get_contents(base_path('resources/js/modules/CalendarTraining/CalendarWorkspace.vue'));
        $panel = file_get_contents(base_path('resources/js/modules/CalendarTraining/CalendarWorktimePanel.vue'));
        $settings = file_get_contents(base_path('resources/js/modules/OrganizationSettings/SettingsWorkspace.vue'));

        self::assertIsString($calendar);
        self::assertIsString($panel);
        self::assertIsString($settings);
        self::assertStringContainsString("switchView('worktime')", $calendar);
        self::assertStringContainsString('worktimeVisible', $calendar);
        self::assertStringContainsString('/api/v1/calendar/worktime', $panel);
        self::assertStringContainsString('Czas pracy', $panel);
        self::assertStringContainsString('Unieważnij', $panel);
        self::assertStringContainsString('Włącz ewidencję czasu pracy', $settings);
        self::assertStringContainsString('CALENDAR_WORKTIME_ENABLED', file_get_contents(base_path('config/calendar_worktime.php')));
    }
}
