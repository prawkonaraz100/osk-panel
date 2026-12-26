<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_office_bulk_action_batches', function (Blueprint $table): void {
            $table->uuid('idempotency_key')->nullable();
            $table->char('request_hash', 64)->nullable();
            $table->unique(['organization_id', 'idempotency_key'], 'sales_office_bulk_batches_idempotency_unique');
        });
    }

    public function down(): void
    {
        Schema::table('sales_office_bulk_action_batches', function (Blueprint $table): void {
            $table->dropUnique('sales_office_bulk_batches_idempotency_unique');
            $table->dropColumn(['idempotency_key', 'request_hash']);
        });
    }
};
