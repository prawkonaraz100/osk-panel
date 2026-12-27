<?php

use App\Support\Migrations\ControlledMigrationContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        ControlledMigrationContext::assertActive('expand', 'S5CRM-OFFICE-BULK-ACTIONS');
        if (DB::connection()->getDriverName() !== 'pgsql' || DB::transactionLevel() < 1) {
            throw new LogicException('Office bulk count expansion requires a controlled PostgreSQL transaction.');
        }
        DB::statement(<<<'SQL'
            ALTER TABLE sales_office_bulk_action_batches
                ALTER COLUMN total_count TYPE bigint USING total_count::bigint,
                ALTER COLUMN success_count TYPE bigint USING success_count::bigint,
                ALTER COLUMN failure_count TYPE bigint USING failure_count::bigint,
                ALTER COLUMN conflict_count TYPE bigint USING conflict_count::bigint,
                ALTER COLUMN denied_count TYPE bigint USING denied_count::bigint
            SQL);
    }

    public function down(): void
    {
        throw new LogicException('Office bulk count migration requires an explicit reviewed recovery plan; automatic down is forbidden.');
    }
};
