<?php

namespace App\Console\Commands;

use App\Support\Migrations\ControlledMigrationContext;
use App\Support\Migrations\MigrationExecutionJournal;
use App\Support\Migrations\PostgresMigrationLock;
use App\Support\Migrations\Stage5CrmCommunicationTemplatesMigrationPlan;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class CrmCommunicationTemplatesMigrationCommand extends Command
{
    protected $signature = 'migration:stage5:crm-communication-templates:controlled {--plan=} {--execution=} {--phase=} {--reviewed-resume=*} {--force}';

    protected $description = 'Run one registered CRM communication templates Stage-5 migration phase.';

    public function handle(
        Stage5CrmCommunicationTemplatesMigrationPlan $plan,
        PostgresMigrationLock $lock,
        MigrationExecutionJournal $journal,
    ): int {
        $plan->validate();
        $phase = $this->option('phase');

        if (! is_string($phase) || $phase === '' || $this->option('plan') !== $plan->identity() || $this->option('execution') !== $plan->executionIdentity()) {
            $this->error('Exact plan, execution identity and phase are required.');

            return self::FAILURE;
        }

        $steps = $plan->phaseSteps($phase);
        if ($steps === []) {
            $this->error('No registered steps for the selected phase.');

            return self::FAILURE;
        }

        if (! $lock->acquire()) {
            $this->error('Migration lock unavailable.');

            return self::FAILURE;
        }

        $applied = static function (): array {
            if (! Schema::hasTable('migrations')) {
                return [];
            }

            return array_values(array_map(
                static fn ($migration): string => (string) $migration,
                DB::table('migrations')->pluck('migration')->all(),
            ));
        };

        try {
            $plan->assertPhaseEntry($phase, $applied());
            $journal->append([
                'event' => 'migration_run_started',
                'plan_scope' => 'stage5_crm_communication_templates',
                'plan_identity' => $plan->identity(),
                'execution_identity' => $plan->executionIdentity(),
                'phase' => $phase,
            ]);

            foreach ($steps as $step) {
                if (in_array($step['migration_name'], $applied(), true)) {
                    continue;
                }

                $node = $step['node_id'];
                if ($journal->requiresReviewedResume($plan->executionIdentity(), $node) && ! in_array($node, $this->option('reviewed-resume'), true)) {
                    $this->error("Manual review required for {$node}.");

                    return self::FAILURE;
                }

                ControlledMigrationContext::enter($phase, $node, $plan->executionIdentity());
                try {
                    $exit = Artisan::call('migrate', [
                        '--path' => dirname($step['migration_file']),
                        '--force' => (bool) $this->option('force'),
                    ]);
                    $this->output->write(Artisan::output());
                } finally {
                    ControlledMigrationContext::leave();
                }

                if ($exit !== self::SUCCESS || ! in_array($step['migration_name'], $applied(), true)) {
                    return self::FAILURE;
                }
            }

            $journal->append([
                'event' => 'migration_run_succeeded',
                'plan_scope' => 'stage5_crm_communication_templates',
                'plan_identity' => $plan->identity(),
                'execution_identity' => $plan->executionIdentity(),
                'phase' => $phase,
            ]);

            return self::SUCCESS;
        } finally {
            ControlledMigrationContext::leave();
            $lock->release();
        }
    }
}
