<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\FoundationSchema;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (PHP_SAPI !== 'cli' || getenv('OSK_BROWSER_E2E') !== '1' || $app->environment('local') !== true
    || config('database.default') !== 'pgsql'
    || config('database.connections.pgsql.host') !== '127.0.0.1'
    || config('database.connections.pgsql.database') !== 'osk_panel'
    || config('sample_data.enabled') !== true) {
    throw new RuntimeException('Group attendance fixture requires isolated browser runtime.');
}

$email = $argv[1] ?? '';
if (preg_match('/\Abrowser-[a-z0-9-]+@example\.test\z/i', $email) !== 1) {
    throw new RuntimeException('Synthetic owner required.');
}

$membership = DB::table('organization_memberships as m')
    ->join('auth_login_identifiers as i', 'i.user_id', '=', 'm.user_id')
    ->where('i.identifier_normalized', strtolower($email))
    ->whereNull('i.revoked_at')
    ->where('m.is_owner', true)
    ->where('m.status', 'active')
    ->sole(['m.id']);

DB::transaction(function () use ($membership): void {
    foreach ([
        'group_training_sessions.view',
        'group_training_sessions.create',
        'group_training_sessions.attendance',
        'group_training_sessions.correct_attendance',
        'group_training_sessions.view_debt',
    ] as $permission) {
        FoundationSchema::grant((string) $membership->id, $permission, ['organization']);
    }
});

echo "BROWSER_GROUP_ATTENDANCE_GRANTS=PASS\n";
