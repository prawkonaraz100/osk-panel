<?php

declare(strict_types=1);

use App\Support\Migrations\MigrationPlan;
use App\Support\Migrations\Stage5CalendarRecurringSeriesMigrationPlan;
use App\Support\Migrations\Stage5CalendarWorktimeMigrationPlan;
use App\Support\Migrations\Stage5GroupTheoryAttendanceMigrationPlan;
use App\Support\Migrations\Stage5LearnerAuditMigrationPlan;
use App\Support\Migrations\Stage5LearnerBookingCourseBindingMigrationPlan;
use App\Support\Migrations\Stage5LearnerBookingOfficeRequestMigrationPlan;
use App\Support\Migrations\Stage5LearnerSlotPublicationMigrationPlan;
use App\Support\Migrations\Stage5OrganizationExpensesMigrationPlan;
use App\Support\Migrations\Stage5PublicInquiriesMigrationPlan;
use Aws\S3\S3Client;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\Support\FoundationSchema;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// This is a standalone CLI harness, never an HTTP endpoint or production migration path.
if (getenv('OSK_BROWSER_E2E') !== '1'
    || $app->environment('local') === false
    || config('database.default') !== 'pgsql'
    || config('database.connections.pgsql.host') !== '127.0.0.1'
    || config('database.connections.pgsql.database') !== 'osk_panel'
    || config('sample_data.enabled') !== true
    || Schema::hasTable('migrations')) {
    throw new RuntimeException('Browser bootstrap requires an explicitly enabled, empty, local test database.');
}

