<?php

use App\Support\Migrations\WorkTimeEntriesSchema;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        WorkTimeEntriesSchema::preflight();
    }

    public function down(): void
    {
        throw new LogicException('Automatic destructive down is forbidden for Calendar worktime.');
    }
};
