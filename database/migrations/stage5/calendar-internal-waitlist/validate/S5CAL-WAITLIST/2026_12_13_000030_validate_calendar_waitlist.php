<?php

use App\Support\Migrations\ControlledMigrationContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        ControlledMigrationContext::assertActive('validate', 'S5CAL-WAITLIST');

        foreach (['calendar_waitlist_entries', 'calendar_waitlist_events'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new LogicException("Calendar waitlist validation failed: {$table} is absent.");
            }
        }

        $triggers = DB::select("SELECT tgname FROM pg_trigger WHERE NOT tgisinternal AND tgname IN ('calendar_waitlist_events_immutable', 'calendar_waitlist_entries_no_delete')");
        $names = array_map(static fn (object $row): string => (string) $row->tgname, $triggers);
        sort($names);
        if ($names !== ['calendar_waitlist_entries_no_delete', 'calendar_waitlist_events_immutable']) {
            throw new LogicException('Calendar waitlist append-only and no-delete triggers are not installed.');
        }
    }

    public function down(): void
    {
        throw new LogicException('Automatic destructive down is forbidden for calendar waitlist.');
    }
};
