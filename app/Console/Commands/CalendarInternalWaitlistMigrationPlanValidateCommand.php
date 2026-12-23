<?php

namespace App\\Console\\Commands;

use App\\Support\\Migrations\\Stage5CalendarInternalWaitlistMigrationPlan;
use Illuminate\\Console\\Command;
use Throwable;

final class CalendarInternalWaitlistMigrationPlanValidateCommand extends Command
{
    protected $signature = 'migration:stage5:calendar-waitlist:plan:validate {--json}';

    protected $description = 'Validate the registered calendar waitlist migration authority and implementation blobs.';

    public function handle(Stage5CalendarInternalWaitlistMigrationPlan $plan): int
    {
        try {
            $plan->validate();
            $result = [
                'status' => 'valid',
                'plan_scope' => 'stage5_calendar_internal_waitlist',
                'plan_identity' => $plan->identity(),
                'execution_identity' => $plan->executionIdentity(),
                'phases' => ['preflight', 'expand', 'validate'],
            ];

            if ($this->option('json')) {
                $this->line(json_encode($result, JSON_THROW_ON_ERROR));
            } else {
                $this->info('Calendar internal waitlist migration plan is valid.');
            }

            return self::SUCCESS;
        } catch (Throwable $exception) {
            if ($this->option('json')) {
                $this->line(json_encode([
                    'status' => 'invalid',
                    'plan_scope' => 'stage5_calendar_internal_waitlist',
                    'error' => $exception->getMessage(),
                ], JSON_THROW_ON_ERROR));
            } else {
                $this->error($exception->getMessage());
            }

            return self::FAILURE;
        }
    }
}
