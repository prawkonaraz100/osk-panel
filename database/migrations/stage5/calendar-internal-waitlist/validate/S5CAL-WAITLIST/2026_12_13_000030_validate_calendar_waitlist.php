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

        $categoryColumn = DB::selectOne(
            "SELECT attnotnull FROM pg_attribute WHERE attrelid = 'calendar_waitlist_entries'::regclass AND attname = 'driving_category_id' AND NOT attisdropped",
        );
        if ($categoryColumn === null || $categoryColumn->attnotnull !== true) {
            throw new LogicException('Calendar waitlist driving category must be non-null.');
        }

        $constraints = DB::select(
            "SELECT conname, pg_get_constraintdef(oid) AS definition
             FROM pg_constraint
             WHERE conrelid = 'calendar_waitlist_entries'::regclass
               AND conname IN ('calendar_waitlist_entries_org_id_id_unique', 'calendar_waitlist_entries_category_fk')",
        );
        $definitions = [];
        foreach ($constraints as $constraint) {
            $definitions[(string) $constraint->conname] = strtolower(preg_replace('/\\s+/', ' ', (string) $constraint->definition));
        }
        if (count($definitions) !== 2
            || ! str_contains($definitions['calendar_waitlist_entries_org_id_id_unique'] ?? '', 'unique (organization_id, id)')
            || ! str_contains($definitions['calendar_waitlist_entries_category_fk'] ?? '', 'foreign key (driving_category_id) references driving_categories(id)')) {
            throw new LogicException('Calendar waitlist tenant and course-category constraints are not installed exactly.');
        }

        $triggers = DB::select("SELECT tgname FROM pg_trigger WHERE NOT tgisinternal AND tgname IN ('calendar_waitlist_events_immutable', 'calendar_waitlist_entries_no_delete', 'calendar_waitlist_entries_tenant_guard', 'calendar_waitlist_events_tenant_guard')");
        $names = array_map(static fn (object $row): string => (string) $row->tgname, $triggers);
        sort($names);
        if ($names !== [
            'calendar_waitlist_entries_no_delete',
            'calendar_waitlist_entries_tenant_guard',
            'calendar_waitlist_events_immutable',
            'calendar_waitlist_events_tenant_guard',
        ]) {
            throw new LogicException('Calendar waitlist tenant isolation and immutable audit triggers are not installed.');
        }
    }

    public function down(): void
    {
        throw new LogicException('Automatic destructive down is forbidden for calendar waitlist.');
    }
};
