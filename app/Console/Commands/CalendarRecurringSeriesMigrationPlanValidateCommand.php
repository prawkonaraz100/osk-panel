<?php

namespace App\Console\Commands;

use App\Support\Migrations\Stage5CalendarRecurringSeriesMigrationPlan;
use Illuminate\Console\Command;
use Throwable;

final class CalendarRecurringSeriesMigrationPlanValidateCommand extends Command
{
    protected $signature = 'migration:stage5:calendar-recurring-series:plan:validate {--json}';

    protected $description = 'Validate the recurring lesson series Stage-5 migration authority and implementation registry.';

    public function handle(Stage5CalendarRecurringSeriesMigrationPlan $plan): int
    {
        try {
            $plan->validate();
            $result = [
                'status' => 'valid',
                'plan_scope' => 'stage5_calendar_recurring_series',
                'plan_identity' => $plan->identity(),
                'execution_identity' => $plan->executionIdentity(),
                'phases' => ['preflight', 'expand', 'validate'],
            ];
            if ($this->option('json')) {
                $this->line(json_encode($result, JSON_THROW_ON_ERROR));
            } else {
                $this->info('Recurring lesson series migration plan is valid.');
            }

            return self::SUCCESS;
        } catch (Throwable $exception) {
            if ($this->option('json')) {
                $this->line(json_encode(['status' => 'invalid', 'plan_scope' => 'stage5_calendar_recurring_series', 'error' => $exception->getMessage()], JSON_THROW_ON_ERROR));
            } else {
                $this->error($exception->getMessage());
            }

            return self::FAILURE;
        }
    }
}
