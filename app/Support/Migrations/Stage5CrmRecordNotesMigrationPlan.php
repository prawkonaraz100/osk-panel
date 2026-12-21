<?php

namespace App\Support\Migrations;

use LogicException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class Stage5CrmRecordNotesMigrationPlan
{
    public const PLAN_IDENTITY = 'dcb0c66d6f5f6b282b8f0ec293238945ba739bb4';

    public const EXECUTION_IDENTITY = 'crm-record-notes-v1-2026-12-21';

    private const PLAN_FILE = 'database/migration-plan/stage5-crm-record-notes-plan.json';

    private const PLAN_BLOB = self::PLAN_IDENTITY;

    private const REGISTRY_FILE = 'database/migration-plan/stage5-crm-record-notes-implementations.json';

    private const REGISTRY_BLOB = 'd308e147b8bd71a6b4b8eba9af954bf30260d021';

    private const AUTHORITY_FILE = 'specs/database/crm-record-notes.yml';

    private const AUTHORITY_BLOB = '3c05a8b744c18a5baa12fc659bade1623e5a55ee';

    private const ROOT = 'database/migrations/stage5/crm-record-notes';

    private const NODE = 'S5CRM-TBL-RECORD-NOTES';

    private const PHASES = ['preflight', 'expand', 'validate'];

    /** @var array<string,mixed> */
    private array $registry;

    public function __construct()
    {
        $this->registry = json_decode((string) file_get_contents(base_path(self::REGISTRY_FILE)), true, 512, JSON_THROW_ON_ERROR);
    }

    public function validate(): void
    {
        (new Stage5SalesCrmContactsMigrationPlan)->validate();
        $this->assert($this->gitBlobSha(self::PLAN_FILE) === self::PLAN_BLOB, 'CRM notes plan blob mismatch.');
        $this->assert($this->gitBlobSha(self::REGISTRY_FILE) === self::REGISTRY_BLOB, 'CRM notes registry blob mismatch.');
        $this->assert($this->gitBlobSha(self::AUTHORITY_FILE) === self::AUTHORITY_BLOB, 'CRM notes authority blob mismatch.');
        $this->assert(
            ($this->registry['plan_git_blob'] ?? null) === self::PLAN_IDENTITY
                && ($this->registry['helper_git_blob'] ?? null) === $this->gitBlobSha('app/Support/Migrations/CrmRecordNotesSchema.php')
                && ($this->registry['stage5_root'] ?? null) === self::ROOT,
            'CRM notes registry identity mismatch.',
        );
        $steps = $this->registry['implemented_steps'] ?? [];
        $this->assert(array_column($steps, 'phase') === self::PHASES, 'CRM notes phase registry mismatch.');
        $registered = [];

        foreach ($steps as $step) {
            $this->assert(
                $step['node_id'] === self::NODE
                    && $step['restart_classification'] === 'manual_review'
                    && ! $step['safe_down'],
                'CRM notes migration safety mismatch.',
            );
            $this->assert($this->gitBlobSha($step['migration_file']) === $step['file_git_blob'], 'CRM notes migration blob mismatch.');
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
        $this->assert($actual === $registered, 'Unregistered or missing CRM notes migration.');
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
        $this->assert(in_array($phase, self::PHASES, true), 'Unknown CRM notes migration phase.');

        return array_values(array_filter(
            $this->registry['implemented_steps'],
            static fn (array $step): bool => $step['phase'] === $phase,
        ));
    }

    /** @param array<int, string> $appliedMigrations */
    public function assertPhaseEntry(string $phase, array $appliedMigrations): void
    {
        $this->assert(
            in_array('2026_12_13_000030_validate_sales_crm_contacts', $appliedMigrations, true),
            'Sales CRM contacts must be validated before CRM notes.',
        );
        $index = array_search($phase, self::PHASES, true);

        if ($index === false) {
            throw new LogicException('Unknown CRM notes migration phase.');
        }

        foreach (array_slice(self::PHASES, 0, $index) as $prior) {
            foreach ($this->phaseSteps($prior) as $step) {
                $this->assert(
                    in_array($step['migration_name'], $appliedMigrations, true),
                    'Earlier CRM notes phase is not fully applied.',
                );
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
        $this->assert(is_file(base_path($path)), 'Missing CRM notes file: '.$path);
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
