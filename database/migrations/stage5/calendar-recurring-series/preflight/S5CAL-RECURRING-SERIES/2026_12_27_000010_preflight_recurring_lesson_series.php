<?php

use App\Support\Migrations\RecurringLessonSeriesSchema;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        RecurringLessonSeriesSchema::preflight();
    }

    public function down(): void
    {
        throw new LogicException('Automatic destructive down is forbidden for recurring lesson series.');
    }
};
