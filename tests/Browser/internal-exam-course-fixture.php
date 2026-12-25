<?php

declare(strict_types=1);

use App\Modules\InternalExams\ExamStationCredentialService;
use App\Modules\ResourcesCore\StaffService;
use App\Modules\StudentsCourses\CourseEnrollmentService;
use App\Modules\StudentsCourses\StudentService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;

// This fixture is a machine-readable subprocess protocol. Capture all framework
// and application console output (including ANSI-formatted bootstrap messages)
// so stdout can contain exactly one JSON document.
ob_start();
ini_set('display_errors', 'stderr');

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (PHP_SAPI !== 'cli' || getenv('OSK_BROWSER_E2E') !== '1' || $app->environment('local') !== true
    || config('database.default') !== 'pgsql'
    || config('database.connections.pgsql.host') !== '127.0.0.1'
    || config('database.connections.pgsql.database') !== 'osk_panel'
    || config('sample_data.enabled') !== true) {
    throw new RuntimeException('Internal exam fixture requires isolated browser runtime.');
}

$email = $argv[1] ?? '';
if (preg_match('/\Abrowser-exams-[a-f0-9]{12}@example\.test\z/', $email) !== 1) {
    throw new RuntimeException('Synthetic browser owner required.');
}

$membership = DB::table('organization_memberships as m')
    ->join('auth_login_identifiers as i', 'i.user_id', '=', 'm.user_id')
    ->where('i.identifier_normalized', $email)
    ->whereNull('i.revoked_at')
    ->where('m.is_owner', true)
    ->where('m.status', 'active')
    ->sole(['m.id', 'm.organization_id', 'm.user_id']);

$permissions = [
    'students.view', 'students.create', 'students.edit',
    'courses.view', 'courses.create', 'courses.edit', 'courses.stage.change', 'course_requirements.correct',
    'external_training.recognize', 'training_hours.correct', 'training_sessions.view',
    'staff.view', 'staff.create', 'exams.view', 'exams.generate', 'exams.start.local', 'exams.results.view',
    'exams.stations.view', 'exams.stations.manage',
];
DB::transaction(function () use ($membership, $permissions): void {
    foreach ($permissions as $permission) {
        FoundationSchema::grant((string) $membership->id, $permission, ['organization']);
    }
});

$sessionId = DB::table('auth_sessions')
    ->where('user_id', $membership->user_id)
    ->orderByDesc('created_at')
    ->value('id');
if (! is_string($sessionId) || $sessionId === '') {
    throw new RuntimeException('Authenticated browser owner session required.');
}

$suffix = bin2hex(random_bytes(6));
// Keep this isolated acceptance definition distinct from the shared sample catalog.
$languageCode = 'pl-x-'.substr($suffix, 0, 8);
$student = app(StudentService::class)->create($sessionId, [
    'first_name' => 'Maria',
    'last_name' => 'Egzaminy '.$suffix,
    'contact_email' => 'student-exams-'.$suffix.'@example.test',
    'pesel' => null,
    'no_pesel' => true,
    'birth_date' => '1999-05-17',
], (string) Str::uuid7());

$instructor = app(StaffService::class)->create($sessionId, [
    'email' => 'exam-instructor-'.$suffix.'@example.test',
    'first_name' => 'Jan',
    'last_name' => 'Instruktor',
    'staff_type_codes' => ['Instructor'],
    'category_ids' => [],
    'location_ids' => [],
], (string) Str::uuid7());

$course = app(CourseEnrollmentService::class)->create($sessionId, $student['id'], [
    'training_type' => 'basic',
    'driving_category_code' => 'B',
    'pkk_number' => 'LOCAL-EXAM-'.$suffix,
    'started_at' => '2026-12-20T08:00:00+01:00',
    'declared_theory_minutes' => 0,
    'declared_practical_minutes' => 0,
    'recognized_external_theory_minutes' => 0,
    'recognized_external_practical_minutes' => 0,
    'lead_instructor_id' => $instructor['id'],
    'location_id' => null,
], (string) Str::uuid7());

$revision = DB::table('course_enrollments')->where('id', $course['id'])->value('requirements_revision');
$updated = DB::table('training_requirement_profiles')
    ->where('organization_id', $membership->organization_id)
    ->where('course_enrollment_id', $course['id'])
    ->where('requirements_revision', $revision)
    ->whereNull('superseded_at')
    ->update([
        'theory_training_required' => false,
        'minimum_theory_minutes' => 0,
        'internal_theory_exam_required' => true,
        'practical_training_required' => false,
        'minimum_practical_minutes' => 0,
        'internal_practical_exam_required' => true,
    ]);
if ($updated !== 1) {
    throw new RuntimeException('Expected exactly one current training requirement profile.');
}