try {
    // The browser runtime uses an isolated Moto S3 endpoint. Starting Moto does
    // not create the configured bucket, so provision it explicitly here rather
    // than allowing real browser uploads to fail with NoSuchBucket.
    $storageEndpoint = (string) config('filesystems.disks.s3.endpoint');
    $storageEndpointHost = parse_url($storageEndpoint, PHP_URL_HOST);
    if (in_array($storageEndpointHost, ['localhost', '127.0.0.1', '::1'], true) === false) {
        throw new RuntimeException('Browser upload storage must use the local isolated S3 endpoint.');
    }

    $storageBucket = (string) config('filesystems.disks.s3.bucket');
    if ($storageBucket === '') {
        throw new RuntimeException('Browser upload storage bucket is not configured.');
    }

    $s3Client = new S3Client([
        'version' => 'latest',
        'region' => config('filesystems.disks.s3.region'),
        'credentials' => [
            'key' => config('filesystems.disks.s3.key'),
            'secret' => config('filesystems.disks.s3.secret'),
        ],
        'endpoint' => $storageEndpoint,
        'use_path_style_endpoint' => (bool) config('filesystems.disks.s3.use_path_style_endpoint'),
    ]);
    if ($s3Client->doesBucketExistV2($storageBucket) === false) {
        $s3Client->createBucket(['Bucket' => $storageBucket]);
    }

    FoundationSchema::ensureMigrated();

    // Prepare the complete CRM schema once, before Playwright starts parallel workers.
    // This executes leads -> contacts -> privacy -> A28 notes/attachments in declared controlled-plan order.
    FoundationSchema::ensureCrmRecordNotesMigrated();

    FoundationSchema::ensureCrmCommunicationTemplatesMigrated();

    // Public inquiries use an independent Stage-5 plan and remain disabled by default.
    // Install only the schema in this isolated browser database; do not activate any OSK gate.
    $publicInquiriesPlan = app(Stage5PublicInquiriesMigrationPlan::class);
    foreach (['preflight', 'expand', 'validate'] as $phase) {
        if (Artisan::call('migration:stage5:public-inquiries:controlled', [
            '--plan' => $publicInquiriesPlan->identity(),
            '--execution' => $publicInquiriesPlan->executionIdentity(),
            '--phase' => $phase,
            '--force' => true,
        ]) !== 0) {
            throw new RuntimeException('Browser public inquiries schema migration failed: '.Artisan::output());
        }
    }

    // Learner audit extends the frozen Stage-4 audit actor matrix. Preflight
    // must precede FoundationSchema's explicit training candidate-key write;
    // the later Stage-4 write-fence phase accepts that exact idempotent key.
    $stage4Plan = app(MigrationPlan::class);
    if (Artisan::call('migration:controlled', [
        '--plan' => $stage4Plan->identity(),
        '--execution' => $stage4Plan->executionIdentity(),
        '--phase' => 'preflight',
        '--force' => true,
    ]) !== 0) {
        throw new RuntimeException('Browser Stage-4 preflight failed: '.Artisan::output());
    }

    FoundationSchema::ensureStudentProgressMigrated();

    foreach (['write_fence', 'backfill', 'reconcile', 'validate'] as $phase) {
        if (Artisan::call('migration:controlled', [
            '--plan' => $stage4Plan->identity(),
            '--execution' => $stage4Plan->executionIdentity(),
            '--phase' => $phase,
            '--force' => true,
        ]) !== 0) {
            throw new RuntimeException('Browser Stage-4 baseline '.$phase.' failed: '.Artisan::output());
        }
    }

    if (Artisan::call('db:seed', ['--force' => true]) !== 0) {
        throw new RuntimeException('Browser fixture seeding failed: '.Artisan::output());
    }

    // Exercise the real controlled migration in the isolated browser database only.
    $publicationPlan = app(Stage5LearnerSlotPublicationMigrationPlan::class);
    foreach (['preflight', 'expand', 'validate'] as $phase) {
        if (Artisan::call('migration:stage5:learner-slot-publication:controlled', [
            '--plan' => $publicationPlan->identity(),
            '--execution' => $publicationPlan->executionIdentity(),
            '--phase' => $phase,
            '--force' => true,
        ]) !== 0) {
            throw new RuntimeException('Browser publication fixture migration failed: '.Artisan::output());
        }
    }

    // Apply learner-only extensions in declared dependency order. Publication
    // alone is insufficient: booking history and learner audit writes require
    // their own explicitly controlled schemas.
    foreach ([
        Stage5LearnerAuditMigrationPlan::class => 'migration:stage5:learner-audit:controlled',
        Stage5LearnerBookingCourseBindingMigrationPlan::class => 'migration:stage5:learner-booking-course-binding:controlled',
        Stage5LearnerBookingOfficeRequestMigrationPlan::class => 'migration:stage5:learner-booking-requests:controlled',
    ] as $planClass => $command) {
        $plan = app($planClass);
        foreach (['preflight', 'expand', 'validate'] as $phase) {
            if (Artisan::call($command, [
                '--plan' => $plan->identity(),
                '--execution' => $plan->executionIdentity(),
                '--phase' => $phase,
                '--force' => true,
            ]) !== 0) {
                throw new RuntimeException('Browser learner schema migration failed: '.Artisan::output());
            }
        }
    }

    // The expense workspace exercises the same explicit Stage-5 migration
    // contract as production deployments. Apply it only to this empty,
    // isolated browser database; never rely on Laravel's default discovery.
    $expensePlan = app(Stage5OrganizationExpensesMigrationPlan::class);
    foreach (['preflight', 'expand', 'validate'] as $phase) {
        if (Artisan::call('migration:stage5:organization-expenses:controlled', [
            '--plan' => $expensePlan->identity(),
            '--execution' => $expensePlan->executionIdentity(),
            '--phase' => $phase,
            '--force' => true,
        ]) !== 0) {
            throw new RuntimeException('Browser organization expenses schema migration failed: '.Artisan::output());
        }
    }

    // A14 group attendance uses its own explicit Stage-5 migration plan.
    // Apply it only to this empty, isolated browser database; default Laravel
    // migration discovery must never execute these migrations implicitly.
    $groupAttendancePlan = app(Stage5GroupTheoryAttendanceMigrationPlan::class);
    foreach (['preflight', 'expand', 'validate'] as $phase) {
        if (Artisan::call('migration:stage5:group-theory-attendance:controlled', [
            '--plan' => $groupAttendancePlan->identity(),
            '--execution' => $groupAttendancePlan->executionIdentity(),
            '--phase' => $phase,
            '--force' => true,
        ]) !== 0) {
            throw new RuntimeException('Browser group attendance schema migration failed: '.Artisan::output());
        }
    }

    // The work-time ledger is an explicit Stage-5 extension. It is installed
    // only in this isolated browser database under its registered plan.
    $worktimePlan = app(Stage5CalendarWorktimeMigrationPlan::class);
    foreach (['preflight', 'expand', 'validate'] as $phase) {
        if (Artisan::call('migration:stage5:calendar-worktime:controlled', [
            '--plan' => $worktimePlan->identity(),
            '--execution' => $worktimePlan->executionIdentity(),
            '--phase' => $phase,
            '--force' => true,
        ]) !== 0) {
            throw new RuntimeException('Browser work-time schema migration failed: '.Artisan::output());
        }
    }

    // Recurring driving lesson series are installed only in this explicitly
    // isolated browser database through their registered Stage-5 plan.
    $recurringSeriesPlan = app(Stage5CalendarRecurringSeriesMigrationPlan::class);
    foreach (['preflight', 'expand', 'validate'] as $phase) {
        if (Artisan::call('migration:stage5:calendar-recurring-series:controlled', [
            '--plan' => $recurringSeriesPlan->identity(),
            '--execution' => $recurringSeriesPlan->executionIdentity(),
            '--phase' => $phase,
            '--force' => true,
        ]) !== 0) {
            throw new RuntimeException('Browser recurring-series schema migration failed: '.Artisan::output());
        }
    }

    // Fail at bootstrap rather than letting the learner UI collapse a missing
    // schema into a generic HTTP 503 several steps later in Chromium.
    foreach ([
        'learner_slot_publications' => Schema::hasTable('learner_slot_publications'),
        'learner_booking_course_bindings' => Schema::hasTable('learner_booking_course_bindings'),
        'learner_booking_requests' => Schema::hasTable('learner_booking_requests'),
        'learner_booking_request_events' => Schema::hasTable('learner_booking_request_events'),
        'audit_logs.actor_learner_account_id' => Schema::hasColumn('audit_logs', 'actor_learner_account_id'),
        'organization_expenses' => Schema::hasTable('organization_expenses'),
        'sales_leads' => Schema::hasTable('sales_leads'),
        'public_inquiry_access' => Schema::hasTable('public_inquiry_access'),
        'public_inquiries' => Schema::hasTable('public_inquiries'),
        'public_inquiry_events' => Schema::hasTable('public_inquiry_events'),
        'crm_record_notes' => Schema::hasTable('crm_record_notes'),
        'crm_record_note_events' => Schema::hasTable('crm_record_note_events'),
        'crm_communication_templates' => Schema::hasTable('crm_communication_templates'),
        'crm_communication_template_events' => Schema::hasTable('crm_communication_template_events'),
        'crm_record_attachments' => Schema::hasTable('crm_record_attachments'),
        'crm_record_attachment_events' => Schema::hasTable('crm_record_attachment_events'),
        'sales_lead_tasks' => Schema::hasTable('sales_lead_tasks'),
        'sales_lead_lifecycle_events' => Schema::hasTable('sales_lead_lifecycle_events'),
        'sales_lead_contacts' => Schema::hasTable('sales_lead_contacts'),
        'sales_lead_contact_consents' => Schema::hasTable('sales_lead_contact_consents'),
        'sales_crm_privacy_policies' => Schema::hasTable('sales_crm_privacy_policies'),
        'sales_lead_privacy_holds' => Schema::hasTable('sales_lead_privacy_holds'),
        'sales_lead_privacy_hold_events' => Schema::hasTable('sales_lead_privacy_hold_events'),
        'sales_leads.anonymized_at' => Schema::hasColumn('sales_leads', 'anonymized_at'),
        'recurring_driving_lesson_series' => Schema::hasTable('recurring_driving_lesson_series'),
        'recurring_driving_lesson_series_occurrences' => Schema::hasTable('recurring_driving_lesson_series_occurrences'),
        'recurring_driving_lesson_series_events' => Schema::hasTable('recurring_driving_lesson_series_events'),
        'group_training_sessions' => Schema::hasTable('group_training_sessions'),
        'group_training_session_participants' => Schema::hasTable('group_training_session_participants'),
        'group_training_attendance_events' => Schema::hasTable('group_training_attendance_events'),
        'training_hour_ledger_entries.group_training_session_id' => Schema::hasColumn('training_hour_ledger_entries', 'group_training_session_id'),
    ] as $object => $present) {
        if ($present === false) {
            throw new RuntimeException('Browser learner schema assertion failed: '.$object.' is missing after controlled migrations.');
        }
    }

    $databaseIdentity = DB::selectOne(<<<'SQL'
SELECT current_database() AS database_name,
       current_schema() AS schema_name,
       current_setting('search_path') AS search_path,
       inet_server_addr()::text AS server_address,
       inet_server_port() AS server_port,
       (SELECT oid FROM pg_database WHERE datname = current_database()) AS database_oid,
       to_regclass('public.learner_booking_course_bindings')::text AS binding_table,
       EXISTS (
           SELECT 1 FROM migrations
           WHERE migration = '2026_12_09_000080_expand_learner_booking_course_bindings'
       ) AS binding_migration_recorded
SQL);
    Log::info('browser_learner_schema_bootstrap', [
        'connection' => DB::connection()->getName(),
        'configured_host' => DB::connection()->getConfig('host'),
        'configured_port' => DB::connection()->getConfig('port'),
        'identity' => $databaseIdentity,
    ]);

    echo "BROWSER_E2E_BOOTSTRAP=PASS\n";
} catch (Throwable $exception) {
    fwrite(STDERR, 'Browser bootstrap failed: '.$exception::class.': '.$exception->getMessage()."\n");
    exit(1);
}
