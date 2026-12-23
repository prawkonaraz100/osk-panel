<?php

declare(strict_types=1);

// Keep the fixture's stdout a strict machine-readable JSON channel. Laravel or
// service bootstrapping may emit console decoration; diagnostics remain on stderr.
ob_start();

use App\Modules\CalendarTraining\AvailabilitySlotService;
use App\Modules\CalendarTraining\LearnerSlotPublicationService;
use App\Modules\CalendarTraining\TrainingSessionService;
use App\Modules\LearningAccess\LearningAccountService;
use App\Modules\ResourcesCore\StaffService;
use App\Modules\StudentsCourses\CourseEnrollmentService;
use App\Modules\StudentsCourses\StudentService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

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
    || config('learner_booking.enabled') !== true
    || Schema::hasTable('migrations') === false) {
    throw new RuntimeException('Learner booking fixture requires the isolated browser test runtime.');
}

$ownerEmail = $argv[1] ?? '';
if (is_string($ownerEmail) === false || preg_match('/\Abrowser-learner-booking-[a-f0-9]{12}@example\.test\z/', $ownerEmail) !== 1) {
    throw new RuntimeException('Expected the exact synthetic browser owner email.');
}

try {
    $result = DB::transaction(function () use ($ownerEmail): array {
        $owners = DB::table('organization_memberships as m')
            ->join('organizations as o', 'o.id', '=', 'm.organization_id')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->join('auth_login_identifiers as i', 'i.user_id', '=', 'u.id')
            ->join('auth_sessions as s', 's.user_id', '=', 'u.id')
            ->where('i.identifier_normalized', strtolower($ownerEmail))
            ->whereNull('i.revoked_at')
            ->where('m.is_owner', true)
            ->where('m.status', 'active')
            ->where('u.status', 'active')
            ->whereNull('s.revoked_at')
            ->orderByDesc('s.created_at')
            ->select(['m.id as membership_id', 'm.organization_id', 'm.user_id', 's.id as session_id'])
            ->lockForUpdate()
            ->get();

        if ($owners->count() !== 1) {
            throw new RuntimeException('Expected exactly one active synthetic owner session.');
        }

        $owner = $owners->first();
        $timezone = 'America/Los_Angeles';
        DB::table('organizations')->where('id', $owner->organization_id)->update(['timezone' => $timezone]);

        DB::table('permission_scope_options')->updateOrInsert(
            ['permission_code' => 'learner_booking_requests.review', 'scope_code' => 'organization'],
            ['resolver_code' => 'tenant_resource'],
        );
        DB::table('membership_permissions')->updateOrInsert(
            ['membership_id' => $owner->membership_id, 'permission_code' => 'learner_booking_requests.review'],
            ['granted' => true, 'created_at' => now()],
        );
        DB::table('membership_permission_scopes')->updateOrInsert(
            ['membership_id' => $owner->membership_id, 'permission_code' => 'learner_booking_requests.review', 'scope_code' => 'organization'],
            ['created_at' => now()],
        );
        $categoryId = DB::table('driving_categories')->where('code', 'B')->value('id');
        if (is_string($categoryId) === false) {
            throw new RuntimeException('Driving category B is unavailable.');
        }

        $student = app(StudentService::class)->create((string) $owner->session_id, [
            'first_name' => 'Maria',
            'last_name' => 'Rezerwacja Browser',
            'no_pesel' => true,
            'birth_date' => '1999-05-17',
        ], (string) Str::uuid7());

        $instructor = app(StaffService::class)->create((string) $owner->session_id, [
            'email' => 'instructor-'.Str::uuid7().'@example.test',
            'first_name' => 'Jan',
            'last_name' => 'Instruktor Rezerwacji',
            'staff_type_codes' => ['Instructor'],
            'category_ids' => [$categoryId],
            'location_ids' => [],
        ], (string) Str::uuid7());

        $course = app(CourseEnrollmentService::class)->create((string) $owner->session_id, (string) $student['id'], [
            'training_type' => 'basic',
            'driving_category_code' => 'B',
            'pkk_number' => 'PKK-'.str_replace('-', '', (string) Str::uuid7()),
            'started_at' => now($timezone)->subDay()->setTime(8, 0, 0)->toIso8601String(),
            'declared_theory_minutes' => 0,
            'declared_practical_minutes' => 0,
            'recognized_external_theory_minutes' => 0,
            'recognized_external_practical_minutes' => 0,
            'lead_instructor_id' => $instructor['id'],
            'location_id' => null,
        ], (string) Str::uuid7());

        $login = 'learner-'.Str::uuid7().'@example.test';
        $password = 'Aa1!'.bin2hex(random_bytes(18));
        app(LearningAccountService::class)->create((string) $owner->session_id, (string) $student['id'], [
            'login_identifier' => $login,
            'language_code' => 'pl',
            'initial_password' => $password,
        ], (string) Str::uuid7());

        $upcomingStart = CarbonImmutable::now($timezone)->addDays(3)->setTime(10, 0, 0);
        $upcomingLesson = app(TrainingSessionService::class)->create((string) $owner->session_id, (string) $course['id'], [
            'session_type' => 'practical',
            'instructor_id' => $instructor['id'],
            'starts_at' => $upcomingStart->toIso8601String(),
            'ends_at' => $upcomingStart->addHour()->toIso8601String(),
        ], (string) Str::uuid7());

        $slotStart = CarbonImmutable::now($timezone)->addDays(7)->setTime(10, 0, 0);
        $slotEnd = $slotStart->addHour();
        $slot = app(AvailabilitySlotService::class)->create((string) $owner->session_id, [
            'instructor_id' => $instructor['id'],
            'vehicle_id' => null,
            'location_id' => null,
            'starts_at' => $slotStart->toIso8601String(),
            'ends_at' => $slotEnd->toIso8601String(),
        ], (string) Str::uuid7());

        $publication = app(LearnerSlotPublicationService::class)->publish(
            (string) $owner->session_id,
            (string) $slot['id'],
            (string) $categoryId,
            (int) $slot['version'],
            (string) Str::uuid7(),
            (string) Str::uuid7(),
        );

        return [
            'login' => $login,
            'password' => $password,
            'course_id' => (string) $course['id'],
            'student_id' => (string) $student['id'],
            'instructor_id' => (string) $instructor['id'],
            'slot_id' => (string) $slot['id'],
            'publication_id' => (string) $publication['id'],
            'slot_starts_at' => (string) $slot['starts_at'],
            'upcoming_lesson_id' => (string) $upcomingLesson['id'],
            'upcoming_starts_at' => $upcomingStart->toIso8601String(),
            'timezone' => $timezone,
        ];
    });
} catch (Throwable $exception) {
    fwrite(STDERR, 'Learner booking fixture failed: '.get_class($exception)."\n");
    exit(1);
}

while (ob_get_level() > 0) {
    ob_end_clean();
}

echo json_encode($result, JSON_THROW_ON_ERROR)."\n";
