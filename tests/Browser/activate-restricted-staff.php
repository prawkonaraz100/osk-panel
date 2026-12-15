<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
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
    throw new RuntimeException('Restricted staff activation requires the isolated browser test runtime.');
}

// Password is supplied on stdin and never printed or included in command arguments.
$password = stream_get_contents(STDIN);
if (! is_string($password) || preg_match('/\AAa1![a-f0-9]{36}\z/', $password) !== 1) {
    throw new RuntimeException('Expected an ephemeral synthetic test password.');
}

DB::transaction(function () use ($password): void {
    $members = DB::table('organization_memberships as m')
        ->join('organizations as o', 'o.id', '=', 'm.organization_id')
        ->join('users as u', 'u.id', '=', 'm.user_id')
        ->join('auth_login_identifiers as i', 'i.user_id', '=', 'u.id')
        ->join('staff_membership_links as l', function ($join): void {
            $join->on('l.organization_membership_id', '=', 'm.id')
                ->on('l.organization_id', '=', 'm.organization_id');
        })
        ->join('staff_profiles as s', function ($join): void {
            $join->on('s.id', '=', 'l.staff_profile_id')
                ->on('s.organization_id', '=', 'm.organization_id');
        })
        ->where('o.name', 'OSK isolation-b')
        ->where('i.identifier_normalized', 'browser-isolation-reader@example.test')
        ->where('s.email_normalized', 'browser-isolation-reader@example.test')
        ->whereNull('i.revoked_at')
        ->whereNull('l.unlinked_at')
        ->whereNull('s.archived_at')
        ->where('u.status', 'pending_activation')
        ->whereNull('u.password_hash')
        ->where('m.status', 'suspended')
        ->where('m.is_owner', false)
        ->select(['m.id as membership_id', 'm.user_id', 'm.version', 'm.authorization_version'])
        ->lockForUpdate()
        ->get();

    if ($members->count() !== 1) {
        throw new RuntimeException('Expected exactly one pending synthetic non-owner staff account.');
    }

    $member = $members->first();
    $permissions = DB::table('membership_permissions')
        ->where('membership_id', $member->membership_id)
        ->where('granted', true)
        ->orderBy('permission_code')
        ->pluck('permission_code')
        ->all();
    $scopes = DB::table('membership_permission_scopes')
        ->where('membership_id', $member->membership_id)
        ->get(['permission_code', 'scope_code']);
    if ($permissions !== ['locations.view', 'sales_leads.view']
        || $scopes->count() !== 2
        || $scopes->contains(static fn ($scope): bool => $scope->permission_code === 'locations.view' && $scope->scope_code === 'organization') === false
        || $scopes->contains(static fn ($scope): bool => $scope->permission_code === 'sales_leads.view' && $scope->scope_code === 'organization') === false
        || DB::table('organization_memberships')->where('user_id', $member->user_id)->count() !== 1
        || DB::table('auth_sessions')->where('user_id', $member->user_id)->exists()
        || DB::table('user_password_management')->where('user_id', $member->user_id)->exists()) {
        throw new RuntimeException('Unexpected synthetic reader authorization state or explicit CRM grant.');
    }

    // Only simulate the unavailable invitation/activation step in test setup.
    // The owner used the real staff permission editor; never alter its decisions.
    DB::table('users')->where('id', $member->user_id)->update([
        'password_hash' => Hash::make($password),
        'status' => 'active',
        'updated_at' => now(),
    ]);
    DB::table('user_password_management')->insert([
        'user_id' => $member->user_id,
        'management_mode' => 'self_service',
        'managing_organization_id' => null,
        'credential_version' => 1,
        'password_changed_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('organization_memberships')->where('id', $member->membership_id)->update([
        'status' => 'active',
        'version' => (int) $member->version + 1,
        'authorization_version' => (int) $member->authorization_version + 1,
        'updated_at' => now(),
    ]);
});

echo "BROWSER_RESTRICTED_ACTIVATION=PASS\n";
