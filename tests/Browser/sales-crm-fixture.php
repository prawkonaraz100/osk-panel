<?php

declare(strict_types=1);

use App\Modules\ResourcesCore\StaffService;
use App\Modules\SalesCrm\SalesCrmSegmentsService;
use App\Modules\SalesCrm\SalesLeadService;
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
    throw new RuntimeException('Sales fixture requires isolated browser runtime.');
}

$email = $argv[1] ?? '';
if (preg_match('/\Abrowser-sales-crm-[a-f0-9]{12}@example\.test\z/', $email) !== 1) {
    throw new RuntimeException('Synthetic owner required.');
}
// Browser runtime migrations are prepared once before Playwright workers start.
// Do not run controlled migrations from parallel fixture processes: they contend
// for the shared PostgreSQL migration lock and can leave the CRM grants unapplied.
$requiredSalesTables = [
    'organization_feature_access',
    'sales_leads',
    'sales_lead_tasks',
    'sales_lead_task_history',
    'sales_lead_lifecycle_events',
    'sales_lead_contacts',
    'sales_lead_contact_consents',
    'sales_crm_privacy_policies',
    'sales_lead_privacy_holds',
    'sales_lead_privacy_hold_events',
    'crm_record_notes',
    'crm_record_note_events',
    'crm_record_attachments',
    'crm_record_attachment_events',
    'crm_communication_templates',
    'crm_communication_template_events',
];
foreach ($requiredSalesTables as $table) {
    if (! DB::getSchemaBuilder()->hasTable($table)) {
        throw new RuntimeException('Sales CRM controlled schema is incomplete; missing table '.$table.'.');
    }
}
if (! DB::getSchemaBuilder()->hasColumn('sales_leads', 'anonymized_at')) {
    throw new RuntimeException('Sales CRM controlled schema is incomplete; missing sales_leads.anonymized_at.');
}
$membership = DB::table('organization_memberships as m')
    ->join('auth_login_identifiers as i', 'i.user_id', '=', 'm.user_id')
    ->where('i.identifier_normalized', $email)
    ->whereNull('i.revoked_at')
    ->where('m.is_owner', true)
    ->where('m.status', 'active')
    ->sole(['m.id', 'm.organization_id']);
if (($argv[2] ?? '') === 'assert-student-owner-audit') {
    $studentIds = array_slice($argv, 3);
    if ($studentIds === [] || count($studentIds) !== count(array_unique($studentIds))) {
        throw new RuntimeException('Unique synthetic student IDs are required for owner audit assertion.');
    }
    foreach ($studentIds as $studentId) {
        if (! Str::isUuid($studentId)) {
            throw new RuntimeException('Synthetic student ID required for owner audit assertion.');
        }
    }
    $rows = DB::table('audit_logs')
        ->where('organization_id', (string) $membership->organization_id)
        ->where('action', 'sales_office_segment.bulk_action.record_succeeded')
        ->where('entity_type', 'student')
        ->whereIn('entity_id', $studentIds)
        ->get(['entity_id', 'after_redacted_json']);
    if ($rows->count() !== count($studentIds)) {
        throw new RuntimeException('Expected exactly one successful bulk audit row per selected student.');
    }
    foreach ($rows as $row) {
        $after = json_decode((string) $row->after_redacted_json, true, 512, JSON_THROW_ON_ERROR);
        if (($after['fields']['reason_recorded'] ?? null) !== false) {
            throw new RuntimeException('Bulk audit metadata must store only a bounded reason-presence flag.');
        }
    }
    fwrite(STDOUT, 'STUDENT_OWNER_AUDITS='.$rows->count().PHP_EOL);
    exit(0);
}
$argumentOffset = 2;
$withStudentAttention = ($argv[2] ?? '') === 'with-student-attention';
$withTeamViews = ($argv[2] ?? '') === 'with-team-views';
$withTeamViewOnly = ($argv[2] ?? '') === 'with-team-view-only';
$withOfficeSegments = ($argv[2] ?? '') === 'with-office-segments';
$withOfficeBulkActions = ($argv[2] ?? '') === 'with-office-bulk-actions';
$officeStudentBulkPermissionDenials = [
    'with-office-student-bulk-actions-without-courses-edit' => 'courses.edit',
    'with-office-student-bulk-actions-without-staff-view' => 'staff.view',
    'with-office-student-bulk-actions-without-execute-students' => 'crm_office_segment_actions.execute_students',
    'with-office-student-bulk-actions-without-courses-cancel' => 'courses.cancel',
    'with-office-student-bulk-actions-without-courses-restore' => 'courses.restore',
    'with-office-student-bulk-actions-without-courses-interrupt' => 'courses.interrupt',
    'with-office-student-bulk-actions-without-courses-resume' => 'courses.resume',
    'with-office-student-bulk-actions-without-student-owner-assign' => 'students.owner.assign',
];
$officeStudentBulkMode = (string) ($argv[2] ?? '');
$withOfficeStudentBulkActions = $officeStudentBulkMode === 'with-office-student-bulk-actions'
    || array_key_exists($officeStudentBulkMode, $officeStudentBulkPermissionDenials);
