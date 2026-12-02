<?php

declare(strict_types=1);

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

echo "BROWSER_E2E_BOOTSTRAP=PASS\n";
