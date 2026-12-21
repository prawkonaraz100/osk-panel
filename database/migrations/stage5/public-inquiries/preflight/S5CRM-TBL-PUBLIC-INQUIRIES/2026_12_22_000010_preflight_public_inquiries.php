<?php

use App\Support\Migrations\ControlledMigrationContext;
use App\Support\Migrations\PublicInquiriesSchema;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        ControlledMigrationContext::assertActive('preflight', 'S5CRM-TBL-PUBLIC-INQUIRIES');
        PublicInquiriesSchema::preflight();
    }

    public function down(): void
    {
        throw new LogicException('Automatic destructive down is forbidden for public inquiries.');
    }
};
