<?php

use App\Support\Migrations\LearnerBookingOfficeRequestSchema;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        LearnerBookingOfficeRequestSchema::preflight();
    }

    public function down(): void
    {
        throw new LogicException('Automatic destructive down is forbidden for learner booking office requests.');
    }
};
