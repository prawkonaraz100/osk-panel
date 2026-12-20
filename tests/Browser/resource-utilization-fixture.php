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
    || config('database.connections.pgsql.database') !== 'osk_panel') {
    throw new RuntimeException('Resource utilization fixture requires the isolated local browser runtime.');
}

$email = $argv[1] ?? '';
if ($email !== 'browser-calendar-resource-utilization@example.test') {
    throw new RuntimeException('Synthetic resource utilization owner required.');
}

$membership = DB::table('organization_memberships as m')
    ->join('auth_login_identifiers as i', 'i.user_id', '=', 'm.user_id')
    ->where('i.identifier_normalized', $email)
    ->whereNull('i.revoked_at')
    ->where('m.is_owner', true)
    ->where('m.status', 'active')
    ->sole(['m.id', 'm.organization_id']);

DB::transaction(function () use ($membership): void {
    FoundationSchema::grant((string) $membership->id, 'calendar.resource_utilization.view', ['organization']);
    FoundationSchema::grant((string) $membership->id, 'calendar.book_for_student', ['organization']);
});

echo "BROWSER_RESOURCE_UTILIZATION_FIXTURE=PASS\n";
