<?php

namespace App\Support\Migrations;

use LogicException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * @phpstan-type LearnerBookingRequestRegistry array{
 *     schema_version: int,
 *     plan_git_blob: string,
 *     stage5_root: string,
 *     claim_any_DDL_implemented: bool,
 *     implemented_steps: list<array{
 *         phase: string,
 *         node_id: string,
 *         restart_classification: string,
 *         safe_down: bool,
 *         migration_file: string,
 *         file_git_blob: string,
 *         migration_name: string
 *     }>
 * }
 */
final class Stage5LearnerBookingOfficeRequestMigrationPlan
{
    public const PLAN_IDENTITY = 'e2dcccfd13f0f2bd2b259d64196782401369d660';

    public const EXECUTION_IDENTITY = 'af2080ad66ec8847800911abae9f55f4bbcfb243';

    private const PLAN_FILE = 'database/migration-plan/stage5-learner-booking-requests-plan.json';

    private const REGISTRY_FILE = 'database/migration-plan/stage5-learner-booking-requests-implementations.json';

    private const AUTHORITY_FILE = 'specs/database/learner-booking-requests-migration-extension.yml';

    private const ROOT = 'database/migrations/stage5/learner-booking-requests';

    private const NODE = 'S5BOOK-TBL-LEARNER-BOOKING-REQUESTS';

    private const PHASES = ['preflight', 'expand', 'validate'];

    private const AUTHORITY_BLOB = '77e7d183d5c3a6ec7899217b600a6e50f8edd4f7';

    /** @var LearnerBookingRequestRegistry */
    private array $registry;

    public function __construct()
    {
        /** @var LearnerBookingRequestRegistry $registry */
        $registry = json_decode(
            (string) file_get_contents(base_path(self::REGISTRY_FILE)),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $this->registry = $registry;
    }

    public function validate(): void
    {
        (new Stage5LearnerBookingCourseBindingMigrationPlan)->validate();

        $this->assert($this->blob(self::PLAN_FILE) === self::PLAN_IDENTITY, 'Learner office request plan blob mismatch.');
        $this->assert($this->blob(self::REGISTRY_FILE) === self::EXECUTION_IDENTITY, 'Learner office request registry blob mismatch.');
        $this->assert($this->blob(self::AUTHORITY_FILE) === self::AUTHORITY_BLOB, 'Learner office request authority blob mismatch.');

        $registry = $this->registry;
        $this->assert(
            $registry['schema_version'] === 1
                && $registry['plan_git_blob'] === self::PLAN_IDENTITY
                && $registry['stage5_root'] === self::ROOT
                && $registry['claim_any_DDL_implemented'],
            'Learner office request registry identity mismatch.',
        );
        $this->assert(array_column($registry['implemented_steps'], 'phase') === self::PHASES, 'Learner office request phase set mismatch.');

        $registered = [];
        foreach ($registry['implemented_steps'] as $step) {
            $this->assert(
                $step['node_id'] === self::NODE
                    && $step['restart_classification'] === 'manual_review'
                    && ! $step['safe_down'],
                'Learner office request step contract mismatch.',
            );
            $this->assert(
                str_starts_with($step['migration_file'], self::ROOT.'/'.$step['phase'].'/'.self::NODE.'/'),
                'Learner office request migration path mismatch.',
            );
            $this->assert(
                $this->blob($step['migration_file']) === $step['file_git_blob'],
                'Learner office request migration blob mismatch.',
            );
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
        $this->assert($actual === $registered, 'Unregistered or missing learner office request migration.');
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

    /** @return list<array{phase: string, node_id: string, restart_classification: string, safe_down: bool, migration_file: string, file_git_blob: string, migration_name: string}> */
    public function phaseSteps(string $phase): array
    {
        $this->assert(in_array($phase, self::PHASES, true), 'Unknown learner office request migration phase.');

        return array_values(array_filter(
            $this->registry['implemented_steps'],
            static fn (array $step): bool => $step['phase'] === $phase,
        ));
    }

    /** @param array<int, string> $appliedMigrations */
    public function assertPhaseEntry(string $phase, array $appliedMigrations): void
    {
        $index = array_search($phase, self::PHASES, true);
        if ($index === false) {
            throw new LogicException('Unknown learner office request migration phase.');
        }

        foreach (array_slice(self::PHASES, 0, $index) as $priorPhase) {
            foreach ($this->phaseSteps($priorPhase) as $step) {
                $this->assert(
                    in_array($step['migration_name'], $appliedMigrations, true),
                    'Earlier learner office request migration phase is not fully applied.',
                );
            }
        }
    }

    /** @return array<string, mixed> */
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
        $this->assert(is_file(base_path($path)), 'Missing registered learner office request file: '.$path);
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
