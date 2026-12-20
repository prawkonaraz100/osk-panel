<?php

namespace Tests\Support;

use App\Modules\FormalDocuments\FormalTrainingDocumentService;
use App\Modules\InternalExams\InternalExamService;
use App\Modules\StudentFinance\StudentFinanceService;
use App\Modules\StudentsCourses\CourseEnrollmentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CrmAcceptanceDataset
{
    /**
     * Build a deterministic-shape, synthetic-only two-tenant CRM acceptance pack.
     *
     * @return array<string,array<string,mixed>>
     */
    public function build(): array
    {
        $this->seedExamAuthority();

        return [
            'north' => $this->buildOrganization('Północ'),
            'south' => $this->buildOrganization('Południe'),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function buildOrganization(string $label): array
    {
        $actor = FoundationSchema::actor();

        foreach ([
            'students.view',
            'students.create',
            'courses.view',
            'courses.create',
            'courses.cancel',
            'courses.restore',
            'courses.stage.change',
            'training_sessions.view',
            'student_finance.view',
            'student_finance.create_charge',
            'student_finance.record_payment',
            'exams.view',
            'exams.generate',
            'formal_documents.view',
            'formal_documents.approve',
        ] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }

        $office = FoundationSchema::member($actor['organization_id']);
        foreach (['students.view', 'courses.view', 'training_sessions.view', 'exams.view', 'formal_documents.view'] as $permission) {
            FoundationSchema::grant($office, $permission, ['organization']);
        }

        $instructor = FoundationSchema::member($actor['organization_id']);
        foreach (['students.view', 'training_sessions.view', 'calendar.view'] as $permission) {
            FoundationSchema::grant($instructor, $permission, ['organization']);
        }

        $accounting = FoundationSchema::member($actor['organization_id']);
        foreach (['students.view', 'student_finance.view'] as $permission) {
            FoundationSchema::grant($accounting, $permission, ['organization']);
        }

        $active = $this->courseFixture($actor, $label.'-aktywny');
        $cancelled = $this->courseFixture($actor, $label.'-anulowany');
        app(CourseEnrollmentService::class)->cancel(
            $actor['session_id'],
            $cancelled['course_id'],
            'Syntetyczny scenariusz A41',
            (string) Str::uuid7(),
            '"v1"',
        );

        $charge = app(StudentFinanceService::class)->createCharge(
            $actor['session_id'],
            $active['student_id'],
            [
                'title' => 'Syntetyczna rata '.$label,
                'amount' => ['amount_minor' => 50000, 'currency' => 'PLN'],
                'due_at' => now()->subDay()->toDateString(),
                'course_enrollment_id' => $active['course_id'],
            ],
            (string) Str::uuid7(),
        );
        $payment = app(StudentFinanceService::class)->recordPayment(
            $actor['session_id'],
            $active['student_id'],
            [
                'charge_id' => $charge['id'],
                'amount' => ['amount_minor' => 15000, 'currency' => 'PLN'],
                'paid_at' => now()->toIso8601String(),
            ],
            (string) Str::uuid7(),
        );

        $this->grantExamInventory($actor);
        $attempt = app(InternalExamService::class)->createAttempt(
            $actor['session_id'],
            $active['course_id'],
            'theory',
            'pl',
            (string) Str::uuid7(),
        );

        $preview = app(FormalTrainingDocumentService::class)->preview(
            $actor['session_id'],
            $active['course_id'],
            'training_record_card',
        );
        /** @var array<string,mixed> $template */
        $template = $preview['template'];
        $document = app(FormalTrainingDocumentService::class)->approve(
            $actor['session_id'],
            $active['course_id'],
            [
                'document_type' => $preview['document_type'],
                'requirements_revision' => $preview['requirements_revision'],
                'evidence_bundle_hash' => $preview['evidence_bundle_hash'],
                'template_id' => $template['id'],
                'template_version' => $template['template_version'],
                'renderer_version' => $template['renderer_version'],
                'template_content_hash' => $template['template_content_hash'],
            ],
            (string) Str::uuid7(),
            '"v1"',
        );

        return [
            'actor' => $actor,
            'memberships' => [
                'owner' => $actor['membership_id'],
                'office' => $office,
                'instructor' => $instructor,
                'accounting' => $accounting,
            ],
            'students' => [
                'active' => $active['student_id'],
                'cancelled' => $cancelled['student_id'],
            ],
            'courses' => [
                'active' => $active['course_id'],
                'cancelled' => $cancelled['course_id'],
            ],
            'charge' => $charge['id'],
            'payment' => $payment['id'],
            'attempt' => $attempt['id'],
            'document' => $document['id'],
        ];
    }

    /**
     * @param  array{organization_id:string,user_id:string,membership_id:string,session_id:string}  $actor
     * @return array{student_id:string,course_id:string}
     */
    private function courseFixture(array $actor, string $label): array
    {
        $now = now();
        $studentId = (string) Str::uuid7();
        DB::table('students')->insert([
            'id' => $studentId,
            'organization_id' => $actor['organization_id'],
            'first_name' => 'Syntetyczna',
            'last_name' => $label,
            'birth_date' => '1990-05-17',
            'no_pesel_declared' => true,
            'version' => 1,
            'created_at' => $now->copy()->subMonth(),
            'updated_at' => $now->copy()->subMonth(),
        ]);

        $instructorId = (string) Str::uuid7();
        DB::table('staff_profiles')->insert([
            'id' => $instructorId,
            'organization_id' => $actor['organization_id'],
            'first_name' => 'Instruktor',
            'last_name' => $label,
            'email_normalized' => strtolower($instructorId).'@example.test',
            'authorization_number' => 'SYNTH-'.strtoupper(substr(str_replace('-', '', $instructorId), 0, 12)),
            'created_at' => $now->copy()->subMonth(),
            'updated_at' => $now->copy()->subMonth(),
        ]);

        $categoryId = (string) DB::table('driving_categories')->where('code', 'B')->value('id');
        $courseId = (string) Str::uuid7();
        DB::table('course_enrollments')->insert([
            'id' => $courseId,
            'organization_id' => $actor['organization_id'],
            'student_id' => $studentId,
            'training_type' => 'basic',
            'driving_category_id' => $categoryId,
            'started_at' => $now->copy()->subDays(10),
            'lead_instructor_id' => $instructorId,
            'training_stage' => 'theory',
            'version' => 1,
            'requirements_revision' => 1,
            'document_mode' => 'paper',
            'document_mode_selected_at' => $now->copy()->subDays(11),
            'document_mode_selected_by_user_id' => $actor['user_id'],
            'created_at' => $now->copy()->subDays(12),
            'updated_at' => $now->copy()->subDays(10),
        ]);

        DB::table('training_requirement_profiles')->insert([
            'id' => (string) Str::uuid7(),
            'organization_id' => $actor['organization_id'],
            'course_enrollment_id' => $courseId,
            'requirements_revision' => 1,
            'course_version_after' => 1,
            'rule_set_version' => 'a41-synthetic-v1',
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
            'calculated_at' => $now->copy()->subDays(10),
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
            'reason' => 'A41 synthetic training evidence',
            'actor_user_id' => $actor['user_id'],
            'created_at' => $now->copy()->subDays(5),
        ]);

        return ['student_id' => $studentId, 'course_id' => $courseId];
    }

    /**
     * @param  array{organization_id:string,user_id:string,membership_id:string,session_id:string}  $actor
     */
    private function grantExamInventory(array $actor): void
    {
        $inventoryId = (string) Str::uuid7();
        $now = now()->subMinute();
        DB::table('internal_exam_inventory_entries')->insert([
            'id' => $inventoryId,
            'organization_id' => $actor['organization_id'],
            'source_type' => 'free',
            'source_order_item_id' => null,
            'source_adjustment_id' => null,
            'current_state' => 'available',
            'created_at' => $now,
        ]);
        DB::table('internal_exam_inventory_ledger_entries')->insert([
            'id' => (string) Str::uuid7(),
            'organization_id' => $actor['organization_id'],
            'internal_exam_inventory_entry_id' => $inventoryId,
            'internal_exam_reservation_id' => null,
            'internal_exam_attempt_id' => null,
            'internal_exam_inventory_adjustment_id' => null,
            'event_sequence' => 1,
            'event_type' => 'unit_granted',
            'available_delta' => 1,
            'actor_user_id' => null,
            'reason' => null,
            'occurred_at' => $now,
            'created_at' => $now,
        ]);
    }

    private function seedExamAuthority(): void
    {
        $categoryId = (string) DB::table('driving_categories')->where('code', 'B')->value('id');
        $capabilityId = (string) Str::uuid7();
        $definitionId = (string) Str::uuid7();
        $now = now()->subMinute();
        DB::table('internal_exam_capabilities')->insert([
            'id' => $capabilityId,
            'driving_category_id' => $categoryId,
            'exam_part' => 'theory',
            'language_code' => 'pl',
            'enabled_at' => $now,
            'disabled_at' => null,
            'source_reference' => 'a41-synthetic-fixture',
            'created_at' => $now,
        ]);

        $composition = [
            'questions' => [
                [
                    'group' => 'basic',
                    'source_question_identifier' => 'a41-q1',
                    'source_question_revision_identifier' => 'v1',
                    'question_snapshot_schema_version' => 1,
                    'question_snapshot' => [
                        'text' => 'A41 synthetic question',
                        'answer_type' => 'single',
                        'ordered_answer_options' => ['A', 'B'],
                        'correct_answer' => 'A',
                        'category_context' => 'B',
                    ],
                    'max_points' => 3,
                ],
            ],
        ];
        $scoring = [
            'question_scoring' => 'all_or_nothing',
            'pass_rule' => 'minimum_score',
            'pass_threshold' => 3,
        ];
        DB::table('internal_exam_definitions')->insert([
            'id' => $definitionId,
            'driving_category_id' => $categoryId,
            'exam_part' => 'theory',
            'language_code' => 'pl',
            'engine_kind' => 'question_test',
            'definition_version' => 'a41-synthetic-v1',
            'definition_schema_version' => 1,
            'composition_snapshot' => json_encode($composition, JSON_THROW_ON_ERROR),
            'scoring_policy_snapshot' => json_encode($scoring, JSON_THROW_ON_ERROR),
            'definition_content_hash' => hash('sha256', json_encode([$composition, $scoring], JSON_THROW_ON_ERROR)),
            'published_at' => $now,
            'retired_at' => null,
            'created_at' => $now,
        ]);
    }
}
