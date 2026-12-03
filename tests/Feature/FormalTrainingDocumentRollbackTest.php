<?php

namespace Tests\Feature;

use App\Modules\FormalDocuments\FormalTrainingDocumentRenderer;
use App\Modules\FormalDocuments\FormalTrainingDocumentService;
use App\Support\Migrations\Stage5FormalDocumentsMigrationPlan;
use Database\Seeders\FormalTrainingDocumentTemplateSeeder;
use Database\Seeders\ResourceReferenceCatalogSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ReflectionClass;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Process\Process;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class FormalTrainingDocumentRollbackTest extends TestCase
{
    private const SEEDER = 'database/seeders/FormalTrainingDocumentTemplateSeeder.php';

    private const PATCH = 'tests/Fixtures/formal-document-rollback-A.patch';

    private const TEST = 'tests/Feature/FormalTrainingDocumentRollbackTest.php';

    /**
     * The ordinary suite runs the complete orchestrator. Each child is a new
     * PHP process, booting a separate checkout with a real persistent disk.
     * Only the initial child for each disposable database runs migrations.
     */
    public function test_pdf_v2_rollback_across_real_code_releases(): void
    {
        $phase = getenv('OSK_ROLLBACK_TEST_PHASE');
        if ($phase !== false) {
            $this->runPhase($phase);

            return;
        }

        $this->assertSame('testing', app()->environment());
        $this->assertSame('pgsql', config('database.default'));
        $this->assertSame('127.0.0.1', config('database.connections.pgsql.host'));
        $this->assertSame('osk_panel', config('database.connections.pgsql.database'));
        $this->assertSame('osk_panel', config('database.connections.pgsql.username'));
        $this->assertEmpty(config('database.connections.pgsql.url'));
        $this->assertSame('osk_panel', DB::selectOne('SELECT current_database() AS name')->name);

        $token = bin2hex(random_bytes(8));
        $root = sys_get_temp_dir().'/osk-pdf-rollback-'.$token;
        $dbV2 = 'osk_rb_'.$token.'_v2';
        $dbV1 = 'osk_rb_'.$token.'_v1';
        File::makeDirectory($root, 0700);
        $created = [];

        try {
            $this->assertSame('b0438d393ce1e07c9dc9840ce69e5afbad58a02b541caf4c15a009158f049ccd', hash_file('sha256', base_path(self::PATCH)));
            $this->assertCode('B');
            $archive = $root.'/source.tar';
            $this->command(['git', 'archive', '--format=tar', '--output='.$archive, 'HEAD'], base_path());
            foreach (['A', 'B'] as $release) {
                $directory = $root.'/'.$release;
                File::makeDirectory($directory, 0700);
                $this->command(['tar', '-xf', $archive, '-C', $directory], base_path());
                $this->command(['cp', '-a', base_path('vendor'), $directory.'/vendor'], base_path());
                File::ensureDirectoryExists($directory.'/bootstrap/cache');
                File::ensureDirectoryExists($directory.'/storage/framework/sessions');
                File::ensureDirectoryExists($directory.'/storage/framework/views');
                File::ensureDirectoryExists($directory.'/storage/framework/cache/data');
                File::ensureDirectoryExists($directory.'/storage/logs');
                // No environment file from the original checkout is copied.
                // Values are injected into the child process and PHPUnit config.
                File::put($directory.'/.env', "# Disposable test environment\n");
            }
            $this->command(['git', 'apply', '--check', $root.'/A/'.self::PATCH], $root.'/A');
            $this->command(['git', 'apply', $root.'/A/'.self::PATCH], $root.'/A');
            $this->assertSame('aff402e9c7600290f07c88c35af0a660ff86768c', $this->blob($root.'/A/'.self::SEEDER));
            $this->assertSame('d380383b2443f6c85501ae4671b3fd04ae4df70f', $this->blob($root.'/B/'.self::SEEDER));

            foreach ([$dbV2, $dbV1] as $database) {
                DB::statement('CREATE DATABASE "'.$database.'"');
                $created[] = $database;
                File::makeDirectory($root.'/'.$database, 0700);
            }

            foreach ([
                ['B', 'v2-create', $dbV2],
                ['A', 'v2-rollback', $dbV2],
                ['B', 'v2-return', $dbV2],
                ['A', 'v1-create', $dbV1],
                ['B', 'v1-return', $dbV1],
            ] as [$release, $step, $database]) {
                $process = new Process(
                    [PHP_BINARY, 'vendor/bin/phpunit', '--fail-on-warning', self::TEST],
                    $root.'/'.$release,
                    [
                        'APP_BASE_PATH' => $root.'/'.$release,
                        'APP_ENV' => 'testing',
                        'DB_CONNECTION' => 'pgsql',
                        'DB_HOST' => '127.0.0.1',
                        'DB_PORT' => (string) config('database.connections.pgsql.port'),
                        'DB_DATABASE' => $database,
                        'DB_USERNAME' => (string) config('database.connections.pgsql.username'),
                        'DB_PASSWORD' => (string) config('database.connections.pgsql.password'),
                        'DB_URL' => false,
                        'CACHE_STORE' => 'array',
                        'SESSION_DRIVER' => 'array',
                        'QUEUE_CONNECTION' => 'sync',
                        'MAIL_MAILER' => 'array',
                        'OSK_ROLLBACK_TEST_PHASE' => $step,
                        'OSK_ROLLBACK_TEST_DIRECTORY' => $root,
                        'OSK_ROLLBACK_TEST_DATABASE' => $database,
                    ],
                    null,
                    120,
                );
                $exit = $process->run();
                $output = $process->getOutput().$process->getErrorOutput();
                fwrite(STDOUT, $output);
                $this->assertSame(0, $exit, 'Rollback child failed: '.$step);
                $this->assertStringContainsString('ROLLBACK_PHASE_PASS '.$step.' ', $output);
            }

            fwrite(STDOUT, "ROLLBACK_TWO_DATABASES=PASS\n");
        } finally {
            foreach ($created as $database) {
                DB::statement('DROP DATABASE "'.$database.'" WITH (FORCE)');
            }
            File::deleteDirectory($root);
        }
    }

    /** @param list<string> $arguments */
    private function command(array $arguments, string $cwd): void
    {
        $process = new Process($arguments, $cwd, timeout: 120);
        $process->mustRun();
    }

    private function blob(string $path): string
    {
        $bytes = file_get_contents($path);
        $this->assertIsString($bytes);

        return sha1('blob '.strlen($bytes)."\0".$bytes);
    }

    private function assertCode(string $release): void
    {
        $expected = [
            FormalTrainingDocumentRenderer::class => ['app/Modules/FormalDocuments/FormalTrainingDocumentRenderer.php', 'b144298fe8b2db2992ec0dbbb2e6723dbc4b2514'],
            FormalTrainingDocumentService::class => ['app/Modules/FormalDocuments/FormalTrainingDocumentService.php', '9cd64f424b21e52694b5e413bc48142550b9dbe2'],
            FormalTrainingDocumentTemplateSeeder::class => [self::SEEDER, $release === 'A' ? 'aff402e9c7600290f07c88c35af0a660ff86768c' : 'd380383b2443f6c85501ae4671b3fd04ae4df70f'],
        ];
        foreach ($expected as $class => [$path, $sha]) {
            $this->assertSame(realpath(base_path($path)), (new ReflectionClass($class))->getFileName());
            $this->assertSame($sha, $this->blob(base_path($path)));
        }
    }

    private function runPhase(string $phase): void
    {
        $this->assertContains($phase, ['v2-create', 'v2-rollback', 'v2-return', 'v1-create', 'v1-return']);
        $release = in_array($phase, ['v2-rollback', 'v1-create'], true) ? 'A' : 'B';
        $root = getenv('OSK_ROLLBACK_TEST_DIRECTORY');
        $database = getenv('OSK_ROLLBACK_TEST_DATABASE');
        $this->assertIsString($root);
        $this->assertIsString($database);
        $this->assertMatchesRegularExpression('/^osk_rb_[a-f0-9]{16}_v[12]$/', $database);
        $this->assertSame($root.'/'.$release, base_path());
        $this->assertSame('testing', app()->environment());
        $this->assertSame('pgsql', config('database.default'));
        $this->assertSame('127.0.0.1', config('database.connections.pgsql.host'));
        $this->assertSame($database, DB::selectOne('SELECT current_database() AS name')->name);
        $this->assertStringEndsWith(str_starts_with($phase, 'v2') ? '_v2' : '_v1', $database);
        $this->assertCode($release);

        $disk = $root.'/'.$database.'/files';
        File::ensureDirectoryExists($disk);
        config([
            'formal_documents.document_storage_disk' => 'local',
            'filesystems.disks.local.root' => $disk,
        ]);
        Storage::forgetDisk('local');
        $stateFile = $root.'/'.$database.'/evidence.json';
        $oid = DB::selectOne('SELECT oid::text AS oid FROM pg_database WHERE datname = current_database()')->oid;
        $this->assertIsString($oid);

        if (in_array($phase, ['v2-create', 'v1-create'], true)) {
            $this->assertFileDoesNotExist($stateFile);
            $this->assertFalse(DB::getSchemaBuilder()->hasTable('formal_training_document_templates'));
            FoundationSchema::reset();
            $this->assertDatabaseCount('formal_training_document_templates', 0);
            $this->applyFinalFormalDocumentSchema();
            $actor = $this->formalActor();
            $course = $this->courseFixture($actor);
            $version = $phase === 'v2-create' ? 'v2' : 'v1';
            $preview = $this->preview($actor, $course['id'], 'training_record_card');
            $this->assertSame($version, $preview['template']['template_version']);
            $this->assertSame('formal-training-'.$version, $preview['template']['renderer_version']);
            $this->assertSame(45, $preview['totals']['osk_theory_minutes']);
            $first = $this->approveFromPreview($actor, $course['id'], $preview, '"v1"');
            $this->assertSame(1, $first['revision']);
            $state = [
                'oid' => $oid,
                'database' => $database,
                'disk' => $disk,
                'actor' => $actor,
                'course' => $course,
                'template' => $this->templateRow(),
                'first' => $this->documentProof($actor, $first['id'], $version),
            ];

            if ($phase === 'v2-create') {
                $correctionId = (string) Str::uuid7();
                DB::table('training_hour_ledger_entries')->insert([
                    'id' => $correctionId,
                    'organization_id' => $actor['organization_id'],
                    'course_enrollment_id' => $course['id'],
                    'training_session_id' => null,
                    'entry_type' => 'correction',
                    'training_part' => 'theory',
                    'minutes' => 15,
                    'source_entry_id' => null,
                    'reason' => 'synthetic rollback correction',
                    'actor_user_id' => $actor['user_id'],
                    'created_at' => now(),
                ]);
                DB::table('course_enrollments')->where('id', $course['id'])->update([
                    'version' => 2,
                    'updated_at' => now(),
                ]);
                $state['correction'] = (array) DB::table('training_hour_ledger_entries')->where('id', $correctionId)->firstOrFail();
            }
            $state['source'] = $this->sourceProof($course['id']);
            $this->assertDatabaseCount('formal_training_documents', 1);
            $this->saveState($stateFile, $state);
        } else {
            // No reset, migrations, dump, restore, or replacement of the files.
            $this->assertFileExists($stateFile);
            $state = json_decode(File::get($stateFile), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($oid, $state['oid']);
            $this->assertSame($database, $state['database']);
            $this->assertSame($disk, $state['disk']);
            $actor = $state['actor'];
            $course = $state['course'];
            $version = $phase === 'v1-return' ? 'v1' : 'v2';
            $this->assertSame($state['source'], $this->sourceProof($course['id']));
            $this->assertSame($state['template'], $this->templateRow());
            $this->assertSame($state['first'], $this->documentProof($actor, $state['first']['id'], $version));

            app(FormalTrainingDocumentTemplateSeeder::class)->run();
            $this->assertSame($state['template'], $this->templateRow());
            $this->assertDatabaseCount('formal_training_document_templates', 2);
            $preview = $this->preview($actor, $course['id'], 'training_record_card');
            $this->assertSame($version, $preview['template']['template_version']);
            $this->assertSame('formal-training-'.$version, $preview['template']['renderer_version']);
            $this->assertSame($state['template']['id'], $preview['template']['id']);
            $this->assertSame($state['template']['template_content_hash'], $preview['template']['template_content_hash']);

            if ($phase === 'v2-rollback') {
                $this->assertDatabaseCount('formal_training_documents', 1);
                $this->assertSame($state['correction'], (array) DB::table('training_hour_ledger_entries')->where('id', $state['correction']['id'])->firstOrFail());
                $this->assertSame(60, $preview['totals']['osk_theory_minutes']);
                $this->assertSame(2, $preview['course_version']);
                $this->assertSame('regeneration_required', $preview['freshness']);
                $this->assertSame($state['first']['id'], $preview['latest_document']['id']);
                $second = $this->approveFromPreview($actor, $course['id'], $preview, '"v2"');
                $this->assertSame(2, $second['revision']);
                $state['second'] = $this->documentProof($actor, $second['id'], 'v2', 60);
                $this->assertNotSame($state['first']['id'], $state['second']['id']);
                $this->assertNotSame($state['first']['sha256'], $state['second']['sha256']);
                $this->assertSame($state['first'], $this->documentProof($actor, $state['first']['id'], 'v2'));
                app(FormalTrainingDocumentTemplateSeeder::class)->run();
                $this->assertSame($state['template'], $this->templateRow());
                $this->assertSame($state['second'], $this->documentProof($actor, $second['id'], 'v2', 60));
                $this->assertDatabaseCount('formal_training_documents', 2);
                $this->saveState($stateFile, $state);
            } elseif ($phase === 'v2-return') {
                $this->assertDatabaseCount('formal_training_documents', 2);
                $this->assertSame($state['second'], $this->documentProof($actor, $state['second']['id'], 'v2', 60));
                $this->assertSame(60, $preview['totals']['osk_theory_minutes']);
                $this->assertSame('fresh', $preview['freshness']);
                $this->assertSame($state['second']['id'], $preview['latest_document']['id']);
            } else {
                $this->assertDatabaseCount('formal_training_documents', 1);
                $this->assertSame('fresh', $preview['freshness']);
                $this->assertSame($state['first']['id'], $preview['latest_document']['id']);
                $this->assertSame(45, $preview['totals']['osk_theory_minutes']);
            }
            $this->assertSame($state['source'], $this->sourceProof($course['id']));
        }

        $this->assertDatabaseCount('formal_training_document_templates', 2);
        $this->assertSame(1, DB::table('formal_training_document_templates')->where('document_type', 'training_record_card')->count());
        $this->assertSame(1, DB::table('formal_training_document_templates')->where('document_type', 'theory_delivery_journal')->where('renderer_version', 'formal-training-v1')->count());
        $this->assertSame(1, DB::table('pg_trigger')->where('tgname', 'formal_training_document_templates_used_immutable_guard')->where('tgenabled', 'O')->count());
        $this->assertSame(1, DB::table('pg_constraint')->where('conname', 'formal_training_document_templates_effective_nonoverlap')->count());
        fwrite(STDOUT, 'ROLLBACK_PHASE_PASS '.$phase.' '.json_encode([
            'release' => $release,
            'seeder_blob' => $this->blob(base_path(self::SEEDER)),
            'database' => $database,
            'database_oid' => $oid,
            'template' => $state['template']['id'],
            'renderer' => $state['template']['renderer_version'],
            'R1' => $state['first'],
            'R2' => $state['second'] ?? null,
            'correction_minutes' => $state['correction']['minutes'] ?? null,
        ], JSON_THROW_ON_ERROR)."\n");
    }

    private function templateRow(): array
    {
        return (array) DB::table('formal_training_document_templates')->where('document_type', 'training_record_card')->sole();
    }

    private function sourceProof(string $courseId): array
    {
        return [
            'course' => (array) DB::table('course_enrollments')->where('id', $courseId)->firstOrFail(),
            'ledger' => DB::table('training_hour_ledger_entries')->where('course_enrollment_id', $courseId)->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all(),
            'external' => DB::table('recognized_external_training')->where('course_enrollment_id', $courseId)->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all(),
        ];
    }

    private function documentProof(array $actor, string $id, string $version, int $theoryMinutes = 45): array
    {
        $response = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->get('/api/v1/formal-training-documents/'.$id.'/file')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $bytes = $response->getContent();
        $this->assertIsString($bytes);
        $this->assertStringStartsWith('%PDF-1.4', $bytes);
        $this->assertStringContainsString(bin2hex('Rodzaj szkolenia: '.($version === 'v2' ? 'Podstawowe' : 'basic')), $bytes);
        $this->assertStringContainsString(bin2hex('Razem teoria: '.$theoryMinutes.' min'), $bytes);
        $row = DB::table('formal_training_documents')->where('id', $id)->firstOrFail();
        $asset = DB::table('file_assets')->where('id', $row->asset_id)->firstOrFail();
        $this->assertSame('formal-training-'.$version, $row->renderer_version_snapshot);
        $this->assertSame($version, $row->template_version_snapshot);
        $this->assertSame($this->templateRow()['id'], $row->formal_training_document_template_id);
        $this->assertSame($this->templateRow()['template_content_hash'], $row->template_hash_snapshot);
        $this->assertSame(hash('sha256', $bytes), $row->content_hash);
        $this->assertSame($row->content_hash, $asset->sha256);
        $this->assertSame('local', $asset->storage_disk);
        $this->assertSame(strlen($bytes), (int) $asset->size_bytes);
        $this->assertSame($bytes, Storage::disk('local')->get($asset->storage_key));

        return [
            'id' => $id,
            'revision' => (int) $row->revision,
            'sha256' => $row->content_hash,
            'asset_id' => $row->asset_id,
            'storage_key' => $asset->storage_key,
            'size' => (int) $asset->size_bytes,
        ];
    }

    private function saveState(string $path, array $state): void
    {
        $this->assertNotFalse(File::put($path, json_encode($state, JSON_THROW_ON_ERROR)));
    }

    /** @return array{organization_id:string,user_id:string,membership_id:string,session_id:string} */
    private function formalActor(): array
    {
        $actor = FoundationSchema::actor();
        foreach (['formal_documents.view', 'formal_documents.approve', 'formal_documents.download', 'formal_documents.deliver'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }

        return $actor;
    }

    /**
     * @param  array{organization_id:string,user_id:string,membership_id:string,session_id:string}  $actor
     * @return array{id:string}
     */
    private function courseFixture(array $actor, string $documentMode = 'paper'): array
    {
        $studentId = (string) Str::uuid7();
        DB::table('students')->insert([
            'id' => $studentId,
            'organization_id' => $actor['organization_id'],
            'first_name' => 'Anna',
            'last_name' => 'Nowak',
            'birth_date' => '1990-05-17',
            'no_pesel_declared' => true,
            'version' => 1,
            'created_at' => now()->subMonth(),
            'updated_at' => now()->subMonth(),
        ]);

        $instructorId = (string) Str::uuid7();
        DB::table('staff_profiles')->insert([
            'id' => $instructorId,
            'organization_id' => $actor['organization_id'],
            'first_name' => 'Jan',
            'last_name' => 'Kowalski',
            'email_normalized' => strtolower($instructorId).'@example.test',
            'authorization_number' => 'INSTR-001',
            'created_at' => now()->subMonth(),
            'updated_at' => now()->subMonth(),
        ]);

        $categoryId = (string) DB::table('driving_categories')->where('code', 'B')->value('id');
        $courseId = (string) Str::uuid7();
        DB::table('course_enrollments')->insert([
            'id' => $courseId,
            'organization_id' => $actor['organization_id'],
            'student_id' => $studentId,
            'training_type' => 'basic',
            'driving_category_id' => $categoryId,
            'started_at' => now()->subDays(10),
            'lead_instructor_id' => $instructorId,
            'training_stage' => 'theory',
            'version' => 1,
            'requirements_revision' => 1,
            'document_mode' => $documentMode,
            'document_mode_selected_at' => now()->subDays(11),
            'document_mode_selected_by_user_id' => $actor['user_id'],
            'created_at' => now()->subDays(12),
            'updated_at' => now()->subDays(10),
        ]);

        DB::table('training_requirement_profiles')->insert([
            'id' => (string) Str::uuid7(),
            'organization_id' => $actor['organization_id'],
            'course_enrollment_id' => $courseId,
            'requirements_revision' => 1,
            'course_version_after' => 1,
            'rule_set_version' => 'test-v1',
            'trigger_code' => 'course_create',
            'calculation_reason' => null,
            'calculated_by_user_id' => $actor['user_id'],
            'input_snapshot' => '{}',
            'base_output_snapshot' => '{}',
            'effective_output_snapshot' => '{}',
            'manual_override_decision_id' => null,
            'theory_training_required' => true,
            'minimum_theory_minutes' => 1350,
            'internal_theory_exam_required' => true,
            'practical_training_required' => true,
            'minimum_practical_minutes' => 1800,
            'internal_practical_exam_required' => true,
            'exemption_basis_code' => null,
            'calculated_at' => now()->subDays(10),
            'superseded_at' => null,
        ]);

        DB::table('training_hour_ledger_entries')->insert([
            'id' => (string) Str::uuid7(),
            'organization_id' => $actor['organization_id'],
            'course_enrollment_id' => $courseId,
            'training_session_id' => null,
            'entry_type' => 'credit',
            'training_part' => 'theory',
            'minutes' => 45,
            'source_entry_id' => null,
            'reason' => 'synthetic formal theory evidence',
            'actor_user_id' => $actor['user_id'],
            'created_at' => now()->subDays(5),
        ]);

        DB::table('recognized_external_training')->insert([
            'id' => (string) Str::uuid7(),
            'organization_id' => $actor['organization_id'],
            'course_enrollment_id' => $courseId,
            'training_part' => 'practical',
            'recognized_minutes' => 120,
            'record_role' => 'documented_transfer',
            'source_kind' => 'documented_transfer',
            'source_school_reference' => 'OSK-OLD',
            'evidence_reference' => 'DOC-001',
            'reason' => 'synthetic transfer',
            'approved_by_user_id' => $actor['user_id'],
            'recognized_for_driving_category_id' => $categoryId,
            'recognized_for_training_type' => 'basic',
            'supersedes_record_id' => null,
            'created_at' => now()->subDays(9),
            'superseded_at' => null,
            'revoked_at' => null,
            'revoked_by_user_id' => null,
            'revocation_reason' => null,
        ]);

        return ['id' => $courseId];
    }

    /**
     * @param  array{organization_id:string,user_id:string,membership_id:string,session_id:string}  $actor
     * @return array<string,mixed>
     */
    private function preview(array $actor, string $courseId, string $documentType): array
    {
        return $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson("/api/v1/course-enrollments/{$courseId}/formal-documents/preview?document_type={$documentType}")
            ->assertOk()
            ->json();
    }

    /**
     * @param  array{organization_id:string,user_id:string,membership_id:string,session_id:string}  $actor
     * @param  array<string,mixed>  $preview
     * @return array<string,mixed>
     */
    private function approveFromPreview(array $actor, string $courseId, array $preview, string $etag): array
    {
        return $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->withHeader('If-Match', $etag)
            ->postJson("/api/v1/course-enrollments/{$courseId}/formal-documents", $this->approvalPayload($preview))
            ->assertCreated()
            ->json();
    }

    /**
     * @param  array<string,mixed>  $preview
     * @return array<string,mixed>
     */
    private function approvalPayload(array $preview): array
    {
        /** @var array<string,mixed> $template */
        $template = $preview['template'];

        return [
            'document_type' => $preview['document_type'],
            'requirements_revision' => $preview['requirements_revision'],
            'evidence_bundle_hash' => $preview['evidence_bundle_hash'],
            'template_id' => $template['id'],
            'template_version' => $template['template_version'],
            'renderer_version' => $template['renderer_version'],
            'template_content_hash' => $template['template_content_hash'],
        ];
    }

    private function applyFinalFormalDocumentSchema(): void
    {
        foreach (['preflight', 'backfill', 'validate', 'contract'] as $phase) {
            $extension = app(Stage5FormalDocumentsMigrationPlan::class);
            $extension->validate();
            $exit = Artisan::call('migration:stage5:formal-docs:controlled', [
                '--plan' => $extension->identity(),
                '--execution' => $extension->executionIdentity(),
                '--phase' => $phase,
                '--force' => true,
            ]);
            $this->assertSame(Command::SUCCESS, $exit, Artisan::output());
        }

        app(ResourceReferenceCatalogSeeder::class)->run();
        app(FormalTrainingDocumentTemplateSeeder::class)->run();
    }
}
