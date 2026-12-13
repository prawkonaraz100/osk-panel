<?php

namespace App\Console\Commands;

use App\Support\Migrations\ControlledMigrationContext;
use App\Support\Migrations\MigrationExecutionJournal;
use App\Support\Migrations\PostgresMigrationLock;
use App\Support\Migrations\Stage5SalesCrmContactsMigrationPlan;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Throwable;

final class SalesCrmContactsMigrationCommand extends Command
{
    protected $signature = 'migration:stage5:sales-crm-contacts:controlled
        {--plan= : Exact Sales CRM contact migration plan identity}
        {--execution= : Exact Sales CRM execution identity}
        {--phase= : Explicit phase preflight|expand|validate}
        {--reviewed-resume=* : Node IDs explicitly reviewed after interruption}
        {--force}';

    protected $description = 'Run one registered Sales CRM contact migration phase under the shared PostgreSQL advisory lock.';

    public function handle(
        Stage5SalesCrmContactsMigrationPlan $plan,
        PostgresMigrationLock $lock,
        MigrationExecutionJournal $journal,
    ): int {
        $plan->validate();
        $phase = $this->option('phase');
        if (is_string($phase) === false || $phase === '') {
            $this->error('An explicit Sales CRM contact migration phase is required.');

            return self::FAILURE;
        }
        if ($this->option('plan') === $plan->identity() && $this->option('execution') === $plan->executionIdentity()) {
            // Exact plan and execution identities supplied.
        } else {
            $this->error('Sales CRM contact migration identity mismatch.');

            return self::FAILURE;
        }

        $steps = $plan->phaseSteps($phase);
        if (count($steps) === 0 || $lock->acquire() === false) {
            $this->error('No registered steps or another migration executor holds the shared PostgreSQL lock.');

            return self::FAILURE;
        }

        $executionIdentity = $plan->executionIdentity();
        $activeNode = null;
        $loadApplied = static function (): array {
            if (Schema::hasTable('migrations') === false) {
                return [];
            }
            $values = DB::table('migrations')->pluck('migration')->all();
            $names = [];
            foreach ($values as $value) {
                if (is_string($value) === false) {
                    throw new LogicException('Migration repository contains a non-string migration name.');
                }
                $names[] = $value;
            }

            return $names;
        };

        try {
            $applied = $loadApplied();
            $plan->assertPhaseEntry($phase, $applied);
            $resumeOption = $this->option('reviewed-resume');
            $reviewedResume = array_values(array_unique(array_filter($resumeOption, 'is_string')));
            $phaseNodes = array_column($steps, 'node_id');
            foreach ($reviewedResume as $nodeId) {
                if (in_array($nodeId, $phaseNodes, true) === false) {
                    $this->error('Reviewed-resume node is not registered in this phase.');

                    return self::FAILURE;
                }
            }

            $journal->append([
                'event' => 'migration_run_started',
                'plan_scope' => 'stage5_sales_crm_contacts',
                'plan_identity' => $plan->identity(),
                'execution_identity' => $executionIdentity,
                'phase' => $phase,
            ]);

            foreach ($steps as $step) {
                if (in_array($step['migration_name'], $applied, true)) {
                    continue;
                }

                $activeNode = $step['node_id'];
                $requiresReview = $step['restart_classification'] === 'manual_review'
                    && $journal->requiresReviewedResume($executionIdentity, $activeNode);
                if ($requiresReview && in_array($activeNode, $reviewedResume, true) === false) {
                    $this->error("Manual review is required before resuming {$activeNode}.");

                    return self::FAILURE;
                }
                if ($requiresReview) {
                    $journal->append([
                        'event' => 'migration_node_resume_authorized',
                        'plan_scope' => 'stage5_sales_crm_contacts',
                        'plan_identity' => $plan->identity(),
                        'execution_identity' => $executionIdentity,
                        'phase' => $phase,
                        'node_id' => $activeNode,
                    ]);
                }

                $journal->append([
                    'event' => 'migration_node_started',
                    'plan_scope' => 'stage5_sales_crm_contacts',
                    'plan_identity' => $plan->identity(),
                    'execution_identity' => $executionIdentity,
                    'phase' => $phase,
                    'node_id' => $activeNode,
                    'restart_classification' => $step['restart_classification'],
                ]);

                ControlledMigrationContext::enter($phase, $activeNode, $executionIdentity);
                try {
                    $exit = Artisan::call('migrate', [
                        '--path' => dirname($step['migration_file']),
                        '--force' => (bool) $this->option('force'),
                    ]);
                    $this->output->write(Artisan::output());
                } finally {
                    ControlledMigrationContext::leave();
                }

                if ($exit === self::SUCCESS) {
                    $applied = $loadApplied();
                    if (in_array($step['migration_name'], $applied, true) === false) {
                        throw new LogicException("Migration repository did not record {$activeNode}/{$phase}.");
                    }
                } else {
                    $journal->append([
                        'event' => 'migration_node_failed',
                        'plan_scope' => 'stage5_sales_crm_contacts',
                        'plan_identity' => $plan->identity(),
                        'execution_identity' => $executionIdentity,
                        'phase' => $phase,
                        'node_id' => $activeNode,
                        'exit_code' => $exit,
                    ]);

                    return $exit;
                }

                $journal->append([
                    'event' => 'migration_node_succeeded',
                    'plan_scope' => 'stage5_sales_crm_contacts',
                    'plan_identity' => $plan->identity(),
                    'execution_identity' => $executionIdentity,
                    'phase' => $phase,
                    'node_id' => $activeNode,
                ]);
                $activeNode = null;
            }

            $journal->append([
                'event' => 'migration_run_succeeded',
                'plan_scope' => 'stage5_sales_crm_contacts',
                'plan_identity' => $plan->identity(),
                'execution_identity' => $executionIdentity,
                'phase' => $phase,
            ]);

            return self::SUCCESS;
        } catch (Throwable $exception) {
            if (is_string($activeNode)) {
                try {
                    $journal->append([
                        'event' => 'migration_node_failed',
                        'plan_scope' => 'stage5_sales_crm_contacts',
                        'plan_identity' => $plan->identity(),
                        'execution_identity' => $executionIdentity,
                        'phase' => $phase,
                        'node_id' => $activeNode,
                        'exception' => $exception::class,
                    ]);
                } catch (Throwable) {
                }
            }

            $journal->append([
                'event' => 'migration_run_failed',
                'plan_scope' => 'stage5_sales_crm_contacts',
                'plan_identity' => $plan->identity(),
                'execution_identity' => $executionIdentity,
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
