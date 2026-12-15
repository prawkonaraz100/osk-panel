<?php

namespace Tests\Feature;

use App\Support\Migrations\Stage5FormalDocumentsMigrationPlan;
use Database\Seeders\FormalTrainingDocumentTemplateSeeder;
use Database\Seeders\ResourceReferenceCatalogSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class FormalTrainingDocumentRuntimeTest extends TestCase
{
    /** @var list<string> */
    private const STAGE5_PHASE_MIGRATIONS = [
        '2026_09_13_000050_preflight_formal_document_mode_legacy_rows',
        '2026_09_13_000060_backfill_formal_document_mode_legacy_rows',
        '2026_09_13_000070_validate_formal_document_mode',
        '2026_09_13_000080_validate_formal_training_document_templates',
        '2026_09_13_000090_validate_formal_training_documents',
        '2026_09_13_000095_validate_formal_training_document_events',
        '2026_09_13_000110_contract_formal_document_mode_not_null',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config(['formal_documents.document_storage_disk' => 'local']);

        FoundationSchema::ensureMigrated();
        $this->dropFormalDocumentFinalArtifacts();
        $this->resetPhaseRegistrations();
        FoundationSchema::reset();
        $this->applyFinalFormalDocumentSchema();
    }

    protected function tearDown(): void
    {
        $this->dropFormalDocumentFinalArtifacts();
        $this->resetPhaseRegistrations();
        FoundationSchema::reset();

        parent::tearDown();
    }

    public function test_preview_approval_download_and_replay_use_exact_immutable_evidence(): void
    {
        $actor = $this->formalActor();
        $course = $this->courseFixture($actor);

        $preview = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson("/api/v1/course-enrollments/{$course['id']}/formal-documents/preview?document_type=training_record_card")
            ->assertOk();

        $this->assertSame($course['id'], $preview->json('course_enrollment_id'));
        $this->assertSame(1, $preview->json('course_version'));
        $this->assertSame(1, $preview->json('requirements_revision'));
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $preview->json('evidence_bundle_hash'));
        $this->assertSame('regeneration_required', $preview->json('freshness'));
        $this->assertSame(45, $preview->json('totals.osk_theory_minutes'));
        $this->assertSame(120, $preview->json('totals.external_practical_minutes'));

        $approval = $this->approvalPayload($preview->json());
        $key = (string) Str::uuid7();
        $approved = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $key)
            ->withHeader('If-Match', '"v1"')
            ->postJson("/api/v1/course-enrollments/{$course['id']}/formal-documents", $approval)
            ->assertCreated();

        $documentId = (string) $approved->json('id');
        $this->assertSame(1, $approved->json('revision'));
        $this->assertSame($preview->json('evidence_bundle_hash'), $approved->json('evidence_bundle_hash'));
        $this->assertDatabaseCount('formal_training_documents', 1);
        $this->assertSame(
            ['approved', 'generated'],
            DB::table('formal_training_document_events')
                ->where('formal_training_document_id', $documentId)
                ->orderBy('event_type')
                ->pluck('event_type')
                ->all(),
        );
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'formal_document.approved')->count());
        $this->assertSame(1, DB::table('outbox_messages')->where('event_type', 'formal_document.approved')->count());

        $replayed = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $key)
            ->withHeader('If-Match', '"v1"')
            ->postJson("/api/v1/course-enrollments/{$course['id']}/formal-documents", $approval)
            ->assertCreated();
        $this->assertSame($documentId, $replayed->json('id'));
        FoundationSchema::grant($actor['membership_id'], 'formal_documents.approve', []);
        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $key)
            ->withHeader('If-Match', '"v1"')
            ->postJson("/api/v1/course-enrollments/{$course['id']}/formal-documents", $approval)
            ->assertForbidden()->assertJsonMissingPath('content_hash');
        FoundationSchema::grant($actor['membership_id'], 'formal_documents.approve', ['organization']);
        $this->assertDatabaseCount('formal_training_documents', 1);

        $sameEvidenceNewKey = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->withHeader('If-Match', '"v1"')
            ->postJson("/api/v1/course-enrollments/{$course['id']}/formal-documents", $approval)
            ->assertCreated();
        $this->assertSame($documentId, $sameEvidenceNewKey->json('id'));
        $this->assertDatabaseCount('formal_training_documents', 1);

        $download = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->get("/api/v1/formal-training-documents/{$documentId}/file")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $contentHash = (string) DB::table('formal_training_documents')->where('id', $documentId)->value('content_hash');
        $this->assertSame($contentHash, hash('sha256', $download->getContent()));
        $this->assertStringStartsWith('%PDF-1.4', $download->getContent());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'formal_document.downloaded')->count());

        $fresh = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson("/api/v1/course-enrollments/{$course['id']}/formal-documents/preview?document_type=training_record_card")
            ->assertOk();
        $this->assertSame('fresh', $fresh->json('freshness'));
        $this->assertSame($documentId, $fresh->json('latest_document.id'));

        $file = "/api/v1/formal-training-documents/{$documentId}/file";
        $session = ['auth_session_id' => $actor['session_id']];
        $this->withSession($session)->getJson($file, ['X-Office-Context' => str_repeat('0', 64)])
            ->assertStatus(409)->assertJsonPath('error.code', 'OFFICE_CONTEXT_CHANGED');
        FoundationSchema::grant($actor['membership_id'], 'formal_documents.download', []);
        $this->withSession($session)->getJson($file)->assertForbidden();
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'formal_document.downloaded')->count());
    }

    public function test_dashboard_uses_canonical_latest_approved_document_evidence_without_lifecycle_writes(): void
    {
        $actor = $this->formalActor();
        $course = $this->courseFixture($actor);
        $session = ['auth_session_id' => $actor['session_id']];

        $eventsBefore = DB::table('formal_training_document_events')->count();
        $approvedAuditBefore = DB::table('audit_logs')->where('action', 'formal_document.approved')->count();
        $approvedOutboxBefore = DB::table('outbox_messages')->where('event_type', 'formal_document.approved')->count();

        $initial = $this->withSession($session)->getJson('/api/v1/dashboard')->assertOk();
        $initial->assertJsonPath('formal_document_freshness.available', true)
            ->assertJsonPath('formal_document_freshness.population_count', 1)
            ->assertJsonPath('formal_document_freshness.document_types.training_record_card.missing', 1)
            ->assertJsonPath('formal_document_freshness.document_types.theory_delivery_journal.missing', 1)
            ->assertJsonPath('formal_document_freshness.courses_requiring_regeneration', 1)
            ->assertJsonPath('formal_document_freshness.courses_both_fresh', 0);
        $this->assertStringNotContainsString($course['id'], json_encode($initial->json('formal_document_freshness'), JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('evidence_bundle_hash', json_encode($initial->json('formal_document_freshness'), JSON_THROW_ON_ERROR));

        $cardPreview = $this->preview($actor, $course['id'], 'training_record_card');
        $cardRevisionOne = $this->approveFromPreview($actor, $course['id'], $cardPreview, '"v1"');
        $this->assertSame(1, $cardRevisionOne['revision']);

        $partial = $this->withSession($session)->getJson('/api/v1/dashboard')->assertOk();
        $partial->assertJsonPath('formal_document_freshness.document_types.training_record_card.fresh', 1)
            ->assertJsonPath('formal_document_freshness.document_types.theory_delivery_journal.missing', 1)
            ->assertJsonPath('formal_document_freshness.courses_requiring_regeneration', 1)
            ->assertJsonPath('formal_document_freshness.courses_both_fresh', 0);

        $journalPreview = $this->preview($actor, $course['id'], 'theory_delivery_journal');
        $journalRevisionOne = $this->approveFromPreview($actor, $course['id'], $journalPreview, '"v1"');
        $this->assertSame(1, $journalRevisionOne['revision']);

        $fresh = $this->withSession($session)->getJson('/api/v1/dashboard')->assertOk();
        $fresh->assertJsonPath('formal_document_freshness.document_types.training_record_card.fresh', 1)
            ->assertJsonPath('formal_document_freshness.document_types.theory_delivery_journal.fresh', 1)
            ->assertJsonPath('formal_document_freshness.courses_requiring_regeneration', 0)
            ->assertJsonPath('formal_document_freshness.courses_both_fresh', 1)
            ->assertJsonPath('formal_document_freshness.courses_freshness_unavailable', 0);

        DB::table('course_enrollments')->where('id', $course['id'])->update([
            'started_at' => now()->subDays(9),
        ]);
        $stale = $this->withSession($session)->getJson('/api/v1/dashboard')->assertOk();
        $stale->assertJsonPath('formal_document_freshness.document_types.training_record_card.regeneration_required', 1)
            ->assertJsonPath('formal_document_freshness.document_types.theory_delivery_journal.regeneration_required', 1)
            ->assertJsonPath('formal_document_freshness.courses_requiring_regeneration', 1)
            ->assertJsonPath('formal_document_freshness.courses_both_fresh', 0);

        $cardRevisionTwoPreview = $this->preview($actor, $course['id'], 'training_record_card');
        $cardRevisionTwo = $this->approveFromPreview($actor, $course['id'], $cardRevisionTwoPreview, '"v1"');
        $this->assertSame(2, $cardRevisionTwo['revision']);

        $eventsBeforeLatestRead = DB::table('formal_training_document_events')->count();
        $approvedAuditBeforeLatestRead = DB::table('audit_logs')->where('action', 'formal_document.approved')->count();
        $approvedOutboxBeforeLatestRead = DB::table('outbox_messages')->where('event_type', 'formal_document.approved')->count();
        $latest = $this->withSession($session)->getJson('/api/v1/dashboard')->assertOk();
        $latest->assertJsonPath('formal_document_freshness.document_types.training_record_card.fresh', 1)
            ->assertJsonPath('formal_document_freshness.document_types.theory_delivery_journal.regeneration_required', 1)
            ->assertJsonPath('formal_document_freshness.courses_requiring_regeneration', 1)
            ->assertJsonPath('formal_document_freshness.courses_both_fresh', 0);

        $this->assertSame($eventsBefore + 6, $eventsBeforeLatestRead);
        $this->assertSame($approvedAuditBefore + 3, $approvedAuditBeforeLatestRead);
        $this->assertSame($approvedOutboxBefore + 3, $approvedOutboxBeforeLatestRead);
        $this->assertSame($eventsBeforeLatestRead, DB::table('formal_training_document_events')->count());
        $this->assertSame($approvedAuditBeforeLatestRead, DB::table('audit_logs')->where('action', 'formal_document.approved')->count());
        $this->assertSame($approvedOutboxBeforeLatestRead, DB::table('outbox_messages')->where('event_type', 'formal_document.approved')->count());
    }

    public function test_dashboard_omits_formal_document_freshness_without_existing_view_permission(): void
    {
        $actor = FoundationSchema::actor();

        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonMissingPath('formal_document_freshness');

        FoundationSchema::grant($actor['membership_id'], 'formal_documents.view', ['organization']);
        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('formal_document_freshness.available', true);

        FoundationSchema::grant($actor['membership_id'], 'formal_documents.view', []);
        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonMissingPath('formal_document_freshness');
    }

    public function test_dashboard_formal_freshness_is_tenant_scoped_and_respects_assigned_student_visibility(): void
    {
        $actor = $this->formalActor();
        $assignedCourse = $this->courseFixture($actor);
        $unassignedCourse = $this->courseFixture($actor);
        $assignedInstructor = DB::table('course_enrollments')->where('id', $assignedCourse['id'])->value('lead_instructor_id');

        FoundationSchema::grant($actor['membership_id'], 'formal_documents.view', ['assigned_students']);
        DB::table('staff_membership_links')->insert([
            'id' => (string) Str::uuid7(),
            'organization_id' => $actor['organization_id'],
            'staff_profile_id' => $assignedInstructor,
            'organization_membership_id' => $actor['membership_id'],
            'linked_at' => now(),
            'linked_by_user_id' => $actor['user_id'],
            'unlinked_at' => null,
            'unlinked_by_user_id' => null,
        ]);

        $scoped = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/dashboard')
            ->assertOk();
        $scoped->assertJsonPath('formal_document_freshness.available', true)
            ->assertJsonPath('formal_document_freshness.population_count', 1)
            ->assertJsonPath('formal_document_freshness.document_types.training_record_card.missing', 1)
            ->assertJsonPath('formal_document_freshness.document_types.theory_delivery_journal.missing', 1);

        $foreign = $this->formalActor();
        $this->courseFixture($foreign);
        FoundationSchema::grant($actor['membership_id'], 'formal_documents.view', ['organization']);
        $organizationScoped = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/dashboard')
            ->assertOk();
        $organizationScoped->assertJsonPath('formal_document_freshness.population_count', 2);
        $this->assertStringNotContainsString($foreign['organization_id'], json_encode($organizationScoped->json('formal_document_freshness'), JSON_THROW_ON_ERROR));
    }

    public function test_compatibility_initializes_v1_on_a_new_database_and_preserves_issued_pdf(): void
    {
        $this->assertCompatibilityOnFreshDatabase(false);
    }

    public function test_compatibility_preserves_an_already_issued_v2_and_approves_the_next_revision(): void
    {
        $this->assertCompatibilityOnFreshDatabase(true);
    }

    private function assertCompatibilityOnFreshDatabase(bool $existingV2): void
    {
        // Use the isolated PostgreSQL runtime already supplied by Implementation CI.
        // Never switch a real database or use an existing database as a fixture.
        $this->assertSame('testing', app()->environment());
        $this->assertSame('pgsql', config('database.default'));
        $this->assertSame('127.0.0.1', config('database.connections.pgsql.host'));
        $this->assertSame('osk_panel', config('database.connections.pgsql.username'));
        $this->assertSame('osk_panel', config('database.connections.pgsql.database'));
        $this->assertEmpty(config('database.connections.pgsql.url'));
        $this->assertSame('osk_panel', DB::selectOne('SELECT current_database() AS name')->name);

        $database = 'osk_compat_'.bin2hex(random_bytes(8));
        DB::statement('CREATE DATABASE "'.$database.'"');
        try {
            config(['database.connections.pgsql.database' => $database]);
            DB::purge('pgsql');
            $this->assertSame($database, DB::selectOne('SELECT current_database() AS name')->name);
            $this->assertFalse(DB::getSchemaBuilder()->hasTable('formal_training_document_templates'));
            FoundationSchema::reset();
            $this->applyFinalFormalDocumentSchema(seedTemplates: ! $existingV2);

            $version = $existingV2 ? 'v2' : 'v1';
            $renderer = 'formal-training-'.$version;
            $templateId = $existingV2
                ? '0199f88d-8d00-7000-8000-000000000103'
                : '0199f88d-8d00-7000-8000-000000000101';

            if ($existingV2) {
                // Recreate B's initial catalog on this empty disposable database only.
                // B and A have byte-identical renderer and approval service. R1 is
                // really issued via HTTP below, before running A's template seeder.
                $this->assertDatabaseCount('formal_training_document_templates', 0);
                foreach ([
                    [$templateId, 'training_record_card', 'v2', 'formal-training-v2'],
                    ['0199f88d-8d00-7000-8000-000000000102', 'theory_delivery_journal', 'v1', 'formal-training-v1'],
                ] as [$id, $type, $templateVersion, $rendererVersion]) {
                    DB::table('formal_training_document_templates')->insert([
                        'id' => $id,
                        'document_type' => $type,
                        'template_version' => $templateVersion,
                        'renderer_version' => $rendererVersion,
                        'template_content_hash' => hash('sha256', 'prawkonaraz|formal_training_document|'.$type.'|'.$templateVersion.'|'.$rendererVersion),
                        'effective_from' => '2026-01-01 00:00:00+00',
                        'effective_to' => null,
                        'created_at' => now(),
                    ]);
                }
            }

            $this->assertDatabaseCount('formal_training_document_templates', 2);
            $this->assertSame(1, DB::table('pg_trigger')->where('tgname', 'formal_training_document_templates_used_immutable_guard')->where('tgenabled', 'O')->count());
            $this->assertSame(1, DB::table('pg_constraint')->where('conname', 'formal_training_document_templates_effective_nonoverlap')->count());
            $catalog = $this->compatibilityCatalog();
            $actor = $this->formalActor();
            $course = $this->courseFixture($actor);
            $preview = $this->preview($actor, $course['id'], 'training_record_card');
            $this->assertSame($templateId, $preview['template']['id']);
            $this->assertSame($version, $preview['template']['template_version']);
            $this->assertSame($renderer, $preview['template']['renderer_version']);
            $this->assertSame(45, $preview['totals']['osk_theory_minutes']);
            $first = $this->approveFromPreview($actor, $course['id'], $preview, '"v1"');
            $this->assertSame(1, $first['revision']);
            $this->assertSame($renderer, $first['renderer_version']);
            $firstBytes = $this->compatibilityDownload($actor, $first['id'], $first['content_hash']);
            $this->assertStringContainsString(bin2hex('Rodzaj szkolenia: '.($existingV2 ? 'Podstawowe' : 'basic')), $firstBytes);
            $this->assertStringContainsString(bin2hex('Razem teoria: 45 min'), $firstBytes);
            $firstRow = (array) DB::table('formal_training_documents')->where('id', $first['id'])->firstOrFail();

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
                'reason' => 'synthetic compatibility correction',
                'actor_user_id' => $actor['user_id'],
                'created_at' => now(),
            ]);
            DB::table('course_enrollments')->where('id', $course['id'])->update([
                'version' => 2,
                'updated_at' => now(),
            ]);
            $correction = (array) DB::table('training_hour_ledger_entries')->where('id', $correctionId)->firstOrFail();

            app(FormalTrainingDocumentTemplateSeeder::class)->run();
            $this->assertSame($catalog, $this->compatibilityCatalog());
            $this->assertSame($firstBytes, $this->compatibilityDownload($actor, $first['id'], $first['content_hash']));
            $secondPreview = $this->preview($actor, $course['id'], 'training_record_card');
            $this->assertSame($preview['template'], $secondPreview['template']);
            $this->assertSame($first['id'], $secondPreview['latest_document']['id']);
            $this->assertSame('regeneration_required', $secondPreview['freshness']);
            $this->assertSame(60, $secondPreview['totals']['osk_theory_minutes']);
            $this->assertSame(2, $secondPreview['course_version']);
            $this->assertNotSame($preview['evidence_bundle_hash'], $secondPreview['evidence_bundle_hash']);
            $second = $this->approveFromPreview($actor, $course['id'], $secondPreview, '"v2"');
            $this->assertSame(2, $second['revision']);
            $this->assertSame($renderer, $second['renderer_version']);
            $secondBytes = $this->compatibilityDownload($actor, $second['id'], $second['content_hash']);
            $this->assertStringContainsString(bin2hex('Rodzaj szkolenia: '.($existingV2 ? 'Podstawowe' : 'basic')), $secondBytes);
            $this->assertStringContainsString(bin2hex('Razem teoria: 60 min'), $secondBytes);
            $this->assertNotSame($first['id'], $second['id']);
            $this->assertNotSame($first['content_hash'], $second['content_hash']);
            $this->assertDatabaseCount('formal_training_documents', 2);

            app(FormalTrainingDocumentTemplateSeeder::class)->run();
            $this->assertSame($catalog, $this->compatibilityCatalog());
            $this->assertSame($firstRow, (array) DB::table('formal_training_documents')->where('id', $first['id'])->firstOrFail());
            $this->assertSame($correction, (array) DB::table('training_hour_ledger_entries')->where('id', $correctionId)->firstOrFail());
            $this->assertSame($firstBytes, $this->compatibilityDownload($actor, $first['id'], $first['content_hash']));
            $this->assertSame($secondBytes, $this->compatibilityDownload($actor, $second['id'], $second['content_hash']));
            $fresh = $this->preview($actor, $course['id'], 'training_record_card');
            $this->assertSame('fresh', $fresh['freshness']);
            $this->assertSame($second['id'], $fresh['latest_document']['id']);
            $journal = $this->preview($actor, $course['id'], 'theory_delivery_journal');
            $this->assertSame('v1', $journal['template']['template_version']);
            $this->assertSame('formal-training-v1', $journal['template']['renderer_version']);

            fwrite(STDOUT, 'CARD_COMPATIBILITY_PASS '.json_encode([
                'scenario' => $existingV2 ? 'previously-issued-v2' : 'fresh-v1',
                'database' => $database,
                'template_id' => $templateId,
                'renderer' => $renderer,
                'R1' => ['id' => $first['id'], 'sha256' => hash('sha256', $firstBytes)],
                'R2' => ['id' => $second['id'], 'sha256' => hash('sha256', $secondBytes)],
                'theory_minutes' => $fresh['totals']['osk_theory_minutes'],
                'catalog_unchanged' => true,
                'journal' => $journal['template']['renderer_version'],
            ], JSON_THROW_ON_ERROR)."\n");
        } finally {
            DB::purge('pgsql');
            config(['database.connections.pgsql.database' => 'osk_panel']);
            DB::statement('DROP DATABASE "'.$database.'" WITH (FORCE)');
        }
    }

    private function compatibilityCatalog(): array
    {
        return DB::table('formal_training_document_templates')->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all();
    }

    private function compatibilityDownload(array $actor, string $id, string $hash): string
    {
        $bytes = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->get('/api/v1/formal-training-documents/'.$id.'/file')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->getContent();
        $this->assertIsString($bytes);
        $this->assertStringStartsWith('%PDF-1.4', $bytes);
        $this->assertSame($hash, hash('sha256', $bytes));

        return $bytes;
    }

    public function test_approval_rejects_stale_preview_when_evidence_changes_without_course_version_change(): void
    {
        $actor = $this->formalActor();
        $course = $this->courseFixture($actor);

        $preview = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson("/api/v1/course-enrollments/{$course['id']}/formal-documents/preview?document_type=training_record_card")
            ->assertOk();

        DB::table('training_hour_ledger_entries')->insert([
            'id' => (string) Str::uuid7(),
            'organization_id' => $actor['organization_id'],
            'course_enrollment_id' => $course['id'],
            'training_session_id' => null,
            'entry_type' => 'correction',
            'training_part' => 'theory',
            'minutes' => 15,
            'source_entry_id' => null,
            'reason' => 'direct SQL drift proof',
            'actor_user_id' => $actor['user_id'],
            'created_at' => now(),
        ]);

        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->withHeader('If-Match', '"v1"')
            ->postJson(
                "/api/v1/course-enrollments/{$course['id']}/formal-documents",
                $this->approvalPayload($preview->json()),
            )
            ->assertStatus(409);

        $this->assertDatabaseCount('formal_training_documents', 0);
        $this->assertDatabaseCount('file_assets', 0);
    }

    public function test_source_correction_creates_new_revision_and_preserves_old_document(): void
    {
        $actor = $this->formalActor();
        $course = $this->courseFixture($actor);

        $firstPreview = $this->preview($actor, $course['id'], 'training_record_card');
        $first = $this->approveFromPreview($actor, $course['id'], $firstPreview, '"v1"');

        DB::table('training_hour_ledger_entries')->insert([
            'id' => (string) Str::uuid7(),
            'organization_id' => $actor['organization_id'],
            'course_enrollment_id' => $course['id'],
            'training_session_id' => null,
            'entry_type' => 'correction',
            'training_part' => 'theory',
            'minutes' => 15,
            'source_entry_id' => null,
            'reason' => 'reviewed correction',
            'actor_user_id' => $actor['user_id'],
            'created_at' => now(),
        ]);
        DB::table('course_enrollments')->where('id', $course['id'])->update([
            'version' => 2,
            'updated_at' => now(),
        ]);

        $secondPreview = $this->preview($actor, $course['id'], 'training_record_card');
        $this->assertNotSame($firstPreview['evidence_bundle_hash'], $secondPreview['evidence_bundle_hash']);
        $this->assertSame('regeneration_required', $secondPreview['freshness']);

        $second = $this->approveFromPreview($actor, $course['id'], $secondPreview, '"v2"');

        $this->assertSame(1, $first['revision']);
        $this->assertSame(2, $second['revision']);
        $this->assertNotSame($first['id'], $second['id']);
        $this->assertDatabaseCount('formal_training_documents', 2);
        $this->assertDatabaseHas('formal_training_documents', [
            'id' => $first['id'],
            'revision' => 1,
            'evidence_bundle_hash' => $firstPreview['evidence_bundle_hash'],
        ]);
    }

    public function test_theory_journal_uses_same_canonical_evidence_without_inventing_module_source(): void
    {
        $actor = $this->formalActor();
        $course = $this->courseFixture($actor);

        $preview = $this->preview($actor, $course['id'], 'theory_delivery_journal');
        $approved = $this->approveFromPreview($actor, $course['id'], $preview, '"v1"');

        $this->assertSame('theory_delivery_journal', $approved['document_type']);
        $this->assertSame(45, $preview['totals']['osk_theory_minutes']);
        $this->assertSame(1, DB::table('formal_training_documents')
            ->where('document_type', 'theory_delivery_journal')->count());
    }

    public function test_freshness_projection_detects_source_drift_without_writing_events(): void
    {
        $actor = $this->formalActor();
        $course = $this->courseFixture($actor);

        $preview = $this->preview($actor, $course['id'], 'training_record_card');
        $document = $this->approveFromPreview($actor, $course['id'], $preview, '"v1"');

        $fresh = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson("/api/v1/course-enrollments/{$course['id']}/formal-documents/freshness")
            ->assertOk()
            ->json();

        $this->assertSame($course['id'], $fresh['course_enrollment_id']);
        $this->assertSame('training_record_card', $fresh['documents'][0]['document_type']);
        $this->assertSame('fresh', $fresh['documents'][0]['freshness']);
        $this->assertSame($document['id'], $fresh['documents'][0]['latest_document_id']);
        $this->assertSame('regeneration_required', $fresh['documents'][1]['freshness']);
        $this->assertDatabaseCount('formal_training_document_events', 2);

        DB::table('training_hour_ledger_entries')->insert([
            'id' => (string) Str::uuid7(),
            'organization_id' => $actor['organization_id'],
            'course_enrollment_id' => $course['id'],
            'training_session_id' => null,
            'entry_type' => 'correction',
            'training_part' => 'theory',
            'minutes' => 15,
            'source_entry_id' => null,
            'reason' => 'freshness projection drift proof',
            'actor_user_id' => $actor['user_id'],
            'created_at' => now(),
        ]);

        $stale = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson("/api/v1/course-enrollments/{$course['id']}/formal-documents/freshness")
            ->assertOk()
            ->json();

        $this->assertSame('regeneration_required', $stale['documents'][0]['freshness']);
        $this->assertNotSame(
            $stale['documents'][0]['current_evidence_bundle_hash'],
            $stale['documents'][0]['latest_evidence_bundle_hash'],
        );
        $this->assertDatabaseCount('formal_training_document_events', 2);
        $this->assertSame(
            0,
            DB::table('formal_training_document_events')->where('event_type', 'regeneration_detected')->count(),
        );
    }

    public function test_delivery_failure_rolls_back_and_retry_returns_only_current_authorized_evidence(): void
    {
        $actor = $this->formalActor();
        $course = $this->courseFixture($actor);
        $preview = $this->preview($actor, $course['id'], 'training_record_card');
        $document = $this->approveFromPreview($actor, $course['id'], $preview, '"v1"');
        $url = "/api/v1/formal-training-documents/{$document['id']}/delivery-events";
        $key = (string) Str::uuid7();
        $requestId = (string) Str::uuid7();
        $headers = ['Idempotency-Key' => $key, 'X-Request-Id' => $requestId];
        $session = ['auth_session_id' => $actor['session_id']];
        $input = ['event_type' => 'printed', 'reason' => 'private-test-marker-381'];
        $tables = ['formal_training_document_events', 'audit_logs', 'domain_events', 'outbox_messages', 'idempotency_records'];
        $counts = static fn (): array => array_map(static fn (string $table): int => DB::table($table)->count(), $tables);
        $before = $counts();
        $fail = true;
        DB::listen(static function (QueryExecuted $query) use (&$fail): void {
            if ($fail && str_starts_with($query->sql, 'insert into "outbox_messages"')
                && in_array('formal_document.delivery_recorded', $query->bindings, true)) {
                $fail = false;
                throw new RuntimeException('Synthetic delivery interruption');
            }
        });
        $this->withSession($session)->postJson($url, $input, $headers)
            ->assertStatus(500)->assertJsonMissingPath('reason');
        $this->assertFalse($fail);
        $this->assertSame($before, $counts());

        $created = $this->withSession($session)->postJson($url, $input, $headers)
            ->assertCreated()->assertJsonPath('reason', $input['reason'])->json();
        $after = $counts();
        $this->withSession($session)->postJson($url, $input, $headers)->assertCreated()->assertExactJson($created);
        $this->withSession($session)->postJson($url, ['reason' => 'changed'] + $input, $headers)->assertStatus(409);
        $this->assertSame($after, $counts());
        $receipt = DB::table('idempotency_records')->where('idempotency_key', $key)->sole();
        $this->assertSame(['id' => $created['id']], json_decode((string) $receipt->safe_response_snapshot, true, 512, JSON_THROW_ON_ERROR));
        $audit = DB::table('audit_logs')->where('request_id', $requestId)->sole();
        $event = DB::table('domain_events')->where('request_id', $requestId)->sole();
        $outbox = DB::table('outbox_messages')->where('request_id', $requestId)->sole();
        $this->assertSame($document['id'], $audit->entity_id);
        $this->assertSame($event->id, $outbox->domain_event_id);
        $this->assertSame($created['id'], json_decode((string) $audit->after_redacted_json, true, 512, JSON_THROW_ON_ERROR)['fields']['event_id']);
        $this->assertStringNotContainsString($input['reason'], json_encode([$audit, $event, $outbox, $receipt], JSON_THROW_ON_ERROR));

        FoundationSchema::grant($actor['membership_id'], 'formal_documents.deliver', []);
        $this->withSession($session)->postJson($url, $input, $headers)->assertForbidden()->assertJsonMissingPath('reason');
        $this->assertSame($after, $counts());
    }

    public function test_paper_delivery_events_are_append_only_idempotent_and_asset_bound(): void
    {
        $actor = $this->formalActor();
        $other = $this->formalActor();
        $course = $this->courseFixture($actor);
        $preview = $this->preview($actor, $course['id'], 'training_record_card');
        $document = $this->approveFromPreview($actor, $course['id'], $preview, '"v1"');
        $documentId = (string) $document['id'];

        $printKey = (string) Str::uuid7();
        $printed = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $printKey)
            ->postJson("/api/v1/formal-training-documents/{$documentId}/delivery-events", [
                'event_type' => 'printed',
                'reason' => 'wydruk do podpisu',
            ])
            ->assertCreated();

        $replayed = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $printKey)
            ->postJson("/api/v1/formal-training-documents/{$documentId}/delivery-events", [
                'event_type' => 'printed',
                'reason' => 'wydruk do podpisu',
            ])
            ->assertCreated();

        $this->assertSame($printed->json('id'), $replayed->json('id'));
        $this->assertSame(
            1,
            DB::table('formal_training_document_events')
                ->where('formal_training_document_id', $documentId)
                ->where('event_type', 'printed')
                ->count(),
        );

        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson("/api/v1/formal-training-documents/{$documentId}/delivery-events", [
                'event_type' => 'signed_scan_attached',
                'optional_asset_id' => $this->readyAsset($other, 'formal_training_signed_scan'),
            ])
            ->assertStatus(422);

        $wrongPurpose = $this->readyAsset($actor, 'staff_photo');
        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson("/api/v1/formal-training-documents/{$documentId}/delivery-events", [
                'event_type' => 'signed_scan_attached',
                'optional_asset_id' => $wrongPurpose,
            ])
            ->assertStatus(422);

        $signedScan = $this->readyAsset($actor, 'formal_training_signed_scan');
        $attached = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson("/api/v1/formal-training-documents/{$documentId}/delivery-events", [
                'event_type' => 'signed_scan_attached',
                'optional_asset_id' => $signedScan,
                'reason' => 'podpisany skan papierowego dokumentu',
            ])
            ->assertCreated();

        $this->assertSame($signedScan, $attached->json('optional_asset_id'));

        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson("/api/v1/formal-training-documents/{$documentId}/delivery-events", [
                'event_type' => 'electronic_presented',
            ])
            ->assertStatus(422);

        $events = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson("/api/v1/formal-training-documents/{$documentId}/events")
            ->assertOk()
            ->json();

        $eventTypes = array_column($events, 'event_type');
        $this->assertContains('generated', $eventTypes);
        $this->assertContains('approved', $eventTypes);
        $this->assertContains('printed', $eventTypes);
        $this->assertContains('signed_scan_attached', $eventTypes);
        $this->assertNotContains('electronic_presented', $eventTypes);
        $this->assertDatabaseCount('formal_training_documents', 1);
        $this->assertSame(
            (string) $document['content_hash'],
            (string) DB::table('formal_training_documents')->where('id', $documentId)->value('content_hash'),
        );
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'formal_document.delivery_recorded')->count());
        $this->assertSame(2, DB::table('outbox_messages')->where('event_type', 'formal_document.delivery_recorded')->count());
    }

    public function test_electronic_delivery_rejects_paper_only_events_and_does_not_claim_signature(): void
    {
        $actor = $this->formalActor();
        $course = $this->courseFixture($actor, 'electronic');
        $preview = $this->preview($actor, $course['id'], 'training_record_card');
        $document = $this->approveFromPreview($actor, $course['id'], $preview, '"v1"');
        $documentId = (string) $document['id'];

        $presented = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson("/api/v1/formal-training-documents/{$documentId}/delivery-events", [
                'event_type' => 'electronic_presented',
                'reason' => 'udostępniono elektroniczny rekord',
            ])
            ->assertCreated();

        $this->assertSame('electronic_presented', $presented->json('event_type'));
        $this->assertNull($presented->json('optional_asset_id'));

        foreach (['printed', 'signed_scan_attached'] as $eventType) {
            $payload = ['event_type' => $eventType];
            if ($eventType === 'signed_scan_attached') {
                $payload['optional_asset_id'] = $this->readyAsset($actor, 'formal_training_signed_scan');
            }

            $this->withSession(['auth_session_id' => $actor['session_id']])
                ->withHeader('Idempotency-Key', (string) Str::uuid7())
                ->postJson("/api/v1/formal-training-documents/{$documentId}/delivery-events", $payload)
                ->assertStatus(422);
        }

        $this->assertSame(
            1,
            DB::table('formal_training_document_events')
                ->where('formal_training_document_id', $documentId)
                ->where('event_type', 'electronic_presented')
                ->count(),
        );
        $this->assertSame(
            0,
            DB::table('formal_training_document_events')
                ->where('formal_training_document_id', $documentId)
                ->whereIn('event_type', ['printed', 'signed_scan_attached'])
                ->count(),
        );
    }

    public function test_cross_tenant_document_routes_fail_closed(): void
    {
        $owner = $this->formalActor();
        $other = $this->formalActor();
        $course = $this->courseFixture($owner);

        $preview = $this->preview($owner, $course['id'], 'training_record_card');
        $document = $this->approveFromPreview($owner, $course['id'], $preview, '"v1"');

        $this->withSession(['auth_session_id' => $other['session_id']])
            ->getJson("/api/v1/course-enrollments/{$course['id']}/formal-documents/preview?document_type=training_record_card")
            ->assertNotFound();

        $this->withSession(['auth_session_id' => $other['session_id']])
            ->get("/api/v1/formal-training-documents/{$document['id']}/file")
            ->assertNotFound();

        $this->withSession(['auth_session_id' => $other['session_id']])
            ->getJson("/api/v1/course-enrollments/{$course['id']}/formal-documents/freshness")
            ->assertNotFound();

        $this->withSession(['auth_session_id' => $other['session_id']])
            ->getJson("/api/v1/formal-training-documents/{$document['id']}/events")
            ->assertNotFound();

        $this->withSession(['auth_session_id' => $other['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson("/api/v1/formal-training-documents/{$document['id']}/delivery-events", [
                'event_type' => 'printed',
            ])
            ->assertNotFound();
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
     */
    private function readyAsset(array $actor, string $purpose): string
    {
        $assetId = (string) Str::uuid7();
        $bytes = 'synthetic signed scan '.$assetId;

        DB::table('file_assets')->insert([
            'id' => $assetId,
            'organization_id' => $actor['organization_id'],
            'storage_disk' => 'local',
            'storage_key' => 'test-assets/'.$assetId,
            'original_filename' => 'scan.pdf',
            'mime_type_declared' => 'application/pdf',
            'mime_type_detected' => 'application/pdf',
            'size_bytes' => strlen($bytes),
            'sha256' => hash('sha256', $bytes),
            'purpose' => $purpose,
            'status' => 'ready',
            'created_by_user_id' => $actor['user_id'],
            'created_at' => now(),
            'ready_at' => now(),
            'deleted_at' => null,
        ]);

        Storage::disk('local')->put('test-assets/'.$assetId, $bytes);

        return $assetId;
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

    private function applyFinalFormalDocumentSchema(bool $seedTemplates = true): void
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
        if ($seedTemplates) {
            app(FormalTrainingDocumentTemplateSeeder::class)->run();
        }
    }

    private function resetPhaseRegistrations(): void
    {
        DB::table('migrations')->whereIn('migration', self::STAGE5_PHASE_MIGRATIONS)->delete();
    }

    private function dropFormalDocumentFinalArtifacts(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS formal_training_document_events_append_only_guard ON formal_training_document_events');
        DB::statement('DROP TRIGGER IF EXISTS formal_training_document_events_asset_ready_guard ON formal_training_document_events');
        DB::statement('DROP TRIGGER IF EXISTS formal_training_documents_immutable_guard ON formal_training_documents');
        DB::statement('DROP TRIGGER IF EXISTS formal_training_document_templates_used_immutable_guard ON formal_training_document_templates');
        DB::statement('DROP TRIGGER IF EXISTS course_enrollments_document_mode_after_start_guard ON course_enrollments');

        DB::statement('ALTER TABLE formal_training_document_events DROP CONSTRAINT IF EXISTS formal_training_document_events_optional_asset_same_tenant_fk');
        DB::statement('ALTER TABLE formal_training_document_events DROP CONSTRAINT IF EXISTS formal_training_document_events_document_same_tenant_fk');
        DB::statement('ALTER TABLE formal_training_documents DROP CONSTRAINT IF EXISTS formal_training_documents_template_snapshot_fk');
        DB::statement('ALTER TABLE formal_training_documents DROP CONSTRAINT IF EXISTS formal_training_documents_asset_same_tenant_fk');
        DB::statement('ALTER TABLE formal_training_documents DROP CONSTRAINT IF EXISTS formal_training_documents_course_same_tenant_fk');
        DB::statement('ALTER TABLE formal_training_document_templates DROP CONSTRAINT IF EXISTS formal_training_document_templates_effective_nonoverlap');
        DB::statement('ALTER TABLE course_enrollments DROP CONSTRAINT IF EXISTS course_enrollments_document_mode_complete_check');

        DB::statement('DROP INDEX IF EXISTS s5doc_formal_training_document_templates_snapshot_uidx');
        DB::statement('DROP INDEX IF EXISTS s5doc_formal_training_documents_org_id_uidx');
        DB::statement('DROP INDEX IF EXISTS s5doc_file_assets_org_id_uidx');
        DB::statement('DROP INDEX IF EXISTS s5doc_course_enrollments_org_id_uidx');

        DB::statement('DROP FUNCTION IF EXISTS s5doc_guard_formal_training_document_event_append_only()');
        DB::statement('DROP FUNCTION IF EXISTS s5doc_guard_formal_training_document_event_asset_ready()');
        DB::statement('DROP FUNCTION IF EXISTS s5doc_guard_formal_training_document_immutable()');
        DB::statement('DROP FUNCTION IF EXISTS s5doc_guard_used_template_immutable()');
        DB::statement('DROP FUNCTION IF EXISTS s5doc_guard_course_document_mode_after_start()');

        DB::statement(<<<'SQL'
ALTER TABLE course_enrollments
    ALTER COLUMN document_mode DROP NOT NULL,
    ALTER COLUMN document_mode_selected_at DROP NOT NULL
SQL);
    }
}
