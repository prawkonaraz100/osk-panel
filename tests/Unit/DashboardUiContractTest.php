<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class DashboardUiContractTest extends TestCase
{

    public function test_office_attention_domains_share_one_hub_without_merging_authorization_or_counts(): void
    {
        $root = dirname(__DIR__, 2);
        $dashboard = file_get_contents($root.'/resources/js/modules/CommerceDashboard/DashboardWorkspace.vue');

        $this->assertIsString($dashboard);
        $hub = strpos($dashboard, 'data-testid="office-attention-hub"');
        $course = strpos($dashboard, 'data-testid="course-attention"');
        $documents = strpos($dashboard, 'data-testid="formal-document-freshness"');
        $sales = strpos($dashboard, 'data-testid="sales-work-queue"');
        $summary = strpos($dashboard, 'class="dashboard-top-grid"');

        $this->assertNotFalse($hub);
        $this->assertNotFalse($course);
        $this->assertNotFalse($documents);
        $this->assertNotFalse($sales);
        $this->assertNotFalse($summary);
        $this->assertGreaterThan($hub, $course);
        $this->assertGreaterThan($hub, $documents);
        $this->assertGreaterThan($hub, $sales);
        $this->assertLessThan($summary, $sales);
        $this->assertStringContainsString('liczniki mogą się nakładać i nie są sumowane', $dashboard);
        $this->assertStringContainsString('v-if="data.course_attention || data.formal_document_freshness || salesWorkQueueVisible"', $dashboard);
        $this->assertStringContainsString('office-attention-domains', $dashboard);
    }

    public function test_main_dashboard_uses_real_projection_and_confirmed_navigation_contract(): void
    {
        $root = dirname(__DIR__, 2);
        $app = file_get_contents($root.'/resources/js/App.vue');
        $dashboard = file_get_contents($root.'/resources/js/modules/CommerceDashboard/DashboardWorkspace.vue');

        $this->assertIsString($app);
        $this->assertIsString($dashboard);

        $this->assertStringContainsString("const isDashboardRoute = window.location.pathname === '/'", $app);
        $this->assertStringContainsString('<DashboardWorkspace v-else-if="isDashboardRoute" />', $app);

        $this->assertStringContainsString("api<DashboardPayload>('/api/v1/dashboard')", $dashboard);
        $this->assertStringContainsString('Kursy wymagające uwagi', $dashboard);
        $this->assertStringContainsString('attention-no-upcoming', $dashboard);
        $this->assertStringContainsString('attention-unfinished', $dashboard);
        $this->assertStringContainsString('attention-no-attendance', $dashboard);
        $this->assertStringContainsString('attention-exams-outstanding', $dashboard);
        $this->assertStringContainsString('attention-exam-evidence-unavailable', $dashboard);
        $this->assertStringContainsString('attention-profile-review', $dashboard);
        $this->assertStringContainsString('retryCourseAttention', $dashboard);
        $this->assertStringContainsString('Niedostępne', $dashboard);
        $this->assertStringContainsString('data.course_attention.as_of', $dashboard);
        $this->assertStringContainsString('Aktywne licencje', $dashboard);
        $this->assertStringContainsString('Dostępne licencje', $dashboard);
        $this->assertStringContainsString('Dostępne egzaminy', $dashboard);
        $this->assertStringContainsString('Powiadomienia', $dashboard);
        $this->assertStringContainsString("api<NotificationList>('/api/v1/notifications?per_page=20')", $dashboard);
        $settings = file_get_contents(resource_path('js/modules/OrganizationSettings/SettingsWorkspace.vue'));
        $this->assertIsString($settings);
        $this->assertStringContainsString('notificationPreferences.schedule_changed', $settings);
        $this->assertStringContainsString('calendar-schedule-notification-preference', $settings);
        $this->assertStringContainsString("'/api/v1/notifications/' + encodeURIComponent(item.id) + '/read'", $dashboard);
        $this->assertStringContainsString('markNotificationRead(item)', $dashboard);
        $this->assertStringContainsString('Oznacz jako przeczytane', $dashboard);
        $this->assertStringContainsString('Ostatnia aktywność OSK', $dashboard);
        $this->assertStringContainsString('Pełny kalendarz', $dashboard);
        $this->assertStringContainsString('aria-labelledby="dashboard-page-title"', $dashboard);
        $this->assertStringContainsString('id="dashboard-page-title"', $dashboard);
        $this->assertStringContainsString('href="/kalendarz?action=create"', $dashboard);
        $this->assertStringContainsString("setCalendarView('month')", $dashboard);
        $this->assertStringContainsString("setCalendarView('week')", $dashboard);
        $this->assertStringContainsString("setCalendarView('day')", $dashboard);
        $this->assertStringContainsString('/api/v1/calendar/events?', $dashboard);

        $this->assertStringNotContainsString('15</strong>', $dashboard);
        $this->assertStringNotContainsString('93</strong>', $dashboard);
        $this->assertStringNotContainsString('160</strong>', $dashboard);
    }
}
