<?php

use App\Support\Migrations\ControlledMigrationContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        ControlledMigrationContext::assertActive('preflight', 'S5CAL-WAITLIST');

        if (DB::connection()->getDriverName() !== 'pgsql') {
            throw new LogicException('Calendar waitlist requires PostgreSQL.');
        }

        foreach (['organization_memberships', 'students', 'availability_slots'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new LogicException("Calendar waitlist prerequisite is missing: {$table}.");
            }
        }

        if (Schema::hasTable('calendar_waitlist_entries') || Schema::hasTable('calendar_waitlist_events') || Schema::hasTable('calendar_waitlist_settings') || Schema::hasTable('calendar_cancelled_lesson_offers') || Schema::hasTable('calendar_waitlist_consent_evidence')) {
            throw new LogicException('Calendar waitlist target tables must be absent before expand.');
        }
    }

    public function down(): void
    {
        throw new LogicException('Automatic destructive down is forbidden for calendar waitlist.');
    }
};
