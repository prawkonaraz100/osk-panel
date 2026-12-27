<?php

namespace App\Support\Migrations;

use LogicException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class Stage5CalendarRecurringSeriesMigrationPlan
{
    public const PLAN_IDENTITY = '573d049bb7c92d7b76eb0e32b5eac136601edf9f';

    public const EXECUTION_IDENTITY = 'calendar-recurring-series-v1-2026-12-27';

    private const PLAN_FILE = 'database/migration-plan/stage5-calendar-recurring-series-plan.json';

    private const REGISTRY_FILE = 'database/migration-plan/stage5-calendar-recurring-series-implementations.json';

    private const AUTHORITY_FILE = 'specs/database/calendar-recurring-series.yml';

    private const ROOT = 'database/migrations/stage5/calendar-recurring-series';

    private const NODE = 'S5CAL-RECURRING-SERIES';

    private const PHASES = ['preflight', 'expand', 'validate'];

    private const PLAN_BLOB = '40497ff31bc8328b5421425e73fbdbbe4d0d7f6a';

    private const REGISTRY_BLOB = '8059c62e45201d73e5d986125e7ab393dbfe6b84';

    private const AUTHORITY_BLOB = 'a2421835d155e8f172a74051f18e7ba81671cf9f';

    private const HELPER_BLOB = 'cc51b98b08b3cb16670ddf16ffa3771866580693';

    /** @var array<string,mixed> */
    private array $registry;

    public function __construct()
    {
        $this->registry = json_decode((string) file_get_contents(base_path(self::REGISTRY_FILE)), true, 512, JSON_THROW_ON_ERROR);
    }

    public function validate(): void
    {
        (new Stage5CalendarWorktimeMigrationPlan)->validate();
        $this->assert($this->gitBlobSha(self::PLAN_FILE) === self::PLAN_BLOB, 'Recurring series plan blob mismatch.');
        $this->assert($this->gitBlobSha(self::REGISTRY_FILE) === self::REGISTRY_BLOB, 'Recurring series registry blob mismatch.');
        $this->assert($this->gitBlobSha(self::AUTHORITY_FILE) === self::AUTHORITY_BLOB, 'Recurring series authority blob mismatch.');
        $this->assert($this->gitBlobSha('app/Support/Migrations/RecurringLessonSeriesSchema.php') === self::HELPER_BLOB, 'Recurring series schema helper blob mismatch.');
        $registry = $this->registry;
        $this->assert(($registry['schema_version'] ?? null) === 1 && ($registry['plan_git_blob'] ?? null) === self::PLAN_BLOB
            && ($registry['authority_git_blob'] ?? null) === self::AUTHORITY_BLOB && ($registry['stage5_root'] ?? null) === self::ROOT
            && ($registry['claim_any_DDL_implemented'] ?? null) === true, 'Recurring series registry identity mismatch.');
        $steps = $registry['implemented_steps'] ?? [];
        $this->assert(array_column($steps, 'phase') === self::PHASES, 'Recurring series phase set mismatch.');
        $registered = [];
        foreach ($steps as $step) {
            $this->assert($step['node_id'] === self::NODE && $step['restart_classification'] === 'manual_review' && $step['safe_down'] === false, 'Recurring series step contract mismatch.');
            $this->assert(str_starts_with($step['migration_file'], self::ROOT.'/'.$step['phase'].'/'.self::NODE.'/'), 'Recurring series migration path mismatch.');
            $this->assert(pathinfo($step['migration_file'], PATHINFO_FILENAME) === $step['migration_name'], 'Recurring series migration name mismatch.');
            $this->assert($this->gitBlobSha($step['migration_file']) === $step['file_git_blob'], 'Recurring series migration blob mismatch.');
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
        $this->assert($actual === $registered, 'Unregistered or missing recurring series migration.');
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

    /** @return list<array<string,mixed>> */
    public function phaseSteps(string $phase): array
    {
        $this->assert(in_array($phase, self::PHASES, true), 'Unknown recurring series migration phase.');

        return array_values(array_filter($this->registry['implemented_steps'], static fn (array $step): bool => $step['phase'] === $phase));
    }

    /** @param list<string> $appliedMigrations */
    public function assertPhaseEntry(string $phase, array $appliedMigrations): void
    {
        $index = array_search($phase, self::PHASES, true);
        if ($index === false) {
            throw new LogicException('Unknown recurring series migration phase.');
        }
        foreach (array_slice(self::PHASES, 0, $index) as $priorPhase) {
            foreach ($this->phaseSteps($priorPhase) as $step) {
                $this->assert(in_array($step['migration_name'], $appliedMigrations, true), 'Earlier recurring series phase is not fully applied.');
            }
        }
    }

    /** @return array<string,mixed> */
    public function summary(): array
    {
        return ['plan_identity' => $this->identity(), 'execution_identity' => $this->executionIdentity(), 'nodes' => 1,
            'implemented_nodes' => $this->implementedNodeCount(), 'implemented_steps' => $this->implementedStepCount(), 'phase_order' => self::PHASES];
    }

    private function gitBlobSha(string $path): string
    {
        $this->assert(is_file(base_path($path)), 'Missing registered recurring series file: '.$path);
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
