<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('sales_office_bulk_action_previews', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->index();
            $table->uuid('actor_membership_id');
            $table->string('subject_type', 16);
            $table->uuid('segment_id');
            $table->string('action', 48);
            $table->json('record_ids');
            $table->json('record_context');
            $table->json('action_payload');
            $table->char('selection_hash', 64);
            $table->timestampTz('expires_at');
            $table->timestampTz('consumed_at')->nullable();
            $table->timestampsTz();
            $table->index(['organization_id', 'expires_at']);
        });
        Schema::create('sales_office_bulk_action_batches', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->index();
            $table->uuid('preview_id')->unique();
            $table->uuid('actor_membership_id');
            $table->string('subject_type', 16);
            $table->uuid('segment_id');
            $table->string('action', 48);
            $table->unsignedSmallInteger('total_count');
            $table->unsignedSmallInteger('success_count')->default(0);
            $table->unsignedSmallInteger('failure_count')->default(0);
            $table->timestampTz('executed_at');
            $table->timestampsTz();
            $table->index(['organization_id', 'executed_at']);
        });
        Schema::create('sales_office_bulk_action_results', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->index();
            $table->uuid('batch_id');
            $table->uuid('record_id');
            $table->string('subject_type', 16);
            $table->string('status', 16);
            $table->string('reason', 500)->nullable();
            $table->json('effect')->nullable();
            $table->timestampTz('created_at');
            $table->unique(['batch_id', 'record_id']);
            $table->index(['organization_id', 'batch_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_office_bulk_action_results');
        Schema::dropIfExists('sales_office_bulk_action_batches');
        Schema::dropIfExists('sales_office_bulk_action_previews');
    }
};
