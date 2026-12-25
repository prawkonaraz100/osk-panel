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
    throw new RuntimeException('Internal exam assertion requires isolated browser runtime.');
}

$email = $argv[1] ?? '';
$courseId = $argv[2] ?? '';
if (preg_match('/\Abrowser-exams-[a-f0-9]{12}@example\.test\z/', $email) !== 1
    || preg_match('/\A[0-9a-f-]{36}\z/i', $courseId) !== 1) {
    throw new RuntimeException('Synthetic owner and course UUID required.');
}

$membership = DB::table('organization_memberships as m')
    ->join('auth_login_identifiers as i', 'i.user_id', '=', 'm.user_id')
    ->where('i.identifier_normalized', $email)
    ->whereNull('i.revoked_at')
    ->where('m.is_owner', true)
    ->where('m.status', 'active')
    ->sole(['m.organization_id']);

$course = DB::table('course_enrollments')
    ->where('organization_id', $membership->organization_id)
    ->where('id', $courseId)
    ->sole();

$attempts = DB::table('internal_exam_attempts')
    ->where('organization_id', $membership->organization_id)
    ->where('course_enrollment_id', $courseId)
    ->orderBy('course_attempt_sequence')
    ->get();
if ($attempts->count() !== 4
    || $attempts->where('exam_part', 'theory')->count() !== 2
    || $attempts->where('exam_part', 'practical')->count() !== 2
    || $attempts->where('status', 'failed')->count() !== 2
    || $attempts->where('status', 'passed')->count() !== 2
    || $course->training_stage !== 'training_completed') {
    throw new RuntimeException('Expected two failed and two passed exam attempts with an explicitly completed course stage.');
}

foreach (['theory', 'practical'] as $part) {
    $partAttempts = $attempts->where('exam_part', $part);
    if ($partAttempts->where('status', 'failed')->count() !== 1
        || $partAttempts->where('status', 'passed')->count() !== 1) {
        throw new RuntimeException('Each required exam part must retain one failed and one passed attempt.');
    }
}

$attemptIds = $attempts->pluck('id')->all();
if (DB::table('internal_exam_results')
    ->where('organization_id', $membership->organization_id)
    ->whereIn('internal_exam_attempt_id', $attemptIds)
    ->count() !== 4
    || DB::table('internal_exam_reservations')
        ->where('organization_id', $membership->organization_id)
        ->whereIn('internal_exam_attempt_id', $attemptIds)
        ->where('status', 'consumed')
        ->count() !== 4
    || DB::table('internal_exam_inventory_ledger_entries')
        ->where('organization_id', $membership->organization_id)
        ->whereIn('internal_exam_attempt_id', $attemptIds)
        ->where('event_type', 'unit_consumed')
        ->count() !== 4) {
    throw new RuntimeException('Each attempt must have exactly one immutable result, consumed reservation and inventory consumption event.');
}

$profile = DB::table('training_requirement_profiles')
    ->where('organization_id', $membership->organization_id)
    ->where('course_enrollment_id', $courseId)
    ->where('requirements_revision', $course->requirements_revision)
    ->whereNull('superseded_at')
    ->sole();
if (! $profile->internal_theory_exam_required || ! $profile->internal_practical_exam_required) {
    throw new RuntimeException('The completed course must retain both required internal exam parts.');
}

echo "BROWSER_INTERNAL_EXAM_COURSE_ASSERTION=PASS\n";
