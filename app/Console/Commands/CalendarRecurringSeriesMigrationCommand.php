<?php

namespace App\Console\Commands;

use App\Support\Migrations\ControlledMigrationContext;
use App\Support\Migrations\MigrationExecutionJournal;
use App\Support\Migrations\PostgresMigrationLock;
use App\Support\Migrations\Stage5CalendarRecurringSeriesMigrationPlan;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Throwable;

final class CalendarRecurringSeriesMigrationCommand extends Command
{
    protected $signature = 'migration:stage5:calendar-recurring-series:controlled
        {--plan= : Exact recurring series migration plan identity}
        {--execution= : Exact recurring series execution identity}
        {--phase= : Explicit phase preflight|expand|validate}
        {--reviewed-resume=* : Node IDs explicitly reviewed after interruption}
        {--force}';

    protected $description = 'Run one registered recurring lesson series Stage-5 migration phase under the shared PostgreSQL advisory lock.';

    public function handle(Stage5CalendarRecurringSeriesMigrationPlan $plan, PostgresMigrationLock $lock, MigrationExecutionJournal $journal): int
    {
        $plan->validate();
        $phase = $this->option('phase');
        if (! is_string($phase) || $phase === '' || $this->option('plan') !== $plan->identity() || $this->option('execution') !== $plan->executionIdentity()) {
            $this->error('Explicit phase and exact recurring series plan/execution identities are required.');

            return self::FAILURE;
        }
        $steps = $plan->phaseSteps($phase);
        if ($steps === [] || ! $lock->acquire()) {
            $this->error('No registered steps or another Stage-5 migration holds the shared PostgreSQL lock.');

            return self::FAILURE;
        }
        /** @return list<string> */
        $loadApplied = static function (): array {
            if (! Schema::hasTable('migrations')) {
                return [];
            }
            $values = DB::table('migrations')->pluck('migration')->all();
            $applied = [];
            foreach ($values as $value) {
                if (! is_string($value)) {
                    throw new LogicException('Migration repository contains a non-string migration name.');
                }
                $applied[] = $value;
            }

            return $applied;
        };
        $activeNode = null;
        try {
            $plan->assertPhaseEntry($phase, $loadApplied());
            $reviewed = array_values(array_unique(array_filter($this->option('reviewed-resume'), 'is_string')));
            $phaseNodes = array_column($steps, 'node_id');
            foreach ($reviewed as $nodeId) {
                if (! in_array($nodeId, $phaseNodes, true)) {
                    throw new LogicException('Reviewed-resume node is not registered in this phase.');
                }
            }
            $journal->append(['event' => 'migration_run_started', 'plan_scope' => 'stage5_calendar_recurring_series', 'plan_identity' => $plan->identity(), 'execution_identity' => $plan->executionIdentity(), 'phase' => $phase]);
            foreach ($steps as $step) {
                if (in_array($step['migration_name'], $loadApplied(), true)) {
                    continue;
                }
                $activeNode = $step['node_id'];
                $requiresReview = $step['restart_classification'] === 'manual_review' && $journal->requiresReviewedResume($plan->executionIdentity(), $activeNode);
                if ($requiresReview && ! in_array($activeNode, $reviewed, true)) {
                    throw new LogicException("Manual review is required before resuming {$activeNode}.");
                }
                if ($requiresReview) {
                    $journal->append(['event' => 'migration_node_resume_authorized', 'plan_scope' => 'stage5_calendar_recurring_series', 'plan_identity' => $plan->identity(), 'execution_identity' => $plan->executionIdentity(), 'phase' => $phase, 'node_id' => $activeNode]);
                }
                $journal->append(['event' => 'migration_node_started', 'plan_scope' => 'stage5_calendar_recurring_series', 'plan_identity' => $plan->identity(), 'execution_identity' => $plan->executionIdentity(), 'phase' => $phase, 'node_id' => $activeNode, 'restart_classification' => $step['restart_classification']]);
                ControlledMigrationContext::enter($phase, $activeNode, $plan->executionIdentity());
                try {
                    $exit = Artisan::call('migrate', ['--path' => dirname($step['migration_file']), '--force' => (bool) $this->option('force')]);
                    $this->output->write(Artisan::output());
                } finally {
                    ControlledMigrationContext::leave();
                }
                if ($exit !== self::SUCCESS || ! in_array($step['migration_name'], $loadApplied(), true)) {
                    $journal->append(['event' => 'migration_node_failed', 'plan_scope' => 'stage5_calendar_recurring_series', 'plan_identity' => $plan->identity(), 'execution_identity' => $plan->executionIdentity(), 'phase' => $phase, 'node_id' => $activeNode, 'exit_code' => $exit]);

                    return $exit === self::SUCCESS ? self::FAILURE : $exit;
                }
                $journal->append(['event' => 'migration_node_succeeded', 'plan_scope' => 'stage5_calendar_recurring_series', 'plan_identity' => $plan->identity(), 'execution_identity' => $plan->executionIdentity(), 'phase' => $phase, 'node_id' => $activeNode]);
                $activeNode = null;
            }
            $journal->append(['event' => 'migration_run_succeeded', 'plan_scope' => 'stage5_calendar_recurring_series', 'plan_identity' => $plan->identity(), 'execution_identity' => $plan->executionIdentity(), 'phase' => $phase]);

            return self::SUCCESS;
        } catch (Throwable $exception) {
            if (is_string($activeNode)) {
                $journal->append(['event' => 'migration_node_failed', 'plan_scope' => 'stage5_calendar_recurring_series', 'plan_identity' => $plan->identity(), 'execution_identity' => $plan->executionIdentity(), 'phase' => $phase, 'node_id' => $activeNode, 'exception' => $exception::class]);
            }
            $journal->append(['event' => 'migration_run_failed', 'plan_scope' => 'stage5_calendar_recurring_series', 'plan_identity' => $plan->identity(), 'execution_identity' => $plan->executionIdentity(), 'phase' => $phase, 'exception' => $exception::class]);
            throw $exception;
        } finally {
            ControlledMigrationContext::leave();
            $lock->release();
        }
    }
}
