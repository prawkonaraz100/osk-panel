<?php

use App\Support\Migrations\ControlledMigrationContext;
use App\Support\Migrations\CrmCommunicationTemplatesSchema;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        ControlledMigrationContext::assertActive('expand', 'S5CRM-TBL-COMMUNICATION-TEMPLATES');
        CrmCommunicationTemplatesSchema::expand();
    }

    public function down(): void
    {
        throw new LogicException('Automatic destructive down is forbidden for CRM communication templates.');
    }
};
