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
    || config('calendar_worktime.enabled') !== true) {
    throw new RuntimeException('Worktime fixture requires the isolated local browser runtime and explicit global test kill switch.');
}

$email = $argv[1] ?? '';
if (preg_match('/\Abrowser-worktime-[a-f0-9]{12}@example\.test\z/', $email) !== 1) {
    throw new RuntimeException('Synthetic worktime owner required.');
}

$membership = DB::table('organization_memberships as m')
    ->join('auth_login_identifiers as i', 'i.user_id', '=', 'm.user_id')
    ->where('i.identifier_normalized', $email)
    ->whereNull('i.revoked_at')
    ->where('m.is_owner', true)
    ->where('m.status', 'active')
    ->sole(['m.id', 'm.organization_id']);

DB::transaction(function () use ($membership): void {
    foreach (['worktime.view.organization', 'worktime.manage'] as $permission) {
        FoundationSchema::grant((string) $membership->id, $permission, ['organization']);
    }

    DB::table('organizations')->where('id', $membership->organization_id)->update([
        'timezone' => 'Europe/Warsaw',
    ]);

    $settings = DB::table('organization_settings')->where('organization_id', $membership->organization_id)->lockForUpdate()->first();
    if ($settings === null) {
        throw new RuntimeException('Synthetic organization settings are required.');
    }
    $preferences = json_decode((string) ($settings->preferences ?? '{}'), true);
    if (! is_array($preferences)) {
        $preferences = [];
    }
    $preferences['calendar_worktime'] = ['enabled' => true];
    DB::table('organization_settings')->where('organization_id', $membership->organization_id)->update([
        'preferences' => json_encode($preferences, JSON_THROW_ON_ERROR),
        'version' => (int) $settings->version + 1,
        'updated_at' => now(),
    ]);
});

echo "BROWSER_WORKTIME_FIXTURE=PASS\n";
