<?php

namespace App\Support\Migrations;

use LogicException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class Stage5SalesCrmLeadsMigrationPlan
{
    public const PLAN_IDENTITY = 'f7f08877c2509d131f4d810c6b5e3a7c904a4283';

    public const EXECUTION_IDENTITY = 'sales-crm-leads-v1-2026-12-11';


    private const PLAN_FILE = 'database/migration-plan/stage5-sales-crm-leads-plan.json';

    private const REGISTRY_FILE = 'database/migration-plan/stage5-sales-crm-leads-implementations.json';

    private const AUTHORITY_FILE = 'specs/database/sales-crm-leads.yml';

    private const AUTHORITY_BLOB = 'a41647621664fa98047161ceb85a303d3f1b4f85';

    private const ROOT = 'database/migrations/stage5/sales-crm-leads';

    private const NODE = 'S5CRM-TBL-SALES-LEADS';

    private const PHASES = ['preflight', 'expand', 'validate'];

    /** @var array{schema_version:int,plan_git_blob:string,helper_git_blob:string,stage5_root:string,implemented_steps:list<array{node_id:string,phase:string,migration_file:string,migration_name:string,file_git_blob:string,restart_classification:string,safe_down:bool}>,claim_any_DDL_implemented:bool} */
    private array $registry;

    public function __construct()
    {
        $decoded = json_decode((string) file_get_contents(base_path(self::REGISTRY_FILE)), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new LogicException('Sales CRM migration registry is invalid.');
        }
        $this->registry = $decoded;
    }

    public function validate(): void
    {
        $this->assert($this->gitBlobSha(self::PLAN_FILE) === self::PLAN_IDENTITY, 'Sales CRM plan blob mismatch.');
        $this->assert($this->gitBlobSha(self::AUTHORITY_FILE) === self::AUTHORITY_BLOB, 'Sales CRM authority blob mismatch.');
        $this->assert($this->registry['schema_version'] === 1
            && $this->registry['plan_git_blob'] === self::PLAN_IDENTITY
            && $this->registry['helper_git_blob'] === $this->gitBlobSha('app/Support/Migrations/SalesCrmLeadsSchema.php')
            && $this->registry['stage5_root'] === self::ROOT
            && $this->registry['claim_any_DDL_implemented'] === true, 'Sales CRM registry identity mismatch.');
        $this->assert(array_column($this->registry['implemented_steps'], 'phase') === self::PHASES, 'Sales CRM phase registry mismatch.');

        $registered = [];
        foreach ($this->registry['implemented_steps'] as $step) {
            $this->assert($step['node_id'] === self::NODE
                && $step['restart_classification'] === 'manual_review'
                && $step['safe_down'] === false, 'Sales CRM migration step contract mismatch.');
            $this->assert(str_starts_with($step['migration_file'], self::ROOT.'/'.$step['phase'].'/'.self::NODE.'/'), 'Sales CRM migration path mismatch.');
            $this->assert(pathinfo($step['migration_file'], PATHINFO_FILENAME) === $step['migration_name'], 'Sales CRM migration name mismatch.');
            $this->assert($this->gitBlobSha($step['migration_file']) === $step['file_git_blob'], 'Sales CRM migration blob mismatch.');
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
        $this->assert($actual === $registered, 'Unregistered or missing Sales CRM migration file.');
        $this->assert((glob(base_path('database/migrations/*_*.php')) ?: []) === [], 'Default Laravel migration discovery must remain empty.');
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

    /** @return list<array{node_id:string,phase:string,migration_file:string,migration_name:string,file_git_blob:string,restart_classification:string,safe_down:bool}> */
    public function phaseSteps(string $phase): array
    {
        $this->assert(in_array($phase, self::PHASES, true), 'Unknown Sales CRM migration phase.');
        return array_values(array_filter($this->registry['implemented_steps'], static fn (array $step): bool => $step['phase'] === $phase));
    }

    /** @param list<string> $appliedMigrations */
    public function assertPhaseEntry(string $phase, array $appliedMigrations): void
    {
        $index = array_search($phase, self::PHASES, true);
        $this->assert($index !== false, 'Unknown Sales CRM migration phase.');
        foreach (array_slice(self::PHASES, 0, $index) as $priorPhase) {
            foreach ($this->phaseSteps($priorPhase) as $step) {
                $this->assert(in_array($step['migration_name'], $appliedMigrations, true), 'Earlier Sales CRM migration phase is incomplete.');
            }
        }
    }

    /** @return array<string,mixed> */
    public function summary(): array
    {
        return [
            'plan_identity' => $this->identity(),
            'execution_identity' => $this->executionIdentity(),
            'nodes' => $this->nodeCount(),
            'implemented_nodes' => $this->implementedNodeCount(),
            'implemented_steps' => $this->implementedStepCount(),
            'phase_order' => self::PHASES,
        ];
    }

    private function gitBlobSha(string $path): string
    {
        $this->assert(is_file(base_path($path)), 'Missing Sales CRM migration authority file: '.$path);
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
