<?php

namespace App\Support\Migrations;

use LogicException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class Stage5SalesCrmSegmentsMigrationPlan
{
    public const PLAN_IDENTITY = 'fc9c0bc894859d20b015eef978592711ccfb77d7';

    public const EXECUTION_IDENTITY = 'sales-crm-segments-v1-2026-12-26';

    private const PLAN_FILE = 'database/migration-plan/stage5-sales-crm-segments-plan.json';

    private const REGISTRY_FILE = 'database/migration-plan/stage5-sales-crm-segments-implementations.json';

    private const REGISTRY_BLOB = '14f724c999dfc70963f388dd6ae7a73cbab66e66';

    private const AUTHORITY_FILE = 'specs/database/sales-crm-segments.yml';

    private const AUTHORITY_BLOB = '088aefa9578813e0073d58c0e7957996d8307453';

    private const ROOT = 'database/migrations/stage5/sales-crm-segments';

    private const OFFICE_ROOT = 'database/migrations/stage5/crm-office-bulk-actions';

    private const NODE = 'S5CRM-SEGMENTS';

    private const OFFICE_NODE = 'S5CRM-OFFICE-BULK-ACTIONS';

    private const PHASES = ['preflight', 'expand', 'validate'];

    /** @var array<string,mixed> */
    private array $registry;

    public function __construct()
    {
        $registry = json_decode((string) file_get_contents(base_path(self::REGISTRY_FILE)), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($registry)) {
            throw new LogicException('Sales CRM segments registry must decode to a map.');
        }
        $this->registry = $registry;
    }

    public function validate(): void
    {
        $prior = new Stage5CrmCommunicationTemplatesMigrationPlan;
        $prior->validate();
        $this->assert($prior->identity() === '43a56b264e341d5b6e4f4c7f274dc47444369273', 'CRM communication templates plan identity changed.');
        $this->assert($prior->executionIdentity() === 'crm-communication-templates-v1-2026-12-21', 'CRM communication templates execution identity changed.');
        $this->assert($this->blob(self::PLAN_FILE) === self::PLAN_IDENTITY, 'Sales CRM segments plan blob mismatch.');
        $this->assert($this->blob(self::REGISTRY_FILE) === self::REGISTRY_BLOB, 'Sales CRM segments registry blob mismatch.');
        $this->assert($this->blob(self::AUTHORITY_FILE) === self::AUTHORITY_BLOB, 'Sales CRM segments authority blob mismatch.');

        $registry = $this->registry;
        $this->assert(($registry['schema_version'] ?? null) === 1
            && ($registry['plan_git_blob'] ?? null) === self::PLAN_IDENTITY
            && ($registry['helper_git_blob'] ?? null) === $this->blob('app/Support/Migrations/SalesCrmSegmentsSchema.php')
            && ($registry['stage5_root'] ?? null) === self::ROOT
            && ($registry['additional_stage5_roots'] ?? null) === [self::OFFICE_ROOT]
            && ($registry['claim_any_DDL_implemented'] ?? null) === true, 'Sales CRM segments registry identity mismatch.');
        $this->assert(array_values(array_unique(array_column($registry['implemented_steps'] ?? [], 'phase'))) === self::PHASES, 'Sales CRM segments phase set mismatch.');

        $registered = [];
        foreach ($registry['implemented_steps'] as $step) {
            $nodeRoot = match ($step['node_id']) {
                self::NODE => self::ROOT,
                self::OFFICE_NODE => self::OFFICE_ROOT,
                default => null,
            };
            $this->assert($nodeRoot !== null
                && in_array($step['phase'], self::PHASES, true)
                && $step['restart_classification'] === 'manual_review'
                && $step['safe_down'] === false, 'Sales CRM segments migration step contract mismatch.');
            $this->assert(str_starts_with($step['migration_file'], $nodeRoot.'/'.$step['phase'].'/'.$step['node_id'].'/'), 'Sales CRM segments migration path mismatch.');
            $this->assert(pathinfo($step['migration_file'], PATHINFO_FILENAME) === $step['migration_name'], 'Sales CRM segments migration name mismatch.');
            $this->assert($this->blob($step['migration_file']) === $step['file_git_blob'], 'Sales CRM segments migration blob mismatch.');
            $registered[] = $step['migration_file'];
        }

        $actual = [];
        foreach ([self::ROOT, self::OFFICE_ROOT] as $root) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($root)));
            foreach ($iterator as $item) {
                if ($item->isFile() && $item->getExtension() === 'php') {
                    $actual[] = str_replace(DIRECTORY_SEPARATOR, '/', substr($item->getPathname(), strlen(base_path()) + 1));
                }
            }
        }
        sort($registered, SORT_STRING);
        sort($actual, SORT_STRING);
        $this->assert($actual === $registered, 'Unregistered or missing Sales CRM segments migration.');
        $this->assert((glob(base_path('database/migrations/*_*.php')) ?: []) === [], 'Default migrate discovery must remain empty.');
    }

    public function identity(): string
    {
        return self::PLAN_IDENTITY;
    }

    public function executionIdentity(): string
    {
        return self::EXECUTION_IDENTITY;
    }

    public function nodeCount(): int
    {
        return 2;
    }

    public function implementedNodeCount(): int
    {
        return count(array_unique(array_column($this->registry['implemented_steps'], 'node_id')));
    }

    public function implementedStepCount(): int
    {
        return count($this->registry['implemented_steps']);
    }

    /** @return list<array<string,mixed>> */
    public function phaseSteps(string $phase): array
    {
        $this->assert(in_array($phase, self::PHASES, true), 'Unknown Sales CRM segments migration phase.');

        return array_values(array_filter(
            $this->registry['implemented_steps'],
            static fn (array $step): bool => $step['phase'] === $phase,
        ));
    }

    /** @param list<string> $appliedMigrations */
    public function assertPhaseEntry(string $phase, array $appliedMigrations): void
    {
        $prior = new Stage5CrmCommunicationTemplatesMigrationPlan;
        foreach (['preflight', 'expand', 'validate'] as $priorPhase) {
            foreach ($prior->phaseSteps($priorPhase) as $step) {
                $this->assert(in_array($step['migration_name'], $appliedMigrations, true), 'CRM communication templates must be validated before segments.');
            }
        }

        $index = array_search($phase, self::PHASES, true);
        if (! is_int($index)) {
            throw new \InvalidArgumentException('Unknown Sales CRM segments migration phase.');
        }
        foreach (array_slice(self::PHASES, 0, $index) as $priorPhase) {
            foreach ($this->phaseSteps($priorPhase) as $step) {
                $this->assert(in_array($step['migration_name'], $appliedMigrations, true), 'Earlier Sales CRM segments phase is incomplete.');
            }
        }
    }

    /** @return array<string,mixed> */
    public function summary(): array
    {
        return [
            'plan_identity' => $this->identity(),
            'execution_identity' => $this->executionIdentity(),
            'authority_blob' => self::AUTHORITY_BLOB,
            'nodes' => $this->nodeCount(),
            'implemented_nodes' => $this->implementedNodeCount(),
            'implemented_steps' => $this->implementedStepCount(),
            'phase_order' => self::PHASES,
        ];
    }

    private function blob(string $path): string
    {
        $this->assert(is_file(base_path($path)), 'Missing registered Sales CRM segments file: '.$path);
        $bytes = (string) file_get_contents(base_path($path));

        return sha1('blob '.strlen($bytes).chr(0).$bytes);
    }

    private function assert(bool $condition, string $message): void
    {
        if (! $condition) {
            throw new LogicException($message);
        }
    }
}
