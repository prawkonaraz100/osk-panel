<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class OrganizationFinancialReportsUiContractTest extends TestCase
{
    public function test_financial_reports_workspace_uses_the_organization_scoped_cash_report_contract(): void
    {
        $root = dirname(__DIR__, 2);
        $app = file_get_contents($root.'/resources/js/App.vue');
        $routes = file_get_contents($root.'/routes/web.php');
        $workspace = file_get_contents($root.'/resources/js/modules/OrganizationFinancialReports/OrganizationFinancialReportsWorkspace.vue');

        $this->assertIsString($app);
        $this->assertIsString($routes);
        $this->assertIsString($workspace);

        $this->assertStringContainsString("const isOrganizationFinancialReportsRoute = window.location.pathname === '/raporty-finansowe'", $app);
        $this->assertStringContainsString('<OrganizationFinancialReportsWorkspace v-else-if="isOrganizationFinancialReportsRoute" />', $app);
        $this->assertStringContainsString("Route::view('/raporty-finansowe', 'app');", $routes);

        $this->assertStringContainsString("api<Report>('/api/v1/organization/financial-report?'", $workspace);
        $this->assertStringContainsString('from: period.value.from, to: period.value.to', $workspace);
        $this->assertStringContainsString('Zakres raportu nie może przekraczać 731 dni.', $workspace);
        $this->assertStringContainsString('Nie masz uprawnień do wyświetlenia raportów finansowych tej szkoły.', $workspace);
        $this->assertStringContainsString('data-testid="report-received"', $workspace);
        $this->assertStringContainsString('data-testid="report-expenses"', $workspace);
        $this->assertStringContainsString('data-testid="report-net"', $workspace);
        $this->assertStringContainsString('data-testid="monthly-chart"', $workspace);
        $this->assertStringContainsString('data-testid="category-breakdown"', $workspace);
        $this->assertStringContainsString('function exportCsv(): void', $workspace);
        $this->assertStringContainsString('anchor.download = \'raport-finansowy-osk-\'', $workspace);
        $this->assertStringContainsString('nie rachunek zysków i strat', $workspace);
    }
}
