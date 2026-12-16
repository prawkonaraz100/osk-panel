<?php

namespace App\Console\Commands;

use App\Support\Migrations\Stage5GroupTheoryAttendanceMigrationPlan;
use Illuminate\Console\Command;
use Throwable;

final class GroupTheoryAttendanceMigrationPlanValidateCommand extends Command
{
    protected $signature = 'migration:stage5:group-theory-attendance:plan:validate {--json}';

    protected $description = 'Validate the registered A14 group theory attendance migration authority and implementation blobs.';

    public function handle(Stage5GroupTheoryAttendanceMigrationPlan $plan): int
    {
        try {
            $plan->validate();
            $result = [
                'status' => 'valid',
                'plan_scope' => 'stage5_group_theory_attendance',
                'plan_identity' => $plan->identity(),
                'execution_identity' => $plan->executionIdentity(),
                'phases' => ['preflight', 'expand', 'validate'],
            ];

            if ($this->option('json')) {
                $this->line(json_encode($result, JSON_THROW_ON_ERROR));
            } else {
                $this->info('A14 group theory attendance migration plan is valid.');
            }

            return self::SUCCESS;
        } catch (Throwable $exception) {
            if ($this->option('json')) {
                $this->line(json_encode([
                    'status' => 'invalid',
                    'plan_scope' => 'stage5_group_theory_attendance',
                    'error' => $exception->getMessage(),
                ], JSON_THROW_ON_ERROR));
            } else {
                $this->error($exception->getMessage());
            }

            return self::FAILURE;
        }
    }
}
