<?php

namespace App\Console\Commands;

use App\Support\Migrations\ControlledMigrationContext;
use App\Support\Migrations\MigrationExecutionJournal;
use App\Support\Migrations\PostgresMigrationLock;
use App\Support\Migrations\Stage5PublicInquiriesMigrationPlan;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class PublicInquiriesMigrationCommand extends Command
{
    protected $signature = 'migration:stage5:public-inquiries:controlled
        {--plan= : Exact public inquiries migration plan identity}
        {--execution= : Exact public inquiries execution identity}
        {--phase= : Explicit phase preflight|expand|validate}
        {--reviewed-resume=* : Node IDs explicitly reviewed after interruption}
        {--force}';

    protected $description = 'Run one registered public inquiries migration phase under the shared PostgreSQL advisory lock.';

    public function handle(Stage5PublicInquiriesMigrationPlan $plan, PostgresMigrationLock $lock, MigrationExecutionJournal $journal): int
    {
        $plan->validate();
        $phase = $this->option('phase');
        if (! is_string($phase) || $phase === '' || $this->option('plan') !== $plan->identity()
            || $this->option('execution') !== $plan->executionIdentity()) {
            $this->error('An exact public inquiries plan, execution identity and explicit phase are required.');

            return self::FAILURE;
        }
        $steps = $plan->phaseSteps($phase);
        if ($steps === [] || ! $lock->acquire()) {
            $this->error('No registered steps or another migration executor holds the shared PostgreSQL lock.');

            return self::FAILURE;
        }
        $execution = $plan->executionIdentity();
        $applied = static function (): array {
            if (! Schema::hasTable('migrations')) {
                return [];
            }

            return array_values(array_map(
                static fn (mixed $migration): string => (string) $migration,
                DB::table('migrations')->pluck('migration')->all(),
            ));
        };
        try {
            $plan->assertPhaseEntry($phase, $applied());
            $reviewed = array_values(array_unique(array_filter($this->option('reviewed-resume'), 'is_string')));
            foreach ($reviewed as $node) {
                if (! in_array($node, array_column($steps, 'node_id'), true)) {
                    $this->error('Reviewed-resume node is not registered in this phase.');

                    return self::FAILURE;
                }
            }
            $journal->append(['event' => 'migration_run_started', 'plan_scope' => 'stage5_public_inquiries',
                'plan_identity' => $plan->identity(), 'execution_identity' => $execution, 'phase' => $phase]);
            foreach ($steps as $step) {
                if (in_array($step['migration_name'], $applied(), true)) {
                    continue;
                }
                $node = $step['node_id'];
                if ($journal->requiresReviewedResume($execution, $node) && ! in_array($node, $reviewed, true)) {
                    $this->error("Manual review is required before resuming {$node}.");

                    return self::FAILURE;
                }
                $journal->append(['event' => 'migration_node_started', 'plan_scope' => 'stage5_public_inquiries',
                    'plan_identity' => $plan->identity(), 'execution_identity' => $execution, 'phase' => $phase, 'node_id' => $node]);
                ControlledMigrationContext::enter($phase, $node, $execution);
                try {
                    $exit = Artisan::call('migrate', ['--path' => dirname($step['migration_file']), '--force' => (bool) $this->option('force')]);
                    $this->output->write(Artisan::output());
                } finally {
                    ControlledMigrationContext::leave();
                }
                if ($exit !== self::SUCCESS || ! in_array($step['migration_name'], $applied(), true)) {
                    $journal->append(['event' => 'migration_node_failed', 'plan_scope' => 'stage5_public_inquiries',
                        'plan_identity' => $plan->identity(), 'execution_identity' => $execution, 'phase' => $phase, 'node_id' => $node]);

                    return $exit === self::SUCCESS ? self::FAILURE : $exit;
                }
                $journal->append(['event' => 'migration_node_succeeded', 'plan_scope' => 'stage5_public_inquiries',
                    'plan_identity' => $plan->identity(), 'execution_identity' => $execution, 'phase' => $phase, 'node_id' => $node]);
            }
            $journal->append(['event' => 'migration_run_succeeded', 'plan_scope' => 'stage5_public_inquiries',
                'plan_identity' => $plan->identity(), 'execution_identity' => $execution, 'phase' => $phase]);

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $journal->append(['event' => 'migration_run_failed', 'plan_scope' => 'stage5_public_inquiries',
                'plan_identity' => $plan->identity(), 'execution_identity' => $execution, 'phase' => $phase,
                'exception' => $exception::class]);
            throw $exception;
        } finally {
            ControlledMigrationContext::leave();
            $lock->release();
        }
    }
}
