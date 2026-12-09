<?php

use App\Support\Migrations\LearnerAuditActorSchema;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        LearnerAuditActorSchema::validate();
    }

    public function down(): void
    {
        throw new LogicException('Automatic destructive down is forbidden for learner audit actor migration.');
    }
};
