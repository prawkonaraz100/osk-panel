<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (PHP_SAPI !== 'cli'
    || getenv('OSK_BROWSER_E2E') !== '1'
    || $app->environment('local') !== true
    || config('database.default') !== 'pgsql'
    || config('database.connections.pgsql.host') !== '127.0.0.1'
    || config('database.connections.pgsql.database') !== 'osk_panel'
    || config('sample_data.enabled') !== true
    || Schema::hasTable('migrations') === false) {
    throw new RuntimeException('Reset eligibility fixture requires the isolated browser test runtime.');
}

DB::transaction(function (): void {
    $identifiers = DB::table('auth_login_identifiers as i')
        ->join('users as u', 'u.id', '=', 'i.user_id')
        ->join('user_password_management as p', 'p.user_id', '=', 'i.user_id')
        ->join('organization_memberships as m', 'm.user_id', '=', 'i.user_id')
        ->join('organizations as o', 'o.id', '=', 'm.organization_id')
        ->where('i.identifier_normalized', 'browser-reset-owner@example.test')
        ->where('i.identifier_type', 'email')
        ->where('i.is_primary_for_type', true)
        ->whereNull('i.revoked_at')
        ->whereNull('i.verified_at')
        ->where('u.status', 'active')
        ->where('p.management_mode', 'self_service')
        ->where('p.credential_version', 1)
        ->where('m.is_owner', true)
        ->where('m.status', 'active')
        ->where('o.name', 'OSK browser-reset-owner')
        ->select('i.id')
        ->get();
    if ($identifiers->count() !== 1) {
        throw new RuntimeException('Expected exactly one newly registered synthetic reset owner.');
    }
    $count = DB::table('auth_login_identifiers')->where('id', $identifiers->first()->id)
        ->whereNull('verified_at')->update(['verified_at' => now()]);
    if ($count !== 1) {
        throw new RuntimeException('Synthetic reset eligibility fixture was not applied.');
    }
});

echo "BROWSER_RESET_ELIGIBILITY=PASS\n";
