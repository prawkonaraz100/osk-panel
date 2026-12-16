<?php

namespace App\Support\Migrations;

use LogicException;

final class Stage5GroupTheoryAttendanceMigrationPlan
{
    private const PLAN_FILE = 'database/migration-plan/stage5-group-theory-attendance-plan.json';

    private const PLAN_BLOB = '03162d5f8b8efcd20ade8e556943b813b4f65f87';

    private const AUTHORITY_FILE = 'specs/database/group-theory-attendance.yml';

    private const AUTHORITY_BLOB = '69f81fe621c4951d2969190b157fd1bdb85cc84d';

    private const REGISTRY_FILE = 'database/migration-plan/stage5-group-theory-attendance-implementations.json';

    private const ROOT = 'database/migrations/stage5/group-theory-attendance';

    private const NODE = 'A14-TBL-GROUP-TRAINING';

    private const PHASES = ['preflight', 'expand', 'validate'];

    /** @var array<string,mixed> */
    private array $registry;

    public function __construct()
    {
        $decoded = json_decode((string) file_get_contents(base_path(self::REGISTRY_FILE)), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new LogicException('A14 migration registry must be an object.');
        }
        $this->registry = $decoded;
    }

    public function validate(): void
    {
        $plan = json_decode((string) file_get_contents(base_path(self::PLAN_FILE)), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($plan) || ($plan['extension_id'] ?? null) !== 'group_theory_attendance_v1'
            || ($plan['phase_order'] ?? null) !== self::PHASES
            || $this->gitBlobSha(self::PLAN_FILE) !== self::PLAN_BLOB
            || $this->gitBlobSha(self::AUTHORITY_FILE) !== self::AUTHORITY_BLOB) {
            throw new LogicException('A14 plan or authority identity mismatch.');
        }

        $registry = $this->registry;
        if (($registry['schema_version'] ?? null) !== 1
            || ($registry['plan_git_blob'] ?? null) !== self::PLAN_BLOB
            || ($registry['authority_git_blob'] ?? null) !== self::AUTHORITY_BLOB
            || ($registry['stage5_root'] ?? null) !== self::ROOT
            || ($registry['claim_any_DDL_implemented'] ?? null) !== true) {
            throw new LogicException('A14 migration registry identity mismatch.');
        }

        $registered = [];
        foreach (($registry['implemented_steps'] ?? []) as $step) {
            if (! is_array($step) || ($step['node_id'] ?? null) !== self::NODE
                || ! in_array($step['phase'] ?? null, self::PHASES, true)
                || ($step['restart_classification'] ?? null) !== 'manual_review'
                || ($step['safe_down'] ?? null) !== false) {
                throw new LogicException('A14 migration step contract mismatch.');
            }
            $file = (string) ($step['migration_file'] ?? '');
            if (! str_starts_with($file, self::ROOT.'/'.$step['phase'].'/'.self::NODE.'/')
                || pathinfo($file, PATHINFO_FILENAME) !== ($step['migration_name'] ?? null)
                || $this->gitBlobSha($file) !== ($step['file_git_blob'] ?? null)) {
                throw new LogicException('A14 migration file or blob identity mismatch.');
            }
            $registered[] = $file;
        }
        if (count($registered) !== 3 || array_column($registry['implemented_steps'], 'phase') !== self::PHASES) {
            throw new LogicException('A14 migration registry must contain exactly three ordered phases.');
        }
    }

    public function identity(): string
    {
        return self::PLAN_BLOB;
    }

    public function executionIdentity(): string
    {
        return 'group-theory-attendance-v1-2026-12-16';
    }

    /** @return list<array<string,mixed>> */
    public function phaseSteps(string $phase): array
    {
        if (! in_array($phase, self::PHASES, true)) {
            throw new LogicException('Unknown A14 migration phase.');
        }

        return array_values(array_filter($this->registry['implemented_steps'], static fn (array $step): bool => $step['phase'] === $phase));
    }

    /** @param list<string> $applied */
    public function assertPhaseEntry(string $phase, array $applied): void
    {
        $index = array_search($phase, self::PHASES, true);
        if ($index === false) {
            throw new LogicException('Unknown A14 migration phase.');
        }
        foreach (array_slice(self::PHASES, 0, $index) as $prior) {
            foreach ($this->phaseSteps($prior) as $step) {
                if (! in_array($step['migration_name'], $applied, true)) {
                    throw new LogicException('Earlier A14 migration phase is not fully applied.');
                }
            }
        }
    }

    private function gitBlobSha(string $path): string
    {
        if (! is_file(base_path($path))) {
            throw new LogicException('Missing A14 migration authority file: '.$path);
        }
        $bytes = (string) file_get_contents(base_path($path));

        return sha1('blob '.strlen($bytes)."\0".$bytes);
    }
}
