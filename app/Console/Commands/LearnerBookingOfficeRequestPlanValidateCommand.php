<?php

namespace App\Console\Commands;

use App\Support\Migrations\Stage5LearnerBookingOfficeRequestMigrationPlan;
use Illuminate\Console\Command;

final class LearnerBookingOfficeRequestPlanValidateCommand extends Command
{
    protected $signature = 'migration:stage5:learner-booking-requests:plan:validate {--json}';

    protected $description = 'Validate the learner booking request Stage-5 migration authority and implementation registry.';

    public function handle(Stage5LearnerBookingOfficeRequestMigrationPlan $plan): int
    {
        $plan->validate();
        if ($this->option('json')) {
            $this->line(json_encode($plan->summary(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        } else {
            $this->info('LEARNER_BOOKING_REQUEST_MIGRATION_PLAN=PASS');
            $this->line('plan_identity='.$plan->identity());
            $this->line('execution_identity='.$plan->executionIdentity());
            $this->line('nodes='.$plan->nodeCount());
            $this->line('implemented_nodes='.$plan->implementedNodeCount());
            $this->line('implemented_steps='.$plan->implementedStepCount());
        }

        return self::SUCCESS;
    }
}
