<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use App\Support\Migrations\ControlledMigrationContext;
use LogicException;

return new class extends Migration
{
    public function up(): void
    {
        ControlledMigrationContext::assertActive('expand', 'S5CRM-OFFICE-BULK-ACTIONS');
        if (DB::connection()->getDriverName() !== 'pgsql' || DB::transactionLevel() < 1) {
            throw new LogicException('Office bulk actions migration requires a controlled PostgreSQL transaction.');
        }
        Schema::table('sales_office_bulk_action_batches', function (Blueprint $table): void {
            $table->unsignedSmallInteger('conflict_count')->default(0);
            $table->unsignedSmallInteger('denied_count')->default(0);
        });
    }

    public function down(): void
    {
        throw new LogicException('Office bulk actions migrations require an explicit reviewed recovery plan; automatic down is forbidden.');
    }
};
