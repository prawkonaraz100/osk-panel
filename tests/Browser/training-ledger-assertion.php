<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (PHP_SAPI !== 'cli' || getenv('OSK_BROWSER_E2E') !== '1' || $app->environment('local') !== true
    || config('database.default') !== 'pgsql'
    || config('database.connections.pgsql.host') !== '127.0.0.1'
    || config('database.connections.pgsql.database') !== 'osk_panel'
    || config('sample_data.enabled') !== true) {
    throw new RuntimeException('Training ledger assertion requires isolated browser runtime.');
}

$email = $argv[1] ?? '';
$sessionId = $argv[2] ?? '';
$expectedCredits = $argv[3] ?? '';
if (preg_match('/\Abrowser-[a-z0-9-]+@example\.test\z/', $email) !== 1
    || preg_match('/\A[0-9a-f-]{36}\z/i', $sessionId) !== 1
    || $expectedCredits !== '1') {
    throw new RuntimeException('Synthetic owner, session UUID and expected credit count required.');
}

$membership = DB::table('organization_memberships as m')
    ->join('auth_login_identifiers as i', 'i.user_id', '=', 'm.user_id')
    ->where('i.identifier_normalized', $email)
    ->whereNull('i.revoked_at')
    ->where('m.is_owner', true)
    ->where('m.status', 'active')
    ->sole(['m.organization_id']);

$session = DB::table('training_sessions')
    ->where('organization_id', $membership->organization_id)
    ->where('id', $sessionId)
    ->sole();

$attendance = DB::table('training_session_attendance')
    ->where('organization_id', $membership->organization_id)
    ->where('training_session_id', $sessionId)
    ->get();
$credits = DB::table('training_hour_ledger_entries')
    ->where('organization_id', $membership->organization_id)
    ->where('training_session_id', $sessionId)
    ->where('entry_type', 'credit')
    ->get();

if ($session->status !== 'completed' || $attendance->count() !== 1
    || $attendance[0]->status !== 'present'
    || $attendance[0]->confirmed_at === null
    || $attendance[0]->confirmed_by_user_id === null
    || $credits->count() !== 1
    || (int) $credits[0]->minutes !== 60
    || $credits[0]->training_part !== 'practical') {
    throw new RuntimeException('Completed practical lesson must have exactly one verified attendance and one 60-minute practical credit.');
}

echo "BROWSER_TRAINING_LEDGER_ASSERTION=PASS\n";
