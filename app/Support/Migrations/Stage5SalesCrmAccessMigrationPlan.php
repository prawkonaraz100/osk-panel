<?php

namespace App\Support\Migrations;

use LogicException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * @phpstan-type SalesCrmAccessStep array{node_id:string,phase:string,migration_file:string,migration_name:string,file_git_blob:string,restart_classification:string,safe_down:bool}
 * @phpstan-type SalesCrmAccessRegistry array{schema_version:int,plan_git_blob:string,authority_git_blob:string,stage5_root:string,implemented_steps:list<SalesCrmAccessStep>,claim_any_DDL_implemented:bool}
 */
final class Stage5SalesCrmAccessMigrationPlan
{
    public const PLAN_IDENTITY = '8169c69e470f1074b220f76337883d46ce7b776f';

    public const EXECUTION_IDENTITY = 'sales-crm-access-v1-2026-12-20';

    private const PLAN_FILE = 'database/migration-plan/stage5-sales-crm-access-plan.json';

    private const PLAN_BLOB = self::PLAN_IDENTITY;

    private const REGISTRY_FILE = 'database/migration-plan/stage5-sales-crm-access-implementations.json';

    private const REGISTRY_BLOB = '7306999d562b72d02a8d08c3124a0663674a6bd1';

    private const AUTHORITY_FILE = 'specs/database/sales-crm-organization-access.yml';

    private const AUTHORITY_BLOB = '002a7d0a7eb66d2781d24411672b2655eae4f053';

    private const ROOT = 'database/migrations/stage5/sales-crm-access';

    private const NODE = 'S5CRM-ACCESS';

    private const PHASES = ['preflight', 'expand', 'validate'];

    /** @var SalesCrmAccessRegistry */
    private array $registry;

    public function __construct()
    {
        /** @var SalesCrmAccessRegistry $registry */
        $registry = json_decode((string) file_get_contents(base_path(self::REGISTRY_FILE)), true, 512, JSON_THROW_ON_ERROR);
        $this->registry = $registry;
    }

    public function validate(): void
    {
        $prior = new Stage5SalesCrmPrivacyMigrationPlan;
        $prior->validate();
        $this->assert($prior->identity() === '8062e8b304f45d44274a082b1bbb85e71206d0d9', 'Sales CRM privacy plan identity changed.');
        $this->assert($prior->executionIdentity() === 'sales-crm-privacy-v1-2026-12-14', 'Sales CRM privacy execution identity changed.');
        $this->assert($this->gitBlobSha(self::PLAN_FILE) === self::PLAN_BLOB, 'Sales CRM access plan blob mismatch.');
        $this->assert($this->gitBlobSha(self::REGISTRY_FILE) === self::REGISTRY_BLOB, 'Sales CRM access registry blob mismatch.');
        $this->assert($this->gitBlobSha(self::AUTHORITY_FILE) === self::AUTHORITY_BLOB, 'Sales CRM access authority blob mismatch.');

        $registry = $this->registry;
        $this->assert($registry['schema_version'] === 1
            && $registry['plan_git_blob'] === self::PLAN_IDENTITY
            && $registry['authority_git_blob'] === self::AUTHORITY_BLOB
            && $registry['stage5_root'] === self::ROOT
            && $registry['claim_any_DDL_implemented'], 'Sales CRM access registry identity mismatch.');
        $this->assert(array_column($registry['implemented_steps'], 'phase') === self::PHASES, 'Sales CRM access phase set mismatch.');

        $registered = [];
        foreach ($registry['implemented_steps'] as $step) {
            $this->assert($step['node_id'] === self::NODE
                && $step['restart_classification'] === 'manual_review'
                && ! $step['safe_down'], 'Sales CRM access step contract mismatch.');
            $this->assert(str_starts_with($step['migration_file'], self::ROOT.'/'.$step['phase'].'/'.self::NODE.'/'), 'Sales CRM access step path mismatch.');
            $this->assert(pathinfo($step['migration_file'], PATHINFO_FILENAME) === $step['migration_name'], 'Sales CRM access migration name mismatch.');
            $this->assert($this->gitBlobSha($step['migration_file']) === $step['file_git_blob'], 'Sales CRM access migration blob mismatch.');
            $registered[] = $step['migration_file'];
        }

        $actual = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path(self::ROOT)));
        foreach ($iterator as $item) {
            if ($item->isFile() && $item->getExtension() === 'php') {
                $actual[] = str_replace('\\\\', '/', substr($item->getPathname(), strlen(base_path()) + 1));
            }
        }
        sort($registered, SORT_STRING);
        sort($actual, SORT_STRING);
        $this->assert($actual === $registered, 'Unregistered or missing Sales CRM access migration.');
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
        return 1;
    }

    public function implementedNodeCount(): int
    {
        return count(array_unique(array_column($this->registry['implemented_steps'], 'node_id')));
    }

    public function implementedStepCount(): int
    {
        return count($this->registry['implemented_steps']);
    }

    /** @return list<SalesCrmAccessStep> */
    public function phaseSteps(string $phase): array
    {
        $this->assert(in_array($phase, self::PHASES, true), 'Unknown Sales CRM access migration phase.');

        return array_values(array_filter(
            $this->registry['implemented_steps'],
            static fn (array $step): bool => $step['phase'] === $phase,
        ));
    }

    /** @param list<string> $appliedMigrations */
    public function assertPhaseEntry(string $phase, array $appliedMigrations): void
    {
        $this->assert(in_array('2026_12_14_000030_validate_sales_crm_privacy', $appliedMigrations, true), 'Sales CRM privacy must be validated first.');
        $index = array_search($phase, self::PHASES, true);
        if ($index === false) {
            throw new LogicException('Unknown Sales CRM access migration phase.');
        }

        foreach (array_slice(self::PHASES, 0, $index) as $priorPhase) {
            foreach ($this->phaseSteps($priorPhase) as $step) {
                $this->assert(in_array($step['migration_name'], $appliedMigrations, true), 'Earlier Sales CRM access phase is not fully applied.');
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

    private function gitBlobSha(string $path): string
    {
        $this->assert(is_file(base_path($path)), 'Missing registered Sales CRM access file: '.$path);
        $bytes = (string) file_get_contents(base_path($path));

        return sha1('blob '.strlen($bytes)."\0".$bytes);
    }

    private function assert(bool $condition, string $message): void
    {
        if (! $condition) {
            throw new LogicException($message);
        }
    }
}
