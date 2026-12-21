<?php

use App\Support\Migrations\ControlledMigrationContext;
use App\Support\Migrations\CrmRecordNotesSchema;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        ControlledMigrationContext::assertActive('validate', 'S5CRM-TBL-RECORD-NOTES');
        CrmRecordNotesSchema::validate();
    }

    public function down(): void
    {
        throw new LogicException('Automatic destructive down is forbidden for CRM record notes and attachments.');
    }
};
