<?php

namespace App\Support\Migrations;

use LogicException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class Stage5PublicInquiriesMigrationPlan
{
    public const PLAN_IDENTITY = 'e890221cbfbb48457f6ffc26fa993ece16b5d578';

    public const EXECUTION_IDENTITY = 'public-inquiries-v1-2026-12-22';

    private const PLAN_FILE = 'database/migration-plan/stage5-public-inquiries-plan.json';

    private const AUTHORITY_FILE = 'specs/database/public-inquiries.yml';

    private const AUTHORITY_BLOB = '13f60ef5f3ea17e17056b6e3a6e1498b77a725ad';

    private const ROOT = 'database/migrations/stage5/public-inquiries';

    private const NODE = 'S5CRM-TBL-PUBLIC-INQUIRIES';

    private const PHASES = ['preflight', 'expand', 'validate'];

    /** @var array<string,mixed> */
    private array $registry;

    public function __construct()
    {
        $this->registry = json_decode((string) file_get_contents(base_path('database/migration-plan/stage5-public-inquiries-implementations.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public function validate(): void
    {
        (new Stage5SalesCrmLeadsMigrationPlan)->validate();
        $this->assert($this->gitBlobSha(self::PLAN_FILE) === self::PLAN_IDENTITY, 'Public inquiries plan blob mismatch.');
        $this->assert($this->gitBlobSha(self::AUTHORITY_FILE) === self::AUTHORITY_BLOB, 'Public inquiries authority blob mismatch.');
        $this->assert(($this->registry['plan_git_blob'] ?? null) === self::PLAN_IDENTITY
            && ($this->registry['helper_git_blob'] ?? null) === $this->gitBlobSha('app/Support/Migrations/Stage5PublicInquiriesMigrationPlan.php')
            && ($this->registry['schema_git_blob'] ?? null) === $this->gitBlobSha('app/Support/Migrations/PublicInquiriesSchema.php')
            && ($this->registry['stage5_root'] ?? null) === self::ROOT, 'Public inquiries registry identity mismatch.');
        $steps = $this->registry['implemented_steps'] ?? [];
        $this->assert(array_column($steps, 'phase') === self::PHASES, 'Public inquiries phase registry mismatch.');

        $registered = [];
        foreach ($steps as $step) {
            $this->assert($step['node_id'] === self::NODE
                && $step['restart_classification'] === 'manual_review'
                && ! $step['safe_down'], 'Public inquiries migration safety mismatch.');
            $this->assert(str_starts_with($step['migration_file'], self::ROOT.'/'.$step['phase'].'/'.self::NODE.'/'), 'Public inquiries migration path mismatch.');
            $this->assert(pathinfo($step['migration_file'], PATHINFO_FILENAME) === $step['migration_name'], 'Public inquiries migration name mismatch.');
            $this->assert($this->gitBlobSha($step['migration_file']) === $step['file_git_blob'], 'Public inquiries migration blob mismatch.');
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
        $this->assert($actual === $registered, 'Unregistered or missing public inquiries migration.');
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

    /** @return list<array<string,mixed>> */
    public function phaseSteps(string $phase): array
    {
        $this->assert(in_array($phase, self::PHASES, true), 'Unknown public inquiries migration phase.');

        return array_values(array_filter($this->registry['implemented_steps'], static fn (array $step): bool => $step['phase'] === $phase));
    }

    /** @param list<string> $appliedMigrations */
    public function assertPhaseEntry(string $phase, array $appliedMigrations): void
    {
        $this->assert(in_array('2026_12_11_000030_validate_sales_crm_leads', $appliedMigrations, true), 'Sales CRM leads must be validated before public inquiries.');
        $index = array_search($phase, self::PHASES, true);
        if ($index === false) {
            throw new LogicException('Unknown public inquiries migration phase.');
        }
        foreach (array_slice(self::PHASES, 0, $index) as $prior) {
            foreach ($this->phaseSteps($prior) as $step) {
                $this->assert(in_array($step['migration_name'], $appliedMigrations, true), 'Earlier public inquiries phase is not fully applied.');
            }
        }
    }

    /** @return array<string,mixed> */
    public function summary(): array
    {
        return ['plan_identity' => $this->identity(), 'execution_identity' => $this->executionIdentity(),
            'nodes' => $this->nodeCount(), 'implemented_nodes' => $this->implementedNodeCount(),
            'implemented_steps' => $this->implementedStepCount(), 'phase_order' => self::PHASES];
    }

    private function gitBlobSha(string $path): string
    {
        $this->assert(is_file(base_path($path)), 'Missing registered public inquiries file: '.$path);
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
