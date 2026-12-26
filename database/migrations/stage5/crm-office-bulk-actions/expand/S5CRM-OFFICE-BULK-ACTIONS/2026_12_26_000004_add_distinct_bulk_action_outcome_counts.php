<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_office_bulk_action_batches', function (Blueprint $table): void {
            $table->unsignedSmallInteger('conflict_count')->default(0);
            $table->unsignedSmallInteger('denied_count')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('sales_office_bulk_action_batches', function (Blueprint $table): void {
            $table->dropColumn(['conflict_count', 'denied_count']);
        });
    }
};
