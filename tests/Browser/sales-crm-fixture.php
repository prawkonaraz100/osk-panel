<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
    throw new RuntimeException('Sales fixture requires isolated browser runtime.');
}

$email = $argv[1] ?? '';
if (preg_match('/\Abrowser-sales-crm-[a-f0-9]{12}@example\.test\z/', $email) !== 1) {
    throw new RuntimeException('Synthetic owner required.');
}
FoundationSchema::ensurePrivacyMigrated();
$membership = DB::table('organization_memberships as m')
    ->join('auth_login_identifiers as i', 'i.user_id', '=', 'm.user_id')
    ->where('i.identifier_normalized', $email)
    ->whereNull('i.revoked_at')
    ->where('m.is_owner', true)
    ->where('m.status', 'active')
    ->sole(['m.id', 'm.organization_id']);
$argumentOffset = 2;
if (($argv[2] ?? '') === 'change-authorization-version') {
    DB::table('organization_memberships')->where('id', $membership->id)->increment('authorization_version');

    exit(0);
}
if (str_starts_with((string) ($argv[2] ?? ''), 'set-timezone=')) {
    $timezone = substr((string) $argv[2], strlen('set-timezone='));
    if (! in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
        throw new RuntimeException('An IANA timezone is required.');
    }
    DB::table('organizations')->where('id', $membership->organization_id)->update(['timezone' => $timezone]);
    $argumentOffset = 3;
} elseif (($argv[2] ?? '') === 'revoke-students-edit') {
    $argumentOffset = 3;
}
DB::transaction(function () use ($membership): void {
    foreach (['sales_leads.view', 'sales_leads.create', 'sales_leads.edit', 'sales_leads.assign', 'sales_leads.transition', 'sales_leads.convert', 'sales_leads.archive', 'sales_leads.privacy.manage', 'sales_leads.consent.manage', 'sales_lead_tasks.view', 'sales_lead_tasks.manage', 'students.edit', 'training_sessions.create', 'courses.create'] as $permission) {
        FoundationSchema::grant((string) $membership->id, $permission, ['organization']);
    }
    DB::table('locations')->insert([
        'id' => (string) Str::uuid7(),
        'organization_id' => (string) $membership->organization_id,
        'type_code' => 'branch',
        'name' => 'Oddział CRM',
        'street_and_number' => 'Testowa 1',
        'postal_code' => '00-001',
        'city_reference' => null,
        'city_name' => 'Warszawa',
        'voivodeship_name' => null,
        'archived_at' => null,
        'archived_by_user_id' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
});

if (($argv[2] ?? '') === 'revoke-students-edit') {
    DB::table('membership_permission_scopes')
        ->where('membership_id', $membership->id)
        ->where('permission_code', 'students.edit')
        ->delete();
    DB::table('membership_permissions')
        ->where('membership_id', $membership->id)
        ->where('permission_code', 'students.edit')
        ->delete();
}

$timestampArguments = array_slice($argv, $argumentOffset);
if (count($timestampArguments) % 2 !== 0) {
    throw new RuntimeException('Lead timestamp fixture requires ID/date pairs.');
}
foreach (array_chunk($timestampArguments, 2) as [$leadId, $timestamp]) {
    if (! Str::isUuid($leadId)) {
        throw new RuntimeException('Synthetic lead ID required.');
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $timestamp, new DateTimeZone('UTC'));
    $dateErrors = DateTimeImmutable::getLastErrors();
    if ($date === false || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))) {
        throw new RuntimeException('Synthetic lead timestamp must use Y-m-d H:i:s.');
    }
    $updated = DB::table('sales_leads')
        ->where('organization_id', (string) $membership->organization_id)
        ->where('id', $leadId)
        ->update(['created_at' => $date->format('Y-m-d H:i:sP')]);
    if ($updated !== 1) {
        throw new RuntimeException('Synthetic lead was not found in the owner organization.');
    }
}
