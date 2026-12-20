<?php

namespace Tests\Feature;

use App\Modules\FormalDocuments\FormalTrainingDocumentService;
use App\Modules\InternalExams\InternalExamService;
use App\Modules\ResourcesCore\ResourceDomainException;
use App\Modules\StudentFinance\StudentFinanceService;
use App\Modules\StudentsCourses\CourseEnrollmentService;
use App\Support\Migrations\Stage5FormalDocumentsMigrationPlan;
use Database\Seeders\FormalTrainingDocumentTemplateSeeder;
use Database\Seeders\ResourceReferenceCatalogSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Console\Command\Command;
use Tests\Support\CrmAcceptanceDataset;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class CrmAcceptanceDatasetTest extends TestCase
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
        Mail::fake();
        config([
            'formal_documents.document_storage_disk' => 'local',
            'internal_exams.station_heartbeat_fresh_seconds' => 120,
            'internal_exams.execution_token_ttl_minutes' => 60,
            'internal_exams.result_token_ttl_minutes' => 1440,
            'internal_exams.remote_access_ttl_minutes' => 120,
            'internal_exams.remote_public_base_url' => 'https://learn.example.test/internal-exam',
            'internal_exams.token_verifier_key_v1' => str_repeat('t', 32),
            'internal_exams.station_verifier_key_v1' => str_repeat('s', 32),
        ]);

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

    public function test_two_osk_acceptance_pack_is_tenant_isolated_and_recreatable_after_cleanup(): void
    {
        DB::beginTransaction();
        try {
            $first = app(CrmAcceptanceDataset::class)->build();
            $firstCounts = $this->assertCompletePack($first);
            $this->assertTenantIsolation($first);

            $this->assertSame(0, DB::table('notifications')->count());
            $this->assertSame(
                0,
                DB::table('outbox_messages')
                    ->whereRaw("event_type ILIKE '%email%' OR event_type ILIKE '%sms%' OR event_type ILIKE '%push%'")
                    ->count(),
            );
        } finally {
            DB::rollBack();
        }

        $this->assertSame(0, DB::table('organizations')->count());
        $this->assertSame(0, DB::table('students')->count());
        $this->assertSame(0, DB::table('course_enrollments')->count());
        $this->assertSame(0, DB::table('student_charges')->count());
        $this->assertSame(0, DB::table('internal_exam_attempts')->count());
        $this->assertSame(0, DB::table('formal_training_documents')->count());

        Storage::fake('local');
        DB::beginTransaction();
        try {
            $second = app(CrmAcceptanceDataset::class)->build();
            $secondCounts = $this->assertCompletePack($second);
            $this->assertTenantIsolation($second);
            $this->assertSame($firstCounts, $secondCounts);
        } finally {
            DB::rollBack();
        }

        $this->assertSame(0, DB::table('organizations')->count());
        $this->assertSame(0, DB::table('students')->count());
        $this->assertSame(0, DB::table('course_enrollments')->count());
        Mail::assertNothingSent();
    }

    /**
     * @param array<string,array<string,mixed>> $pack
     * @return array<string,array<string,int>>
     */
    private function assertCompletePack(array $pack): array
    {
        $this->assertCount(2, $pack);
        $this->assertSame(2, DB::table('organizations')->count());

        $counts = [];
        foreach ($pack as $name => $scenario) {
            $organizationId = $scenario['actor']['organization_id'];
            $counts[$name] = [
                'memberships' => DB::table('organization_memberships')->where('organization_id', $organizationId)->count(),
                'students' => DB::table('students')->where('organization_id', $organizationId)->count(),
                'courses' => DB::table('course_enrollments')->where('organization_id', $organizationId)->count(),
                'active_courses' => DB::table('course_enrollments')->where('organization_id', $organizationId)->whereNull('cancelled_at')->whereNull('interrupted_at')->count(),
                'cancelled_courses' => DB::table('course_enrollments')->where('organization_id', $organizationId)->whereNotNull('cancelled_at')->count(),
                'charges' => DB::table('student_charges')->where('organization_id', $organizationId)->count(),
                'payments' => DB::table('student_payments')->where('organization_id', $organizationId)->count(),
                'attempts' => DB::table('internal_exam_attempts')->where('organization_id', $organizationId)->count(),
                'documents' => DB::table('formal_training_documents')->where('organization_id', $organizationId)->count(),
                'assets' => DB::table('file_assets')->where('organization_id', $organizationId)->count(),
            ];

            $this->assertSame([
                'memberships' => 4,
                'students' => 2,
                'courses' => 2,
                'active_courses' => 1,
                'cancelled_courses' => 1,
                'charges' => 1,
                'payments' => 1,
                'attempts' => 1,
                'documents' => 1,
                'assets' => 1,
            ], $counts[$name]);

            $this->assertSame(1, DB::table('membership_permissions')
                ->where('membership_id', $scenario['memberships']['office'])
                ->where('permission_code', 'exams.view')
                ->where('granted', true)
                ->count());
            $this->assertSame(1, DB::table('membership_permissions')
                ->where('membership_id', $scenario['memberships']['instructor'])
                ->where('permission_code', 'calendar.view')
                ->where('granted', true)
                ->count());
            $this->assertSame(1, DB::table('membership_permissions')
                ->where('membership_id', $scenario['memberships']['accounting'])
                ->where('permission_code', 'student_finance.view')
                ->where('granted', true)
                ->count());

            $charge = DB::table('student_charges')->where('id', $scenario['charge'])->firstOrFail();
            $this->assertSame(50000, (int) $charge->amount_minor);
            $payment = DB::table('student_payments')->where('id', $scenario['payment'])->firstOrFail();
            $this->assertSame(15000, (int) $payment->amount_minor);
            $this->assertSame('created', DB::table('internal_exam_attempts')->where('id', $scenario['attempt'])->value('status'));
            $this->assertSame('training_record_card', DB::table('formal_training_documents')->where('id', $scenario['document'])->value('document_type'));
        }

        $this->assertNotSame(
            $pack['north']['actor']['organization_id'],
            $pack['south']['actor']['organization_id'],
        );

        return $counts;
    }

    /**
     * @param array<string,array<string,mixed>> $pack
     */
    private function assertTenantIsolation(array $pack): void
    {
        $north = $pack['north'];
        $south = $pack['south'];

        $courseException = $this->captureDomainException(
            fn () => app(CourseEnrollmentService::class)->get(
                $south['actor']['session_id'],
                $north['courses']['active'],
            ),
        );
        $this->assertSame('RESOURCE_NOT_FOUND', $courseException->machineCode);

        $financeException = $this->captureDomainException(
            fn () => app(StudentFinanceService::class)->summary(
                $south['actor']['session_id'],
                $north['students']['active'],
            ),
        );
        $this->assertSame('RESOURCE_NOT_FOUND', $financeException->machineCode);

        $documentException = $this->captureDomainException(
            fn () => app(FormalTrainingDocumentService::class)->list(
                $south['actor']['session_id'],
                $north['courses']['active'],
            ),
        );
        $this->assertSame('RESOURCE_NOT_FOUND', $documentException->machineCode);
    }

    /** @param callable():mixed $callback */
    private function captureDomainException(callable $callback): ResourceDomainException
    {
        try {
            $callback();
        } catch (ResourceDomainException $exception) {
            return $exception;
        }

        $this->fail('Expected tenant-scoped ResourceDomainException.');
    }

    private function applyFinalFormalDocumentSchema(): void
    {
        foreach (['preflight', 'backfill', 'validate', 'contract'] as $phase) {
            $plan = app(Stage5FormalDocumentsMigrationPlan::class);
            $plan->validate();
            $exit = Artisan::call('migration:stage5:formal-docs:controlled', [
                '--plan' => $plan->identity(),
                '--execution' => $plan->executionIdentity(),
                '--phase' => $phase,
                '--force' => true,
            ]);
            $this->assertSame(Command::SUCCESS, $exit, Artisan::output());
        }

        app(ResourceReferenceCatalogSeeder::class)->run();
        app(FormalTrainingDocumentTemplateSeeder::class)->run();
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
