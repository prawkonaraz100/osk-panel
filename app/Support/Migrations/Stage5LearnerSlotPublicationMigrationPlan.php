<?php

namespace App\Support\Migrations;

use LogicException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * @phpstan-type PublicationStep array{node_id:string,phase:string,migration_file:string,migration_name:string,file_git_blob:string,restart_classification:string,safe_down:bool}
 * @phpstan-type PublicationRegistry array{schema_version:int,plan_identity:string,execution_identity:string,stage5_root:string,implemented_steps:list<PublicationStep>,claim_any_DDL_implemented:bool}
 */
final class Stage5LearnerSlotPublicationMigrationPlan
{
    public const PLAN_IDENTITY = 'd68ed3b481ccbee6e27f6706ff457622827d79e28eea0befd806ad2b2fd75056';

    public const EXECUTION_IDENTITY = '701616b4f65394e9733d73577d8cf162cd91c12bcc1961a3b5938aa4673ba2d5';

    private const PLAN_FILE = 'database/migration-plan/stage5-learner-slot-publication-plan.json';

    private const PLAN_BLOB = '37f9bf2a8bf33caac5b975ea17bb8e3a24830639';

    private const REGISTRY_FILE = 'database/migration-plan/stage5-learner-slot-publication-implementations.json';

    private const REGISTRY_BLOB = '8726608fe4994111c8a9a54e7187323db6a2d8e3';

    private const AUTHORITY_FILE = 'specs/database/learner-slot-publication-migration-extension.yml';

    private const AUTHORITY_BLOB = '1a79cf67866ef1f6c0a5dc06155630e7988a67e0';

    private const ROOT = 'database/migrations/stage5/learner-slot-publication';

    private const NODE = 'S5BOOK-TBL-LEARNER-SLOT-PUBLICATIONS';

    private const PHASES = ['preflight', 'expand', 'validate'];

    /** @var PublicationRegistry */
    private array $registry;

    public function __construct()
    {
        /** @var PublicationRegistry $registry */
        $registry = json_decode((string) file_get_contents(base_path(self::REGISTRY_FILE)), true, 512, JSON_THROW_ON_ERROR);
        $this->registry = $registry;
    }

    public function validate(): void
    {
        $prior = new Stage5StudentProgressMigrationPlan;
        $prior->validate();
        $this->assert($prior->identity() === 'd844b3e5c74844e6e9a357aa3271ff9b68bac93dc7fdcd6fa28d3ab44b9c978a', 'Student progress plan identity changed.');
        $this->assert($prior->executionIdentity() === 'ae158ce5aad8ffb6ba84b12ce56ec3fe9ff6b16b87b77dea965ad2cc8d332389', 'Student progress execution identity changed.');
        $this->assert($this->gitBlobSha(self::PLAN_FILE) === self::PLAN_BLOB, 'Learner publication plan blob mismatch.');
        $this->assert($this->gitBlobSha(self::REGISTRY_FILE) === self::REGISTRY_BLOB, 'Learner publication registry blob mismatch.');
        $this->assert($this->gitBlobSha(self::AUTHORITY_FILE) === self::AUTHORITY_BLOB, 'Learner publication authority blob mismatch.');

        $registry = $this->registry;
        $this->assert($registry['schema_version'] === 1 && $registry['plan_identity'] === self::PLAN_IDENTITY
            && $registry['execution_identity'] === self::EXECUTION_IDENTITY && $registry['stage5_root'] === self::ROOT
            && $registry['claim_any_DDL_implemented'], 'Learner publication registry identity mismatch.');
        $this->assert(array_column($registry['implemented_steps'], 'phase') === self::PHASES, 'Learner publication phase set mismatch.');

        $registered = [];
        foreach ($registry['implemented_steps'] as $step) {
            $this->assert($step['node_id'] === self::NODE && $step['restart_classification'] === 'manual_review'
                && ! $step['safe_down'], 'Learner publication step contract mismatch.');
            $this->assert(str_starts_with($step['migration_file'], self::ROOT.'/'.$step['phase'].'/'.self::NODE.'/'), 'Learner publication step path mismatch.');
            $this->assert(pathinfo($step['migration_file'], PATHINFO_FILENAME) === $step['migration_name'], 'Learner publication migration name mismatch.');
            $this->assert($this->gitBlobSha($step['migration_file']) === $step['file_git_blob'], 'Learner publication migration blob mismatch.');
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
        $this->assert($actual === $registered, 'Unregistered or missing learner publication migration.');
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

    /** @return list<PublicationStep> */
    public function phaseSteps(string $phase): array
    {
        $this->assert(in_array($phase, self::PHASES, true), 'Unknown learner publication migration phase.');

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
            throw new LogicException('Unknown learner publication migration phase.');
        }

        foreach (array_slice(self::PHASES, 0, $index) as $priorPhase) {
            foreach ($this->phaseSteps($priorPhase) as $step) {
                $this->assert(in_array($step['migration_name'], $appliedMigrations, true), 'Earlier learner publication phase is not fully applied.');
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
        $this->assert(is_file(base_path($path)), 'Missing registered learner publication file: '.$path);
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
