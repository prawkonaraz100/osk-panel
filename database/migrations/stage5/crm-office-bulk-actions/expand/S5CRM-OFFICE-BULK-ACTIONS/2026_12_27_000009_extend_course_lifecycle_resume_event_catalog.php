<?php

use App\\Support\\Migrations\\ControlledMigrationContext;
use App\\Support\\Migrations\\TriggerGuards\\TrainingTriggerGuards;
use App\\Support\\Migrations\\TriggerWriteFence;
use Illuminate\\Database\\Migrations\\Migration;

return new class extends Migration
{
    public function up(): void
    {
        ControlledMigrationContext::assertActive('expand', 'S5CRM-OFFICE-BULK-ACTIONS');
        $guard = array_values(array_filter(
            TrainingTriggerGuards::definitions(),
            static fn (array $definition): bool => $definition['name'] === 'training_course_lifecycle_history_append_only',
        ));
        if (count($guard) !== 1) {
            throw new LogicException('The reviewed course lifecycle history guard must be defined exactly once.');
        }
        TriggerWriteFence::replaceReviewed('S5CRM-OFFICE-BULK-ACTIONS', $guard);
        TriggerWriteFence::assertInstalled('S5CRM-OFFICE-BULK-ACTIONS', $guard);
    }

    public function down(): void
    {
        throw new LogicException('Automatic destructive down is forbidden. Use an explicitly reviewed safe-down plan if one is ever proven safe.');
    }
};