$categoryId = (string) DB::table('driving_categories')->where('code', 'B')->value('id');
$now = now()->subMinute();
foreach (['theory', 'practical'] as $part) {
    DB::table('internal_exam_capabilities')->insert([
        'id' => (string) Str::uuid7(),
        'driving_category_id' => $categoryId,
        'exam_part' => $part,
        'language_code' => $languageCode,
        'enabled_at' => $now,
        'disabled_at' => null,
        'source_reference' => 'browser-e2e-internal-exam-fixture',
        'created_at' => $now,
    ]);

    $composition = [
        'questions' => [
            [
                'group' => 'basic',
                'source_question_identifier' => 'browser-'.$part.'-q1-'.$suffix,
                'source_question_revision_identifier' => 'v1',
                'question_snapshot_schema_version' => 1,
                'question_snapshot' => [
                    'text' => 'Pytanie testowe '.$part.' 1',
                    'answer_type' => 'single',
                    'ordered_answer_options' => ['A', 'B'],
                    'correct_answer' => 'A',
                    'category_context' => 'B',
                ],
                'max_points' => 3,
            ],
            [
                'group' => 'specialized',
                'source_question_identifier' => 'browser-'.$part.'-q2-'.$suffix,
                'source_question_revision_identifier' => 'v1',
                'question_snapshot_schema_version' => 1,
                'question_snapshot' => [
                    'text' => 'Pytanie testowe '.$part.' 2',
                    'answer_type' => 'boolean',
                    'ordered_answer_options' => [true, false],
                    'correct_answer' => true,
                    'category_context' => 'B',
                ],
                'max_points' => 2,
            ],
        ],
    ];
    $scoring = [
        'question_scoring' => 'all_or_nothing',
        'pass_rule' => 'minimum_score',
        'pass_threshold' => 4,
    ];
    $definitionId = (string) Str::uuid7();
    DB::table('internal_exam_definitions')->insert([
        'id' => $definitionId,
        'driving_category_id' => $categoryId,
        'exam_part' => $part,
        'language_code' => $languageCode,
        'engine_kind' => 'question_test',
        'definition_version' => 'browser-'.$suffix.'-v1',
        'definition_schema_version' => 1,
        'composition_snapshot' => json_encode($composition, JSON_THROW_ON_ERROR),
        'scoring_policy_snapshot' => json_encode($scoring, JSON_THROW_ON_ERROR),
        'definition_content_hash' => hash('sha256', json_encode([$composition, $scoring], JSON_THROW_ON_ERROR)),
        'published_at' => $now,
        'retired_at' => null,
        'created_at' => $now,
    ]);
}

DB::transaction(function () use ($membership, $now): void {
    // The database enforces inventory/ledger equivalence with deferred
    // constraint triggers. Create each unit and its first ledger event in the
    // same transaction so the invariant is checked only after both exist.
    for ($unit = 0; $unit < 4; $unit++) {
        $inventoryId = (string) Str::uuid7();
        DB::table('internal_exam_inventory_entries')->insert([
            'id' => $inventoryId,
            'organization_id' => $membership->organization_id,
            'source_type' => 'free',
            'source_order_item_id' => null,
            'source_adjustment_id' => null,
            'current_state' => 'available',
            'created_at' => $now,
        ]);
        DB::table('internal_exam_inventory_ledger_entries')->insert([
            'id' => (string) Str::uuid7(),
            'organization_id' => $membership->organization_id,
            'internal_exam_inventory_entry_id' => $inventoryId,
            'internal_exam_reservation_id' => null,
            'internal_exam_attempt_id' => null,
            'internal_exam_inventory_adjustment_id' => null,
            'event_sequence' => 1,
            'event_type' => 'unit_granted',
            'available_delta' => 1,
            'actor_user_id' => $membership->user_id,
            'reason' => 'isolated browser exam acceptance fixture',
            'occurred_at' => $now,
            'created_at' => $now,
        ]);
    }
});

$stationId = (string) Str::uuid7();
DB::table('exam_stations')->insert([
    'id' => $stationId,
    'organization_id' => $membership->organization_id,
    'administrative_status' => 'enabled',
    'last_authenticated_heartbeat_at' => null,
    'created_at' => $now,
    'updated_at' => $now,
]);
$issued = app(ExamStationCredentialService::class)->issue(
    (string) $membership->organization_id,
    $stationId,
    (string) $membership->user_id,
    CarbonImmutable::instance($now),
);

$protocol = json_encode([
    'student_id' => $student['id'],
    'course_id' => $course['id'],
    'station_id' => $stationId,
    'station_credential' => $issued['raw_credential'],
    'student_name' => $student['first_name'].' '.$student['last_name'],
    'owner_email' => $email,
    'language_code' => $languageCode,
], JSON_THROW_ON_ERROR);

$consoleOutput = ob_get_clean();
if ($consoleOutput !== false && $consoleOutput !== '') {
    fwrite(STDERR, $consoleOutput);
}

// The browser runner invokes this fixture with fd 1 redirected to stderr and
// fd 3 duplicated from the original stdout pipe. This keeps even direct
// Symfony Console writes on stderr while reserving stdout exclusively for JSON.
$protocolOutput = fopen('php://fd/3', 'wb');
if ($protocolOutput === false) {
    throw new RuntimeException('Fixture JSON protocol output stream is unavailable.');
}
fwrite($protocolOutput, $protocol."\n");
fclose($protocolOutput);
