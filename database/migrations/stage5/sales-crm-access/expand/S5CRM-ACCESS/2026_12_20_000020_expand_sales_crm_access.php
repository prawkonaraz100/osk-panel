<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organization_feature_access', function (Blueprint $table): void {
            $table->uuid('organization_id');
            $table->string('feature_code', 64);
            $table->boolean('enabled')->default(false);
            $table->unsignedInteger('version')->default(1);
            $table->timestampTz('created_at');
            $table->timestampTz('updated_at');
            $table->primary(['organization_id', 'feature_code'], 'organization_feature_access_pk');
            $table->foreign('organization_id', 'organization_feature_access_org_fk')
                ->references('id')->on('organizations')->cascadeOnDelete();
        });
        DB::statement("ALTER TABLE organization_feature_access ADD CONSTRAINT organization_feature_access_feature_code_check CHECK (feature_code = 'sales_crm')");
        DB::statement('ALTER TABLE organization_feature_access ADD CONSTRAINT organization_feature_access_version_check CHECK (version >= 1)');
    }
};
