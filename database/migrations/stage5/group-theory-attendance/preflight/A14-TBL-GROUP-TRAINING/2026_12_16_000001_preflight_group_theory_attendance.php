<?php

use App\Support\Migrations\ControlledMigrationContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        ControlledMigrationContext::assertActive('preflight', 'A14-TBL-GROUP-TRAINING');
        if (DB::connection()->getDriverName() !== 'pgsql') {
            throw new LogicException('A14 group attendance preflight requires PostgreSQL.');
        }
        foreach (['organizations', 'course_enrollments', 'training_sessions', 'training_hour_ledger_entries', 'calendar_resource_claims'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new LogicException("A14 group attendance prerequisite {$table} is missing.");
            }
        }
        foreach (['id', 'organization_id'] as $column) {
            if (! Schema::hasColumn('course_enrollments', $column)) {
                throw new LogicException("A14 group attendance prerequisite course_enrollments.{$column} is missing.");
            }
        }
        if (Schema::hasTable('group_training_sessions') || Schema::hasTable('group_training_session_participants') || Schema::hasTable('group_training_attendance_events')) {
            throw new LogicException('A14 group attendance objects already exist outside the registered migration history; manual review is required.');
        }
    }

    public function down(): void
    {
        throw new LogicException('Automatic destructive down is forbidden for A14 preflight.');
    }
};
