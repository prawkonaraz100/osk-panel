<?php

namespace App\Support\Migrations;

use LogicException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * @phpstan-type ExpenseStep array{node_id:string,phase:string,migration_file:string,migration_name:string,file_git_blob:string,restart_classification:string,safe_down:bool}
 * @phpstan-type ExpenseRegistry array{schema_version:int,plan_git_blob:string,helper_git_blob:string,stage5_root:string,implemented_steps:list<ExpenseStep>,claim_any_DDL_implemented:bool}
 */
final class Stage5OrganizationExpensesMigrationPlan
{
    public const PLAN_IDENTITY = 'fd04d982513c2157d89c465be3642bee8a16e4f8';

    public const EXECUTION_IDENTITY = 'd05d44cd4520f155c65d1f428eef96e503ea8a1d';

    private const PLAN_FILE = 'database/migration-plan/stage5-organization-expenses-plan.json';

    private const PLAN_BLOB = self::PLAN_IDENTITY;

    private const REGISTRY_FILE = 'database/migration-plan/stage5-organization-expenses-implementations.json';

    private const REGISTRY_BLOB = '5a202ead503daca9150418554161b982258113f7';

    private const AUTHORITY_FILE = 'specs/database/organization-expenses-extension.yml';

    private const AUTHORITY_BLOB = 'a92b80b73370ae7cdc11bfb131f5ef36f52adc4c';

    private const ROOT = 'database/migrations/stage5/organization-expenses';

    private const NODE = 'S5EXP-TBL-ORGANIZATION-EXPENSES';

    private const PHASES = ['preflight', 'expand', 'validate'];

    /** @var ExpenseRegistry */
    private array $registry;

    public function __construct()
    {
        /** @var ExpenseRegistry $registry */
        $registry = json_decode((string) file_get_contents(base_path(self::REGISTRY_FILE)), true, 512, JSON_THROW_ON_ERROR);
        $this->registry = $registry;
    }

    public function validate(): void
    {
        $prior = new Stage5LearnerAuditMigrationPlan;
        $prior->validate();
        $this->assert($prior->identity() === '1484beecec797f14a9a1968a809198c42e575c8d', 'Learner audit plan identity changed.');
        $this->assert($prior->executionIdentity() === '219c54af5caf96367c03a8b643487fe4b1075f40', 'Learner audit execution identity changed.');
        $this->assert($this->gitBlobSha(self::PLAN_FILE) === self::PLAN_BLOB, 'Organization expenses plan blob mismatch.');
        $this->assert($this->gitBlobSha(self::REGISTRY_FILE) === self::REGISTRY_BLOB, 'Organization expenses registry blob mismatch.');
        $this->assert($this->gitBlobSha(self::AUTHORITY_FILE) === self::AUTHORITY_BLOB, 'Organization expenses authority blob mismatch.');

        $registry = $this->registry;
        $this->assert($registry['schema_version'] === 1 && $registry['plan_git_blob'] === self::PLAN_IDENTITY
            && $registry['helper_git_blob'] === $this->gitBlobSha('app/Support/Migrations/OrganizationExpenseSchema.php') && $registry['stage5_root'] === self::ROOT
            && $registry['claim_any_DDL_implemented'], 'Organization expenses registry identity mismatch.');
        $this->assert(array_column($registry['implemented_steps'], 'phase') === self::PHASES, 'Organization expenses phase set mismatch.');

        $registered = [];
        foreach ($registry['implemented_steps'] as $step) {
            $this->assert($step['node_id'] === self::NODE && $step['restart_classification'] === 'manual_review'
                && ! $step['safe_down'], 'Organization expenses step contract mismatch.');
            $this->assert(str_starts_with($step['migration_file'], self::ROOT.'/'.$step['phase'].'/'.self::NODE.'/'), 'Organization expenses step path mismatch.');
            $this->assert(pathinfo($step['migration_file'], PATHINFO_FILENAME) === $step['migration_name'], 'Organization expenses migration name mismatch.');
            $this->assert($this->gitBlobSha($step['migration_file']) === $step['file_git_blob'], 'Organization expenses migration blob mismatch.');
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
        $this->assert($actual === $registered, 'Unregistered or missing organization expenses migration.');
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

    /** @return list<ExpenseStep> */
    public function phaseSteps(string $phase): array
    {
        $this->assert(in_array($phase, self::PHASES, true), 'Unknown organization expenses migration phase.');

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
            throw new LogicException('Unknown organization expenses migration phase.');
        }

        foreach (array_slice(self::PHASES, 0, $index) as $priorPhase) {
            foreach ($this->phaseSteps($priorPhase) as $step) {
                $this->assert(in_array($step['migration_name'], $appliedMigrations, true), 'Earlier organization expenses phase is not fully applied.');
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
        $this->assert(is_file(base_path($path)), 'Missing registered organization expenses file: '.$path);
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
