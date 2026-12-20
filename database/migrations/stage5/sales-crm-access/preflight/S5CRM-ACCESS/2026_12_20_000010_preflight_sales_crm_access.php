<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use LogicException;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('organizations') || ! Schema::hasTable('organization_memberships')) {
            throw new LogicException('Sales CRM access requires the canonical organization and membership tables.');
        }
        if (Schema::hasTable('organization_feature_access')) {
            throw new LogicException('organization_feature_access already exists; inspect the schema before resuming.');
        }
    }
};
