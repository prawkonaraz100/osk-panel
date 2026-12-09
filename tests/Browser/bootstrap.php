<?php

declare(strict_types=1);

use App\Support\Migrations\Stage5LearnerAuditMigrationPlan;
use App\Support\Migrations\Stage5LearnerBookingCourseBindingMigrationPlan;
use App\Support\Migrations\Stage5LearnerSlotPublicationMigrationPlan;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\Support\FoundationSchema;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// This is a standalone CLI harness, never an HTTP endpoint or production migration path.
if (getenv('OSK_BROWSER_E2E') !== '1'
    || ! $app->environment('local')
    || config('database.default') !== 'pgsql'
    || config('database.connections.pgsql.host') !== '127.0.0.1'
    || config('database.connections.pgsql.database') !== 'osk_panel'
    || config('sample_data.enabled') !== true
    || Schema::hasTable('migrations')) {
    throw new RuntimeException('Browser bootstrap requires an explicitly enabled, empty, local test database.');
}

FoundationSchema::ensureMigrated();
FoundationSchema::ensureStudentProgressMigrated();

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

// Fail at bootstrap rather than letting the learner UI collapse a missing
// schema into a generic HTTP 503 several steps later in Chromium.
foreach ([
    'learner_slot_publications' => Schema::hasTable('learner_slot_publications'),
    'learner_booking_course_bindings' => Schema::hasTable('learner_booking_course_bindings'),
    'audit_logs.actor_learner_account_id' => Schema::hasColumn('audit_logs', 'actor_learner_account_id'),
] as $object => $present) {
    if (! $present) {
        throw new RuntimeException('Browser learner schema assertion failed: '.$object.' is missing after controlled migrations.');
    }
}

echo "BROWSER_E2E_BOOTSTRAP=PASS\n";
