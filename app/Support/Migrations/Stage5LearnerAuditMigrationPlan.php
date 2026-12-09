<?php

namespace App\Support\Migrations;

use LogicException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * @phpstan-type LearnerAuditStep array{node_id:string,phase:string,migration_file:string,migration_name:string,file_git_blob:string,restart_classification:string,safe_down:bool}
 * @phpstan-type LearnerAuditRegistry array{schema_version:int,plan_git_blob:string,helper_git_blob:string,stage5_root:string,implemented_steps:list<LearnerAuditStep>,claim_any_DDL_implemented:bool}
 */
final class Stage5LearnerAuditMigrationPlan
{
    public const PLAN_IDENTITY = '1484beecec797f14a9a1968a809198c42e575c8d';

    public const EXECUTION_IDENTITY = '219c54af5caf96367c03a8b643487fe4b1075f40';

    private const PLAN_FILE = 'database/migration-plan/stage5-learner-audit-plan.json';

    private const PLAN_BLOB = self::PLAN_IDENTITY;

    private const REGISTRY_FILE = 'database/migration-plan/stage5-learner-audit-implementations.json';

    private const REGISTRY_BLOB = self::EXECUTION_IDENTITY;

    private const AUTHORITY_FILE = 'specs/database/learner-audit-migration-extension.yml';

    private const AUTHORITY_BLOB = 'c362c666ecf6b2869ae8e2e1b1566803482a303a';

    private const ROOT = 'database/migrations/stage5/learner-audit';

    private const NODE = 'S5BOOK-CON-LEARNER-AUDIT-ACTOR';

    private const PHASES = ['preflight', 'expand', 'validate'];

    /** @var LearnerAuditRegistry */
    private array $registry;

    public function __construct()
    {
        /** @var LearnerAuditRegistry $registry */
        $registry = json_decode((string) file_get_contents(base_path(self::REGISTRY_FILE)), true, 512, JSON_THROW_ON_ERROR);
        $this->registry = $registry;
    }

    public function validate(): void
    {
        $prior = new Stage5LearnerSlotPublicationMigrationPlan;
        $prior->validate();
        $this->assert($prior->identity() === 'd68ed3b481ccbee6e27f6706ff457622827d79e28eea0befd806ad2b2fd75056', 'Learner publication plan identity changed.');
        $this->assert($prior->executionIdentity() === '701616b4f65394e9733d73577d8cf162cd91c12bcc1961a3b5938aa4673ba2d5', 'Learner publication execution identity changed.');
        $this->assert($this->gitBlobSha(self::PLAN_FILE) === self::PLAN_BLOB, 'Learner audit plan blob mismatch.');
        $this->assert($this->gitBlobSha(self::REGISTRY_FILE) === self::REGISTRY_BLOB, 'Learner audit registry blob mismatch.');
        $this->assert($this->gitBlobSha(self::AUTHORITY_FILE) === self::AUTHORITY_BLOB, 'Learner audit authority blob mismatch.');

        $registry = $this->registry;
        $this->assert($registry['schema_version'] === 1 && $registry['plan_git_blob'] === self::PLAN_IDENTITY
            && $registry['helper_git_blob'] === $this->gitBlobSha('app/Support/Migrations/LearnerAuditActorSchema.php') && $registry['stage5_root'] === self::ROOT
            && $registry['claim_any_DDL_implemented'], 'Learner audit registry identity mismatch.');
        $this->assert(array_column($registry['implemented_steps'], 'phase') === self::PHASES, 'Learner audit phase set mismatch.');

        $registered = [];
        foreach ($registry['implemented_steps'] as $step) {
            $this->assert($step['node_id'] === self::NODE && $step['restart_classification'] === 'manual_review'
                && ! $step['safe_down'], 'Learner audit step contract mismatch.');
            $this->assert(str_starts_with($step['migration_file'], self::ROOT.'/'.$step['phase'].'/'.self::NODE.'/'), 'Learner audit step path mismatch.');
            $this->assert(pathinfo($step['migration_file'], PATHINFO_FILENAME) === $step['migration_name'], 'Learner audit migration name mismatch.');
            $this->assert($this->gitBlobSha($step['migration_file']) === $step['file_git_blob'], 'Learner audit migration blob mismatch.');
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
        $this->assert($actual === $registered, 'Unregistered or missing learner audit migration.');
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

    /** @return list<LearnerAuditStep> */
    public function phaseSteps(string $phase): array
    {
        $this->assert(in_array($phase, self::PHASES, true), 'Unknown learner audit migration phase.');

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
            throw new LogicException('Unknown learner audit migration phase.');
        }

        foreach (array_slice(self::PHASES, 0, $index) as $priorPhase) {
            foreach ($this->phaseSteps($priorPhase) as $step) {
                $this->assert(in_array($step['migration_name'], $appliedMigrations, true), 'Earlier learner audit phase is not fully applied.');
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
        $this->assert(is_file(base_path($path)), 'Missing registered learner audit file: '.$path);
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
