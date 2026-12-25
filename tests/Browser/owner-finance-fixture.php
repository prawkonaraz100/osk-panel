<?php

declare(strict_types=1);

use App\Modules\ResourcesCore\StaffService;
use App\Modules\StudentsCourses\CourseEnrollmentService;
use App\Modules\StudentsCourses\StudentService;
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
    throw new RuntimeException('Finance fixture requires isolated browser runtime.');
}

$email = $argv[1] ?? '';
if (preg_match('/\Abrowser-[a-z0-9-]+@example\.test\z/', $email) !== 1) {
    throw new RuntimeException('Synthetic owner required.');
}

$membership = DB::table('organization_memberships as m')
    ->join('auth_login_identifiers as i', 'i.user_id', '=', 'm.user_id')
    ->where('i.identifier_normalized', $email)
    ->whereNull('i.revoked_at')
    ->where('m.is_owner', true)
    ->where('m.status', 'active')
    ->sole(['m.id', 'm.organization_id', 'm.user_id']);

$includeCourse = getenv('BROWSER_FINANCE_INCLUDE_COURSE_ID') === '1';
$permissions = ['student_finance.view', 'organization_expenses.view'];
if ($includeCourse) {
    $permissions = array_merge($permissions, [
        'organization_expenses.manage', 'courses.view', 'students.create', 'courses.create', 'staff.create',
    ]);
}

DB::transaction(function () use ($membership, $permissions): void {
    foreach ($permissions as $permission) {
        FoundationSchema::grant((string) $membership->id, $permission, ['organization']);
    }
});

echo "BROWSER_FINANCE_GRANTS=PASS\n";
if (! $includeCourse) {
    exit(0);
}

$sessionId = DB::table('auth_sessions')->where('user_id', $membership->user_id)->orderByDesc('created_at')->value('id');
if (! is_string($sessionId) || $sessionId === '') {
    throw new RuntimeException('Authenticated browser owner session required.');
}
$student = app(StudentService::class)->create($sessionId, [
    'first_name' => 'Anna', 'last_name' => 'Browserowa', 'pesel' => '02070803628', 'no_pesel' => false,
], (string) Str::uuid7());
$instructor = app(StaffService::class)->create($sessionId, [
    'email' => 'browser-instructor.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
    'first_name' => 'Jan', 'last_name' => 'Instruktor', 'staff_type_codes' => ['Instructor'],
    'category_ids' => [], 'location_ids' => [],
], (string) Str::uuid7());
$course = app(CourseEnrollmentService::class)->create($sessionId, $student['id'], [
    'training_type' => 'basic', 'driving_category_code' => 'B',
    'pkk_number' => 'PKK-'.str_replace('-', '', (string) Str::uuid7()),
    'started_at' => '2026-09-11T08:00:00+02:00', 'declared_theory_minutes' => 0,
    'declared_practical_minutes' => 0, 'recognized_external_theory_minutes' => 0,
    'recognized_external_practical_minutes' => 0, 'lead_instructor_id' => $instructor['id'], 'location_id' => null,
], (string) Str::uuid7());
echo 'BROWSER_FINANCE_STUDENT_ID='.$student['id']."\n";
echo 'BROWSER_FINANCE_COURSE_ID='.$course['id']."\n";
