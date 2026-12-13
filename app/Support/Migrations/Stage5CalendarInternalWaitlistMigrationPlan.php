<?php

namespace App\Support\Migrations;

use LogicException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class Stage5CalendarInternalWaitlistMigrationPlan
{
    public const PLAN_IDENTITY = 'f3a5a9b5b3f84d5a9e3f2a4d6c8b1e0f7a9c5d3b2e4f6081a3c5e7d9b0f2a4c6';

    public const EXECUTION_IDENTITY = 'a1c3e5f7092b4d6f8a0c2e4f6b8d1a3c5e7f902b4d6a8c0e2f4b6d8a1c3e5f70';

    private const PLAN_FILE = 'database/migration-plan/stage5-calendar-internal-waitlist-plan.json';

    private const PLAN_BLOB = 'c41f7b9289fb7bb033559d0ae55799edcbb7472f';

    private const REGISTRY_FILE = 'database/migration-plan/stage5-calendar-internal-waitlist-implementations.json';

    private const REGISTRY_BLOB = 'a3ecb599db7bd5ec81fdcbea6396e7aa6cecbdc5';;

    private const AUTHORITY_FILE = 'specs/database/calendar-internal-waitlist-migration-extension.yml';

    private const AUTHORITY_BLOB = '2be02a963340484400798b942fed0fb505aca676';

    private const ROOT = 'database/migrations/stage5/calendar-internal-waitlist';

    private const NODE = 'S5CAL-WAITLIST';

    private const PHASES = ['preflight', 'expand', 'validate'];

    /** @var array<string,mixed> */
    private array $registry;

    public function __construct()
    {
        $this->registry = json_decode((string) file_get_contents(base_path(self::REGISTRY_FILE)), true, 512, JSON_THROW_ON_ERROR);
    }

    public function validate(): void
    {
        $prior = new Stage5LearnerSlotPublicationMigrationPlan;
        $prior->validate();
        $this->assert($prior->identity() === 'd68ed3b481ccbee6e27f6706ff457622827d79e28eea0befd806ad2b2fd75056', 'Learner publication baseline changed.');
        $this->assert($this->gitBlobSha(self::PLAN_FILE) === self::PLAN_BLOB, 'Calendar waitlist plan blob mismatch.');
        $this->assert($this->gitBlobSha(self::REGISTRY_FILE) === self::REGISTRY_BLOB, 'Calendar waitlist registry blob mismatch.');
        $this->assert($this->gitBlobSha(self::AUTHORITY_FILE) === self::AUTHORITY_BLOB, 'Calendar waitlist authority blob mismatch.');
        $registry = $this->registry;
        $this->assert(($registry['schema_version'] ?? null) === 1 && ($registry['plan_identity'] ?? null) === self::PLAN_IDENTITY
            && ($registry['execution_identity'] ?? null) === self::EXECUTION_IDENTITY && ($registry['stage5_root'] ?? null) === self::ROOT
            && ($registry['claim_any_DDL_implemented'] ?? null) === true, 'Calendar waitlist registry identity mismatch.');
        $steps = $registry['implemented_steps'] ?? [];
        $this->assert(array_column($steps, 'phase') === self::PHASES, 'Calendar waitlist phase set mismatch.');
        $registered = [];
        foreach ($steps as $step) {
            $this->assert($step['node_id'] === self::NODE && $step['restart_classification'] === 'manual_review' && $step['safe_down'] === false, 'Calendar waitlist step contract mismatch.');
            $this->assert(str_starts_with($step['migration_file'], self::ROOT.'/'.$step['phase'].'/'.self::NODE.'/'), 'Calendar waitlist migration path mismatch.');
            $this->assert(pathinfo($step['migration_file'], PATHINFO_FILENAME) === $step['migration_name'], 'Calendar waitlist migration name mismatch.');
            $this->assert($this->gitBlobSha($step['migration_file']) === $step['file_git_blob'], 'Calendar waitlist migration blob mismatch.');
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
        $this->assert($actual === $registered, 'Unregistered or missing calendar waitlist migration.');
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
        $this->assert(in_array($phase, self::PHASES, true), 'Unknown calendar waitlist migration phase.');

        return array_values(array_filter($this->registry['implemented_steps'], static fn (array $step): bool => $step['phase'] === $phase));
    }

    /** @param array<string> $appliedMigrations */
    public function assertPhaseEntry(string $phase, array $appliedMigrations): void
    {
        $index = array_search($phase, self::PHASES, true);
        if ($index === false) {
            throw new LogicException('Unknown calendar waitlist migration phase.');
        }
        foreach (array_slice(self::PHASES, 0, $index) as $priorPhase) {
            foreach ($this->phaseSteps($priorPhase) as $step) {
                $this->assert(in_array($step['migration_name'], $appliedMigrations, true), 'Earlier calendar waitlist phase is not fully applied.');
            }
        }
    }

    /** @return array<string,mixed> */
    public function summary(): array
    {
        return [
            'plan_identity' => self::PLAN_IDENTITY,
            'execution_identity' => self::EXECUTION_IDENTITY,
            'nodes' => 1,
            'implemented_nodes' => $this->implementedNodeCount(),
            'implemented_steps' => $this->implementedStepCount(),
            'phase_order' => self::PHASES,
        ];
    }

    private function gitBlobSha(string $path): string
    {
        $this->assert(is_file(base_path($path)), 'Missing registered calendar waitlist file: '.$path);
        $bytes = (string) file_get_contents(base_path($path));

        return sha1('blob '.strlen($bytes)."\0".$bytes);
    }

    private function assert(bool $condition, string $message): void
    {
        if ($condition === false) {
            throw new LogicException($message);
        }
    }
}
