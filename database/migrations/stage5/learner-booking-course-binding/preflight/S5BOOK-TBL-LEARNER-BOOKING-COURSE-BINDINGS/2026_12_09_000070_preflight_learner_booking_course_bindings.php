<?php

use App\Support\Migrations\LearnerBookingCourseBindingSchema;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        LearnerBookingCourseBindingSchema::preflight();
    }

    public function down(): void
    {
        throw new LogicException('Automatic destructive down is forbidden for learner booking course binding.');
    }
};
