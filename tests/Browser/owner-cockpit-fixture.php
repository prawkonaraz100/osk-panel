<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\FoundationSchema;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (PHP_SAPI !== 'cli'
    || getenv('OSK_BROWSER_E2E') !== '1'
    || $app->environment('local') !== true
    || config('database.default') !== 'pgsql'
    || config('database.connections.pgsql.host') !== '127.0.0.1'
    || config('database.connections.pgsql.database') !== 'osk_panel'
    || config('sample_data.enabled') !== true) {
    throw new RuntimeException('Owner cockpit fixture requires isolated browser runtime.');
}

$email = $argv[1] ?? '';
if (preg_match('/\Abrowser-owner-cockpit-[a-f0-9]{12}@example\.test\z/', $email) !== 1) {
    throw new RuntimeException('Synthetic owner required.');
}
$membership = DB::table('organization_memberships as m')
    ->join('auth_login_identifiers as i', 'i.user_id', '=', 'm.user_id')
    ->where('i.identifier_normalized', $email)
    ->whereNull('i.revoked_at')
    ->where('m.is_owner', true)
    ->where('m.status', 'active')
    ->sole(['m.id', 'm.organization_id']);

DB::transaction(function () use ($membership): void {
    DB::table('organization_feature_access')->updateOrInsert(
        ['organization_id' => (string) $membership->organization_id, 'feature_code' => 'sales_crm'],
        ['enabled' => true, 'version' => 1, 'created_at' => now(), 'updated_at' => now()],
    );
    foreach (['sales_leads.view', 'sales_lead_tasks.view', 'student_finance.view', 'organization_expenses.view', 'owner_cockpit.capacity.view', 'owner_cockpit.training_outcomes.view', 'owner_cockpit.receivables.view', 'owner_cockpit.course_costs.view'] as $permission) {
        FoundationSchema::grant((string) $membership->id, $permission, ['organization']);
    }
});
echo "BROWSER_OWNER_COCKPIT_GRANTS=PASS\n";
