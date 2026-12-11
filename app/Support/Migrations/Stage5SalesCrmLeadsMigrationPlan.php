<?php

namespace App\Support\Migrations;

use LogicException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * @phpstan-type SalesCrmStep array{node_id:string,phase:string,migration_file:string,migration_name:string,file_git_blob:string,restart_classification:string,safe_down:bool}
 * @phpstan-type SalesCrmRegistry array{schema_version:int,plan_git_blob:string,helper_git_blob:string,stage5_root:string,implemented_steps:list<SalesCrmStep>,claim_any_DDL_implemented:bool}
 */
final class Stage5SalesCrmLeadsMigrationPlan
{
    public const PLAN_IDENTITY = 'f7f08877c2509d131f4d810c6b5e3a7c904a4283';

    public const EXECUTION_IDENTITY = 'sales-crm-leads-v1-2026-12-11';

    private const PLAN_FILE = 'database/migration-plan/stage5-sales-crm-leads-plan.json';

    private const PLAN_BLOB = self::PLAN_IDENTITY;

    private const REGISTRY_FILE = 'database/migration-plan/stage5-sales-crm-leads-implementations.json';

    private const REGISTRY_BLOB = '0605ae81e764cd53842d6932497cc810458c833c';

    private const AUTHORITY_FILE = 'specs/database/sales-crm-leads.yml';

    private const AUTHORITY_BLOB = 'a41647621664fa98047161ceb85a303d3f1b4f85';

    private const ROOT = 'database/migrations/stage5/sales-crm-leads';

    private const NODE = 'S5CRM-TBL-SALES-LEADS';

    private const PHASES = ['preflight', 'expand', 'validate'];

    /** @var SalesCrmRegistry */
    private array $registry;

    public function __construct()
    {
        /** @var SalesCrmRegistry $registry */
        $registry = json_decode((string) file_get_contents(base_path(self::REGISTRY_FILE)), true, 512, JSON_THROW_ON_ERROR);
        $this->registry = $registry;
    }

    public function validate(): void
    {
        $prior = new Stage5LearnerAuditMigrationPlan;
        $prior->validate();
        $this->assert($prior->identity() === '1484beecec797f14a9a1968a809198c42e575c8d', 'Learner audit plan identity changed.');
        $this->assert($prior->executionIdentity() === '219c54af5caf96367c03a8b643487fe4b1075f40', 'Learner audit execution identity changed.');
        $this->assert($this->gitBlobSha(self::PLAN_FILE) === self::PLAN_BLOB, 'Sales CRM leads plan blob mismatch.');
        $this->assert($this->gitBlobSha(self::REGISTRY_FILE) === self::REGISTRY_BLOB, 'Sales CRM leads registry blob mismatch.');
        $this->assert($this->gitBlobSha(self::AUTHORITY_FILE) === self::AUTHORITY_BLOB, 'Sales CRM leads authority blob mismatch.');

        $registry = $this->registry;
        $this->assert($registry['schema_version'] === 1 && $registry['plan_git_blob'] === self::PLAN_IDENTITY
            && $registry['helper_git_blob'] === $this->gitBlobSha('app/Support/Migrations/SalesCrmLeadsSchema.php') && $registry['stage5_root'] === self::ROOT
            && $registry['claim_any_DDL_implemented'], 'Sales CRM leads registry identity mismatch.');
        $this->assert(array_column($registry['implemented_steps'], 'phase') === self::PHASES, 'Sales CRM leads phase set mismatch.');

        $registered = [];
        foreach ($registry['implemented_steps'] as $step) {
            $this->assert($step['node_id'] === self::NODE && $step['restart_classification'] === 'manual_review'
                && ! $step['safe_down'], 'Sales CRM leads step contract mismatch.');
            $this->assert(str_starts_with($step['migration_file'], self::ROOT.'/'.$step['phase'].'/'.self::NODE.'/'), 'Sales CRM leads step path mismatch.');
            $this->assert(pathinfo($step['migration_file'], PATHINFO_FILENAME) === $step['migration_name'], 'Sales CRM leads migration name mismatch.');
            $this->assert($this->gitBlobSha($step['migration_file']) === $step['file_git_blob'], 'Sales CRM leads migration blob mismatch.');
            $registered[] = $step['migration_file'];
        }

        $actual = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path(self::ROOT)));
        foreach ($iterator as $item) {
            if ($item->isFile() && $item->getExtension() === 'php') {
                $actual[] = str_replace('\\', '/', substr($item->getPathname(), strlen(base_path()) + 1));
            }
        }
        sort($registered, SORT_STRING);
        sort($actual, SORT_STRING);
        $this->assert($actual === $registered, 'Unregistered or missing Sales CRM leads migration.');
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

    /** @return list<SalesCrmStep> */
    public function phaseSteps(string $phase): array
    {
        $this->assert(in_array($phase, self::PHASES, true), 'Unknown Sales CRM leads migration phase.');

        return array_values(array_filter(
            $this->registry['implemented_steps'],
            static fn (array $step): bool => $step['phase'] === $phase,
        ));
    }

    /** @param list<string> $appliedMigrations */
    public function assertPhaseEntry(string $phase, array $appliedMigrations): void
    {
        $index = array_search($phase, self::PHASES, true);
        if ($index === false) {
            throw new LogicException('Unknown Sales CRM leads migration phase.');
        }

        foreach (array_slice(self::PHASES, 0, $index) as $priorPhase) {
            foreach ($this->phaseSteps($priorPhase) as $step) {
                $this->assert(in_array($step['migration_name'], $appliedMigrations, true), 'Earlier Sales CRM leads phase is not fully applied.');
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
        $this->assert(is_file(base_path($path)), 'Missing registered Sales CRM leads file: '.$path);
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
