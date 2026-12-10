<?php

use App\Support\Migrations\OrganizationExpenseSchema;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        OrganizationExpenseSchema::preflight();
    }

    public function down(): void
    {
        throw new LogicException('Automatic destructive down is forbidden for organization expenses.');
    }
};