$deniedStudentBulkPermission = $officeStudentBulkPermissionDenials[$officeStudentBulkMode] ?? null;
if ($withStudentAttention) {
    $argumentOffset = 3;
}
if (($argv[2] ?? '') === 'bump-lead-version') {
    $leadId = $argv[3] ?? '';
    if (! Str::isUuid($leadId)) {
        throw new RuntimeException('Synthetic lead ID required for version bump.');
    }
    $updated = DB::table('sales_leads')
        ->where('organization_id', (string) $membership->organization_id)
        ->where('id', $leadId)
        ->increment('version', 1, ['updated_at' => now()]);
    if ($updated !== 1) {
        throw new RuntimeException('Synthetic lead was not found for version bump.');
    }

    exit(0);
}

if (($argv[2] ?? '') === 'interrupt-course') {
    $courseId = $argv[3] ?? '';
    if (! Str::isUuid($courseId)) {
        throw new RuntimeException('Synthetic course ID required for interruption.');
    }
    $course = DB::table('course_enrollments')->where('organization_id', (string) $membership->organization_id)
        ->where('id', $courseId)->first(['version']);
    if ($course === null) {
        throw new RuntimeException('Synthetic course was not found for interruption.');
    }
    $sessionId = DB::table('auth_sessions')->where('organization_membership_id', (string) $membership->id)
        ->orderByDesc('created_at')->value('id');
    if (! is_string($sessionId) || $sessionId === '') {
        throw new RuntimeException('Authenticated browser session required for course interruption.');
    }
    app(CourseEnrollmentService::class)->interrupt($sessionId, $courseId, 'Chromium precondition: already interrupted', (string) Str::uuid7(), '"v'.(int) $course->version.'"');
    exit(0);
}

