<?php

use App\Support\Migrations\ControlledMigrationContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        ControlledMigrationContext::assertActive('preflight', 'S5BOOK-TBL-LEARNER-SLOT-PUBLICATIONS');

        if (DB::connection()->getDriverName() !== 'pgsql') {
            throw new LogicException('Learner publication requires PostgreSQL.');
        }

        foreach ([
            'availability_slots' => ['id', 'organization_id', 'version'],
            'organization_memberships' => ['id', 'organization_id'],
            'driving_categories' => ['id'],
        ] as $table => $columns) {
            if (! Schema::hasColumns($table, $columns)) {
                throw new LogicException('Learner publication prerequisite missing: '.$table);
            }
        }

        if (Schema::hasTable('learner_slot_publications')) {
            throw new LogicException('Refusing to adopt an unregistered learner publication table.');
        }
    }

    public function down(): void
    {
        throw new LogicException('Automatic destructive down is forbidden for learner slot publication.');
    }
};
