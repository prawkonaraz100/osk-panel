<?php

use App\Support\Migrations\SalesCrmLeadsSchema;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        SalesCrmLeadsSchema::preflight();
    }

    public function down(): void
    {
        throw new LogicException('Automatic destructive down is forbidden for Sales CRM.');
    }
};
