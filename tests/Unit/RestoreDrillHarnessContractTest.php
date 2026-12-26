<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class RestoreDrillHarnessContractTest extends TestCase
{
    public function test_implementation_ci_requires_every_runtime_shard_and_a_separate_restore_drill(): void
    {
        $root = dirname(__DIR__, 2);
        $workflow = file_get_contents($root.'/.github/workflows/implementation-ci.yml');
        $script = file_get_contents($root.'/scripts/ops/restore-drill.sh');
        $objectScript = file_get_contents($root.'/scripts/ops/restore-drill-object.php');
        $shardScript = file_get_contents($root.'/scripts/ci/run-runtime-test-shard.sh');

        $this->assertIsString($workflow);
        $this->assertIsString($script);
        $this->assertIsString($objectScript);
        $this->assertIsString($shardScript);

        $shardJobPosition = strpos($workflow, '  runtime-tests-shard:');
        $migrationJobPosition = strpos($workflow, '  runtime-migrations-and-restore:');
        $aggregateJobPosition = strpos($workflow, '  runtime-tests-and-migrations:');
        $browserJobPosition = strpos($workflow, '  browser-e2e:');

        $this->assertIsInt($shardJobPosition);
        $this->assertIsInt($migrationJobPosition);
        $this->assertIsInt($aggregateJobPosition);
        $this->assertIsInt($browserJobPosition);
        $this->assertLessThan($migrationJobPosition, $shardJobPosition);
        $this->assertLessThan($aggregateJobPosition, $migrationJobPosition);
        $this->assertLessThan($browserJobPosition, $aggregateJobPosition);

        $migrationBlock = substr($workflow, $migrationJobPosition, $aggregateJobPosition - $migrationJobPosition);
        $aggregateBlock = substr($workflow, $aggregateJobPosition, $browserJobPosition - $aggregateJobPosition);

        $schemaPosition = strpos($migrationBlock, 'Materialize isolated restore drill source schema');
        $drillPosition = strpos($migrationBlock, 'Run deterministic restore drill harness');
        $cleanupPosition = strpos($migrationBlock, 'Cleanup runtime');

        $this->assertIsInt($schemaPosition);
        $this->assertIsInt($drillPosition);
        $this->assertIsInt($cleanupPosition);
        $this->assertLessThan($drillPosition, $schemaPosition);
        $this->assertLessThan($cleanupPosition, $drillPosition);

        $this->assertStringContainsString('runtime-tests-shard', $aggregateBlock);
        $this->assertStringContainsString('runtime-migrations-and-restore', $aggregateBlock);
        $this->assertStringContainsString('if: always()', $aggregateBlock);
        $this->assertStringContainsString('shard: [0, 1, 2, 3, 4]', $workflow);
        $this->assertStringContainsString('run: bash scripts/ci/run-runtime-test-shard.sh "${{ matrix.shard }}" 5', $workflow);
        $this->assertStringContainsString('run-runtime-test-shard.sh --verify-only 5', $workflow);

        $this->assertStringContainsString("find tests/Unit tests/Feature -type f -name '*Test.php'", $shardScript);
        $this->assertStringContainsString('Duplicate test file in shard plan', $shardScript);
        $this->assertStringContainsString('does not cover every PHPUnit test file exactly once', $shardScript);
        $this->assertStringContainsString('vendor/bin/phpunit --fail-on-warning', $shardScript);

        $this->assertStringContainsString('pg_dump', $script);
        $this->assertStringContainsString('pg_restore', $script);
        $this->assertStringContainsString('RESTORE_DRILL_SOURCE_DB', $script);
        $this->assertStringContainsString('RESTORE_DRILL_TARGET_DB', $script);
        $this->assertStringContainsString('"production_target_evidence":false', $script);
        $this->assertStringContainsString('redis-cli FLUSHALL', $script);

        $this->assertStringContainsString('putBucketVersioning', $objectScript);
        $this->assertStringContainsString("'VersionId' => \$versionOneId", $objectScript);
        $this->assertStringContainsString("'production_target_evidence' => false", $objectScript);
    }
}
