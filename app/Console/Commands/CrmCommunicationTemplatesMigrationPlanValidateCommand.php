<?php

namespace App\Console\Commands;

use App\Support\Migrations\Stage5CrmCommunicationTemplatesMigrationPlan;
use Illuminate\Console\Command;
use Throwable;

final class CrmCommunicationTemplatesMigrationPlanValidateCommand extends Command
{
    protected $signature = 'migration:stage5:crm-communication-templates:plan:validate {--json}';

    protected $description = 'Validate the registered CRM communication templates migration authority and implementation blobs.';

    public function handle(Stage5CrmCommunicationTemplatesMigrationPlan $plan): int
    {
        try {
            $plan->validate();
            $result = [
                'status' => 'valid',
                'plan_scope' => 'stage5_crm_communication_templates',
                'plan_identity' => $plan->identity(),
                'execution_identity' => $plan->executionIdentity(),
                'phases' => ['preflight', 'expand', 'validate'],
            ];

            if ($this->option('json')) {
                $this->line(json_encode($result, JSON_THROW_ON_ERROR));
            } else {
                $this->info('CRM communication templates migration plan is valid.');
            }

            return self::SUCCESS;
        } catch (Throwable $exception) {
            if ($this->option('json')) {
                $this->line(json_encode([
                    'status' => 'invalid',
                    'plan_scope' => 'stage5_crm_communication_templates',
                    'error' => $exception->getMessage(),
                ], JSON_THROW_ON_ERROR));
            } else {
                $this->error($exception->getMessage());
            }

            return self::FAILURE;
        }
    }
}
