<?php

namespace App\Console\Commands;

use App\Support\Migrations\ControlledMigrationContext;
use App\Support\Migrations\MigrationExecutionJournal;
use App\Support\Migrations\PostgresMigrationLock;
use App\Support\Migrations\Stage5GroupTheoryAttendanceMigrationPlan;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

final class GroupTheoryAttendanceMigrationCommand extends Command
{
    protected $signature = 'migration:stage5:group-theory-attendance:controlled
        {--plan= : Exact A14 migration plan identity}
        {--execution= : Exact A14 execution identity}
        {--phase= : Explicit phase preflight|expand|validate}
        {--reviewed-resume=* : Node IDs explicitly reviewed after interruption}
        {--force}';

    protected $description = 'Run one registered A14 PostgreSQL migration phase under the shared advisory lock.';

    public function handle(
        Stage5GroupTheoryAttendanceMigrationPlan $plan,
        PostgresMigrationLock $lock,
        MigrationExecutionJournal $journal,
    ): int {
        $plan->validate();
        $phase = $this->option('phase');
        if (! is_string($phase) || $phase === '' || $this->option('plan') !== $plan->identity()
            || $this->option('execution') !== $plan->executionIdentity()) {
            $this->error('Explicit A14 phase, plan identity and execution identity are required.');
            return self::FAILURE;
        }
        $steps = $plan->phaseSteps($phase);
        if (count($steps) !== 1 || ! $lock->acquire()) {
            $this->error('A14 phase has no exact registered step or another migration executor holds the shared lock.');
            return self::FAILURE;
        }
        $loadApplied = static function (): array {
            if (! Schema::hasTable('migrations')) {
                return [];
            }
            return DB::table('migrations')->pluck('migration')->map(static fn ($name): string => (string) $name)->all();
        };
        try {
            $plan->assertPhaseEntry($phase, $loadApplied());
            $journal->append([
                'event' => 'migration_run_started',
                'plan_scope' => 'stage5_group_theory_attendance',
                'plan_identity' => $plan->identity(),
                'execution_identity' => $plan->executionIdentity(),
                'phase' => $phase,
            ]);
            $resumeOption = $this->option('reviewed-resume');
            $reviewedResume = array_values(array_unique(array_filter($resumeOption, 'is_string')));
            $phaseNodes = array_column($steps, 'node_id');
            foreach ($reviewedResume as $nodeId) {
                if (! in_array($nodeId, $phaseNodes, true)) {
                    $this->error('Reviewed-resume node is not registered in this A14 phase.');

                    return self::FAILURE;
                }
            }

            foreach ($steps as $step) {
                if (in_array($step['migration_name'], $loadApplied(), true)) {
                    continue;
                }

                $requiresReview = $step['restart_classification'] === 'manual_review'
                    && $journal->requiresReviewedResume($plan->executionIdentity(), $step['node_id']);
                if ($requiresReview && ! in_array($step['node_id'], $reviewedResume, true)) {
                    $this->error('Manual review is required before resuming A14 node '.$step['node_id'].'.');

                    return self::FAILURE;
                }
                if ($requiresReview) {
                    $journal->append([
                        'event' => 'migration_node_resume_authorized',
                        'plan_scope' => 'stage5_group_theory_attendance',
                        'plan_identity' => $plan->identity(),
                        'execution_identity' => $plan->executionIdentity(),
                        'phase' => $phase,
                        'node_id' => $step['node_id'],
                    ]);
                }

                $journal->append([
                    'event' => 'migration_node_started',
                    'plan_scope' => 'stage5_group_theory_attendance',
                    'plan_identity' => $plan->identity(),
                    'execution_identity' => $plan->executionIdentity(),
                    'phase' => $phase,
                    'node_id' => $step['node_id'],
                ]);
                ControlledMigrationContext::enter($phase, $step['node_id'], $plan->executionIdentity());
                try {
                    $exit = Artisan::call('migrate', [
                        '--path' => dirname($step['migration_file']),
                        '--force' => (bool) $this->option('force'),
                    ]);
                    $this->output->write(Artisan::output());
                } finally {
                    ControlledMigrationContext::leave();
                }
                if ($exit !== self::SUCCESS || ! in_array($step['migration_name'], $loadApplied(), true)) {
                    $journal->append([
                        'event' => 'migration_node_failed',
                        'plan_scope' => 'stage5_group_theory_attendance',
                        'plan_identity' => $plan->identity(),
                        'execution_identity' => $plan->executionIdentity(),
                        'phase' => $phase,
                        'node_id' => $step['node_id'],
                        'exit_code' => $exit,
                    ]);
                    return $exit === self::SUCCESS ? self::FAILURE : $exit;
                }
                $journal->append([
                    'event' => 'migration_node_succeeded',
                    'plan_scope' => 'stage5_group_theory_attendance',
                    'plan_identity' => $plan->identity(),
                    'execution_identity' => $plan->executionIdentity(),
                    'phase' => $phase,
                    'node_id' => $step['node_id'],
                ]);
            }
            $journal->append([
                'event' => 'migration_run_succeeded',
                'plan_scope' => 'stage5_group_theory_attendance',
                'plan_identity' => $plan->identity(),
                'execution_identity' => $plan->executionIdentity(),
                'phase' => $phase,
            ]);
            return self::SUCCESS;
        } catch (\Throwable $exception) {
            $journal->append([
                'event' => 'migration_run_failed',
                'plan_scope' => 'stage5_group_theory_attendance',
                'plan_identity' => $plan->identity(),
                'execution_identity' => $plan->executionIdentity(),
                'phase' => $phase,
                'exception' => $exception::class,
            ]);
            throw $exception;
        } finally {
            ControlledMigrationContext::leave();
            $lock->release();
        }
    }
}
