<?php

namespace App\Support\Migrations;

use LogicException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * @phpstan-type SalesCrmStep array{node_id:string,phase:string,migration_file:string,migration_name:string,file_git_blob:string,restart_classification:string,safe_down:bool}
 * @phpstan-type SalesCrmRegistry array{schema_version:int,plan_git_blob:string,helper_git_blob:string,stage5_root:string,implemented_steps:list<SalesCrmStep>,claim_any_DDL_implemented:bool}
 */
final class Stage5SalesCrmContactsMigrationPlan
{
    public const PLAN_IDENTITY = '2942afe79e1cfcb9d937bf0ded0aaa8c72f17895';

    public const EXECUTION_IDENTITY = 'sales-crm-contacts-v1-2026-12-13';

    private const PLAN_FILE = 'database/migration-plan/stage5-sales-crm-contacts-plan.json';

    private const PLAN_BLOB = self::PLAN_IDENTITY;

    private const REGISTRY_FILE = 'database/migration-plan/stage5-sales-crm-contacts-implementations.json';

    private const REGISTRY_BLOB = 'a2c2e06f05def9fad60221fdf81efae17b5d2ecb';

    private const AUTHORITY_FILE = 'specs/database/sales-crm-contacts.yml';

    private const AUTHORITY_BLOB = '5247330cf330d12806c099f804a7962759c595d7';

    private const ROOT = 'database/migrations/stage5/sales-crm-contacts';

    private const NODE = 'S5CRM-TBL-SALES-CONTACTS';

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
        $prior = new Stage5SalesCrmLeadsMigrationPlan;
        $prior->validate();
        $this->assert($prior->identity() === 'f7f08877c2509d131f4d810c6b5e3a7c904a4283', 'Sales CRM leads plan identity changed.');
        $this->assert($prior->executionIdentity() === 'sales-crm-leads-v1-2026-12-11', 'Sales CRM leads execution identity changed.');
        $this->assert($this->gitBlobSha(self::PLAN_FILE) === self::PLAN_BLOB, 'Sales CRM contacts plan blob mismatch.');
        $this->assert($this->gitBlobSha(self::REGISTRY_FILE) === self::REGISTRY_BLOB, 'Sales CRM contacts registry blob mismatch.');
        $this->assert($this->gitBlobSha(self::AUTHORITY_FILE) === self::AUTHORITY_BLOB, 'Sales CRM contacts authority blob mismatch.');

        $registry = $this->registry;
        $this->assert($registry['schema_version'] === 1 && $registry['plan_git_blob'] === self::PLAN_IDENTITY
            && $registry['helper_git_blob'] === $this->gitBlobSha('app/Support/Migrations/SalesCrmContactsSchema.php') && $registry['stage5_root'] === self::ROOT
            && $registry['claim_any_DDL_implemented'], 'Sales CRM contacts registry identity mismatch.');
        $this->assert(array_column($registry['implemented_steps'], 'phase') === self::PHASES, 'Sales CRM contacts phase set mismatch.');

        $registered = [];
        foreach ($registry['implemented_steps'] as $step) {
            $this->assert($step['node_id'] === self::NODE && $step['restart_classification'] === 'manual_review'
                && ! $step['safe_down'], 'Sales CRM contacts step contract mismatch.');
            $this->assert(str_starts_with($step['migration_file'], self::ROOT.'/'.$step['phase'].'/'.self::NODE.'/'), 'Sales CRM contacts step path mismatch.');
            $this->assert(pathinfo($step['migration_file'], PATHINFO_FILENAME) === $step['migration_name'], 'Sales CRM contacts migration name mismatch.');
            $this->assert($this->gitBlobSha($step['migration_file']) === $step['file_git_blob'], 'Sales CRM contacts migration blob mismatch.');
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
        $this->assert($actual === $registered, 'Unregistered or missing Sales CRM contacts migration.');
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
        $this->assert(in_array($phase, self::PHASES, true), 'Unknown Sales CRM contacts migration phase.');

        return array_values(array_filter(
            $this->registry['implemented_steps'],
            static fn (array $step): bool => $step['phase'] === $phase,
        ));
    }

    /** @param list<string> $appliedMigrations */
    public function assertPhaseEntry(string $phase, array $appliedMigrations): void
    {
        $this->assert(in_array('2026_12_11_000030_validate_sales_crm_leads', $appliedMigrations, true), 'Sales CRM leads must be validated first.');
        $index = array_search($phase, self::PHASES, true);
        if ($index === false) {
            throw new LogicException('Unknown Sales CRM contacts migration phase.');
        }

        foreach (array_slice(self::PHASES, 0, $index) as $priorPhase) {
            foreach ($this->phaseSteps($priorPhase) as $step) {
                $this->assert(in_array($step['migration_name'], $appliedMigrations, true), 'Earlier Sales CRM contacts phase is not fully applied.');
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
        $this->assert(is_file(base_path($path)), 'Missing registered Sales CRM contacts file: '.$path);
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