if (($argv[2] ?? '') === 'bump-course-version') {
    $courseId = $argv[3] ?? '';
    if (! Str::isUuid($courseId)) {
        throw new RuntimeException('Synthetic course ID required for version bump.');
    }
    $course = DB::table('course_enrollments')
        ->where('organization_id', (string) $membership->organization_id)
        ->where('id', $courseId)
        ->first(['version']);
    if ($course === null || (int) $course->version < 1) {
        throw new RuntimeException('Synthetic course was not found for version bump.');
    }
    $sessionId = DB::table('auth_sessions')
        ->where('organization_membership_id', (string) $membership->id)
        ->orderByDesc('created_at')
        ->value('id');
    if (! is_string($sessionId) || $sessionId === '') {
        throw new RuntimeException('Authenticated browser session required for course version bump.');
    }

    // Exercise a legitimate concurrent course mutation. The version-history
    // trigger requires exactly one lifecycle event for every version increment;
    // direct table writes bypass that invariant and are not a valid fixture.
    $updatedCourse = app(CourseEnrollmentService::class)->update(
        $sessionId,
        $courseId,
        ['owner_membership_id' => (string) $membership->id],
        (string) Str::uuid7(),
        '"v'.(int) $course->version.'"',
    );
    $persistedVersion = DB::table('course_enrollments')
        ->where('organization_id', (string) $membership->organization_id)
        ->where('id', $courseId)
        ->value('version');
    if ((int) ($updatedCourse['version'] ?? 0) !== (int) $course->version + 1
        || (int) $persistedVersion !== (int) $course->version + 1) {
        throw new RuntimeException('Synthetic course version bump was not persisted through the lifecycle service.');
    }

    fwrite(STDOUT, 'COURSE_VERSION_BUMPED='.(string) $persistedVersion.'|CONCURRENT_OWNER='.(string) $membership->id.PHP_EOL);
    exit(0);
}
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
}
DB::transaction(function () use ($membership, $withStudentAttention, $withTeamViews, $withTeamViewOnly, $withOfficeSegments, $withOfficeBulkActions, $withOfficeStudentBulkActions, $deniedStudentBulkPermission): void {
    $permissions = ['sales_leads.view', 'sales_leads.create', 'sales_leads.edit', 'sales_leads.assign', 'sales_leads.transition', 'sales_leads.convert', 'sales_leads.archive', 'sales_leads.privacy.manage', 'sales_leads.consent.manage', 'sales_lead_tasks.view', 'sales_lead_tasks.manage', 'crm_notes.view', 'crm_notes.manage', 'crm_attachments.view', 'crm_attachments.manage', 'crm_communication_templates.view', 'crm_communication_templates.manage', 'training_sessions.create', 'courses.create'];
    if ($withStudentAttention) {
        $permissions = [...$permissions, 'students.view', 'courses.view', 'training_sessions.view', 'formal_documents.view'];
    }
    if ($withTeamViews) {
        $permissions = [...$permissions, 'crm_saved_views.view_team', 'crm_saved_views.manage_team'];
    } elseif ($withTeamViewOnly) {
        $permissions = [...$permissions, 'crm_saved_views.view_team'];
    }
    if ($withOfficeSegments) {
        $permissions = [...$permissions, 'students.view', 'students.create', 'courses.view', 'courses.stage.change', 'staff.create', 'student_finance.view', 'students.progress.view', 'calendar.view', 'crm_office_segments.view_students', 'crm_office_segments.manage_students'];
    }
    if ($withOfficeStudentBulkActions) {
        // This scenario exercises the shared office workspace, not a student-only
        // isolated route: keep the lead segment panel visible alongside the student
        // segment panel while granting the student-specific mutation capability.
        $permissions = [...$permissions, 'sales_segments.view', 'sales_segments.manage', 'sales_segment_actions.execute', 'students.view', 'students.create', 'courses.view', 'courses.edit', 'courses.stage.change', 'courses.cancel', 'courses.restore', 'courses.interrupt', 'courses.resume', 'students.owner.assign', 'staff.create', 'staff.view', 'crm_office_segments.view_students', 'crm_office_segments.manage_students', 'crm_office_segment_actions.execute_students'];
    }
    if ($withOfficeBulkActions) {
        $permissions = [...$permissions, 'sales_segments.view', 'sales_segments.manage', 'sales_segment_actions.execute'];
    }
    $existingGrants = DB::table('membership_permissions as p')
        ->join('membership_permission_scopes as s', static function ($join): void {
            $join->on('s.membership_id', '=', 'p.membership_id')
                ->on('s.permission_code', '=', 'p.permission_code');
        })
        ->where('p.membership_id', (string) $membership->id)
        ->where('p.granted', true)
        ->where('s.scope_code', 'organization')
        ->whereIn('p.permission_code', $permissions)
        ->distinct('p.permission_code')
        ->count('p.permission_code');
    foreach ($permissions as $permission) {
        FoundationSchema::grant((string) $membership->id, $permission, ['organization']);
    }
    if (is_string($deniedStudentBulkPermission)) {
        DB::table('membership_permissions')
            ->where('membership_id', (string) $membership->id)
            ->where('permission_code', $deniedStudentBulkPermission)
            ->update(['granted' => false]);
        DB::table('membership_permission_scopes')
            ->where('membership_id', (string) $membership->id)
            ->where('permission_code', $deniedStudentBulkPermission)
            ->delete();
    }
    if ($withOfficeStudentBulkActions && ! is_string($deniedStudentBulkPermission)) {
        // A staff profile/instructor is not an organization membership. The owner
        // picker intentionally lists active same-OSK memberships only, so create
        // a second synthetic membership without granting it any permissions.
        $assigneeUserId = (string) Str::uuid7();
        $assigneeMembershipId = (string) Str::uuid7();
        $assigneeEmail = 'browser-course-owner-'.bin2hex(random_bytes(6)).'@example.test';
        DB::table('users')->insert([
            'id' => $assigneeUserId,
            'first_name' => 'Opiekun',
            'last_name' => 'Testowy',
            'password_hash' => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('auth_login_identifiers')->insert([
            'id' => (string) Str::uuid7(),
            'user_id' => $assigneeUserId,
            'identifier_type' => 'email',
            'identifier_normalized' => $assigneeEmail,
            'is_primary_for_type' => true,
            'verified_at' => null,
            'created_at' => now(),
            'revoked_at' => null,
        ]);
        DB::table('user_password_management')->insert([
            'user_id' => $assigneeUserId,
            'management_mode' => 'self_service',
            'managing_organization_id' => null,
            'credential_version' => 1,
            'password_changed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('organization_memberships')->insert([
            'id' => $assigneeMembershipId,
            'organization_id' => (string) $membership->organization_id,
            'user_id' => $assigneeUserId,
            'status' => 'active',
            'is_owner' => false,
            'role_template_code' => null,
            'role_template_catalog_version' => null,
            'version' => 1,
            'authorization_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
    $granted = DB::table('membership_permissions as p')
        ->join('membership_permission_scopes as s', static function ($join): void {
            $join->on('s.membership_id', '=', 'p.membership_id')
                ->on('s.permission_code', '=', 'p.permission_code');
        })
        ->where('p.membership_id', (string) $membership->id)
        ->where('p.granted', true)
        ->where('s.scope_code', 'organization')
        ->whereIn('p.permission_code', $permissions)
        ->distinct('p.permission_code')
        ->count('p.permission_code');
    $expectedGrantCount = count($permissions) - (is_string($deniedStudentBulkPermission) ? 1 : 0);
    if ($granted !== $expectedGrantCount) {
        throw new RuntimeException('Sales CRM fixture did not persist the expected organization grant set.');
    }
    // Re-running a timestamp-only fixture must not revoke an authenticated browser session.
    if ($existingGrants !== count($permissions)) {
        DB::table('organization_memberships')->where('id', $membership->id)->increment('authorization_version');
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

// Feature access is a separate, explicit test-fixture decision. Persist it after
// permission grants so the grant helper cannot leave the synthetic OSK disabled.
DB::table('organization_feature_access')->updateOrInsert(
    ['organization_id' => (string) $membership->organization_id, 'feature_code' => 'sales_crm'],
    ['enabled' => true, 'version' => 1, 'created_at' => now(), 'updated_at' => now()],
);
$featureEnabled = DB::table('organization_feature_access')
    ->where('organization_id', (string) $membership->organization_id)
    ->where('feature_code', 'sales_crm')
    ->where('enabled', true)
    ->exists();
if (! $featureEnabled) {
    throw new RuntimeException('Sales CRM fixture did not persist explicit synthetic feature access.');
}

if ($withOfficeSegments) {
    $sessionId = DB::table('auth_sessions')
        ->where('organization_membership_id', (string) $membership->id)
        ->orderByDesc('created_at')
        ->value('id');
    if (! is_string($sessionId) || $sessionId === '') {
        throw new RuntimeException('Authenticated browser session required for office student segment fixture.');
    }

    $suffix = str_replace('-', '', (string) Str::uuid7());
    $instructor = app(StaffService::class)->create($sessionId, [
        'email' => 'office-segment-instructor-'.$suffix.'@example.test',
        'first_name' => 'Instruktor',
        'last_name' => 'SegmentFixture',
        'staff_type_codes' => ['Instructor'],
        'category_ids' => [],
        'location_ids' => [],
    ], (string) Str::uuid7());
    $student = app(StudentService::class)->create($sessionId, [
        'first_name' => 'Kursant',
        'last_name' => 'SegmentFixture',
        'birth_date' => '1990-01-01',
        'no_pesel' => true,
    ], (string) Str::uuid7());
    $course = app(CourseEnrollmentService::class)->create($sessionId, $student['id'], [
        'training_type' => 'basic',
        'driving_category_code' => 'B',
        'pkk_number' => 'OFFICE-SEGMENT-'.$suffix,
        'started_at' => '2026-09-11T08:00:00+02:00',
        'lead_instructor_id' => $instructor['id'],
    ], (string) Str::uuid7());
    app(CourseEnrollmentService::class)->changeStage(
        $sessionId,
        $course['id'],
        'practice',
        'Browser fixture: aktywny kurs na etapie praktyki',
        (string) Str::uuid7(),
        '"v1"',
    );

    fwrite(STDOUT, json_encode([
        'student_id' => $student['id'],
        'course_id' => $course['id'],
        'lead_instructor_id' => $instructor['id'],
    ], JSON_THROW_ON_ERROR));
    exit(0);
}

if ($withTeamViews || $withTeamViewOnly || $withOfficeStudentBulkActions) {
    // These modes provision permissions and feature access only; no timestamp pairs follow.
    exit(0);
}

if ($withOfficeBulkActions) {
    $sessionId = DB::table('auth_sessions')
        ->where('organization_membership_id', (string) $membership->id)
        ->orderByDesc('created_at')
        ->value('id');
    if (! is_string($sessionId) || $sessionId === '') {
        throw new RuntimeException('Authenticated browser session required for office bulk fixture.');
    }
    $leadService = app(SalesLeadService::class);
    $first = $leadService->create($sessionId, [
        'first_name' => 'Ada', 'last_name' => 'OfficeBulkFirst', 'phone' => '500333901', 'source_code' => 'office-bulk-mixed',
    ], (string) Str::uuid7());
    $second = $leadService->create($sessionId, [
        'first_name' => 'Ewa', 'last_name' => 'OfficeBulkSecond', 'phone' => '500333902', 'source_code' => 'office-bulk-mixed',
    ], (string) Str::uuid7());
    $segment = app(SalesCrmSegmentsService::class)->createDynamic(
        $sessionId,
        'Chromium — mieszane wyniki biura',
        ['source_code' => 'office-bulk-mixed'],
        (string) Str::uuid7(),
    );
    echo json_encode(['first_lead_id' => $first['id'], 'second_lead_id' => $second['id'], 'segment_id' => $segment['id']], JSON_THROW_ON_ERROR);

    exit(0);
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
