<?php

use App\Support\Migrations\ControlledMigrationContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        ControlledMigrationContext::assertActive('expand', 'S5CRM-OFFICE-BULK-ACTIONS');
        if (DB::connection()->getDriverName() !== 'pgsql' || DB::transactionLevel() < 1) {
            throw new LogicException('Resumable office bulk batches require a controlled PostgreSQL transaction.');
        }
        Schema::table('sales_office_bulk_action_batches', function (Blueprint $table): void {
            $table->string('status', 16)->default('queued');
            $table->unsignedBigInteger('next_offset')->default(0);
            $table->timestampTz('stop_requested_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->index(['organization_id', 'status', 'updated_at'], 'sales_office_bulk_batches_state_idx');
        });
    }

    public function down(): void
    {
        throw new LogicException('Resumable office bulk batch state requires an explicit reviewed recovery plan; automatic down is forbidden.');
    }
};
