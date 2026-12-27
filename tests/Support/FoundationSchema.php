<?php

namespace Tests\Support;

use App\Support\Migrations\ControlledMigrationContext;
use App\Support\Migrations\MigrationPlan;
use App\Support\Migrations\Stage5CalendarWorktimeMigrationPlan;
use App\Support\Migrations\Stage5CommerceOrderSequenceMigrationPlan;
use App\Support\Migrations\Stage5CrmCommunicationTemplatesMigrationPlan;
use App\Support\Migrations\Stage5CrmRecordNotesMigrationPlan;
use App\Support\Migrations\Stage5FormalDocumentsMigrationPlan;
use App\Support\Migrations\Stage5GroupTheoryAttendanceMigrationPlan;
use App\Support\Migrations\Stage5PublicInquiriesMigrationPlan;
use App\Support\Migrations\Stage5SalesCrmAccessMigrationPlan;
use App\Support\Migrations\Stage5SalesCrmContactsMigrationPlan;
use App\Support\Migrations\Stage5SalesCrmLeadsMigrationPlan;
use App\Support\Migrations\Stage5SalesCrmPrivacyMigrationPlan;
use App\Support\Migrations\Stage5SalesCrmSegmentsMigrationPlan;
use App\Support\Migrations\Stage5SocialIdentityMigrationPlan;
use App\Support\Migrations\Stage5StudentProgressMigrationPlan;
use Database\Seeders\FoundationReferenceCatalogSeeder;
use Database\Seeders\ResourceReferenceCatalogSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;

final class FoundationSchema
{
    /** @var list<string> */
    private const TABLES = [
        'recurring_driving_lesson_series_events',
        'recurring_driving_lesson_series_occurrences',
        'recurring_driving_lesson_series',
        'sales_office_bulk_action_results',
        'sales_office_bulk_action_batches',
        'sales_office_bulk_action_previews',
        'sales_crm_segment_action_batches',
        'sales_crm_segment_members',
        'sales_lead_tag_assignments',
        'sales_lead_tags',
        'sales_crm_segments',
        'public_inquiry_events',
        'public_inquiries',
        'public_inquiry_access',
        'crm_record_attachment_events',
        'crm_record_note_events',
        'crm_record_attachments',
        'crm_record_notes',
        'work_time_entries',
        'calendar_waitlist_settings',
        'calendar_waitlist_events',
        'calendar_waitlist_entries',
        'sales_lead_contacts',
        'sales_lead_contact_consents',
        'sales_lead_lifecycle_events',
        'sales_lead_task_history',
        'sales_lead_tasks',
        'sales_leads',
        'data_retention_execution_runs',
        'event_projection_migration_cases',
        'terms_acceptances',
        'account_closure_requests',
        'auth_social_accounts',
        'legal_documents',
        'notifications',
        'organization_activity_events',
        'activity_projection_policy_currents',
        'activity_projection_policy_revisions',
        'service_activations',
        'service_entitlements',
        'order_fulfillments',
        'order_payment_settlements',
        'payment_events',
        'payments',
        'organization_commerce_order_sequences',
        'order_items',
        'orders',
        'commerce_catalog_items',
        'formal_training_document_events',
        'formal_training_documents',
        'formal_training_document_templates',
        'internal_exam_documents',
        'internal_exam_results',
        'internal_exam_attempt_questions',
        'internal_exam_station_sessions',
        'internal_exam_access_tokens',
        'internal_exam_access_lifecycle_events',
        'internal_exam_accesses',
        'internal_exam_reservations',
        'internal_exam_attempt_lifecycle_events',
        'internal_exam_attempts',
        'internal_exam_inventory_ledger_entries',
        'internal_exam_inventory_adjustments',
        'internal_exam_inventory_entries',
        'internal_exam_document_templates',
        'internal_exam_definitions',
        'exam_station_credentials',
        'exam_stations',
        'internal_exam_capabilities',
        'license_activations',
        'license_assignments',
        'license_inventory_entries',
        'license_product_language_capabilities',
        'license_products',
        'student_access_handoffs',
        'student_access_export_batches',
        'student_learning_accounts',
        'user_password_management',
        'languages',
        'training_session_calendar_details',
        'calendar_resource_claims',
        'availability_slot_lifecycle_events',
        'availability_slots',
        'calendar_event_lifecycle_events',
        'calendar_events',
        'group_training_attendance_events',
        'training_hour_ledger_entries',
        'group_training_session_participants',
        'group_training_sessions',
        'training_session_attendance',
        'training_sessions',
        'course_cost_charge_origins',
        'student_payments',
        'student_charges',
        'pkk_profiles',
        'recognized_external_training',
        'course_exemption_decisions',
        'training_requirement_profiles',
        'course_requirement_override_decisions',
        'course_requirement_context_held_categories',
        'course_requirement_contexts',
        'training_requirement_rule_sets',
        'course_enrollment_lifecycle_events',
        'organization_expenses',
        'course_enrollments',
        'students',
        'vehicle_location_assignments',
        'vehicle_category_assignments',
        'vehicle_documents',
        'staff_documents',
        'staff_membership_links',
        'staff_location_assignments',
        'staff_category_assignments',
        'staff_type_assignments',
        'staff_profiles',
        'vehicles',
        'locations',
        'idempotency_records',
        'file_assets',
        'staff_types',
        'location_types',
        'driving_categories',
        'outbox_messages',
        'domain_events',
        'audit_logs',
        'audit_action_policy_currents',
        'audit_action_policy_revisions',
        'auth_sessions',
        'membership_permission_scopes',
        'permission_scope_options',
        'membership_permissions',
        'organization_memberships',
        'auth_login_identifiers',
        'organization_contact_addresses',
        'organization_settings',
        'organization_feature_access',
        'data_scopes',
        'permissions',
        'users',
        'organizations',
    ];

    public static function ensureMigrated(): void
    {
        $plan = app(MigrationPlan::class);
        $plan->validate();

        if (! DB::getSchemaBuilder()->hasTable('internal_exam_documents')
            || ! DB::getSchemaBuilder()->hasTable('notifications')
            || ! DB::getSchemaBuilder()->hasTable('legal_documents')
            || ! DB::getSchemaBuilder()->hasTable('auth_social_accounts')
            || ! DB::getSchemaBuilder()->hasTable('account_closure_requests')
            || ! DB::getSchemaBuilder()->hasTable('terms_acceptances')
            || ! DB::getSchemaBuilder()->hasTable('event_projection_migration_cases')
            || ! DB::getSchemaBuilder()->hasTable('data_retention_execution_runs')) {
            $exit = Artisan::call('migration:controlled', [
                '--plan' => $plan->identity(),
                '--execution' => $plan->executionIdentity(),
                '--phase' => 'expand',
                '--force' => true,
            ]);
            if ($exit !== 0) {
                throw new LogicException('Controlled migration failed: '.Artisan::output());
            }
        }

        $formalDocumentsPlan = app(Stage5FormalDocumentsMigrationPlan::class);
        $formalDocumentsPlan->validate();

        $formalDocumentsExpandIncomplete = ! DB::getSchemaBuilder()->hasTable('formal_training_document_templates')
            || ! DB::getSchemaBuilder()->hasTable('formal_training_documents')
            || ! DB::getSchemaBuilder()->hasTable('formal_training_document_events')
            || ! DB::getSchemaBuilder()->hasColumns('course_enrollments', [
                'document_mode',
                'document_mode_selected_at',
                'document_mode_selected_by_user_id',
            ]);

        if ($formalDocumentsExpandIncomplete) {
            $exit = Artisan::call('migration:stage5:formal-docs:controlled', [
                '--plan' => $formalDocumentsPlan->identity(),
                '--execution' => $formalDocumentsPlan->executionIdentity(),
                '--phase' => 'expand',
                '--force' => true,
            ]);
            if ($exit !== 0) {
                throw new LogicException('Stage-5 formal-documents controlled migration failed: '.Artisan::output());
            }
        }

        $socialIdentityPlan = app(Stage5SocialIdentityMigrationPlan::class);
        $socialIdentityPlan->validate();

        $appliedMigrations = Schema::hasTable('migrations')
            ? DB::table('migrations')->pluck('migration')->all()
            : [];

        foreach (['preflight', 'write_fence', 'validate'] as $phase) {
            $steps = $socialIdentityPlan->phaseSteps($phase);
            $missing = array_filter(
                $steps,
                static fn (array $step): bool => ! in_array($step['migration_name'], $appliedMigrations, true),
            );

            if ($missing === []) {
                continue;
            }

            $exit = Artisan::call('migration:stage5:social-identity:controlled', [
                '--plan' => $socialIdentityPlan->identity(),
                '--execution' => $socialIdentityPlan->executionIdentity(),
                '--phase' => $phase,
                '--force' => true,
            ]);
            if ($exit !== 0) {
                throw new LogicException('Stage-5 social-identity controlled migration failed: '.Artisan::output());
            }

            $appliedMigrations = DB::table('migrations')->pluck('migration')->all();
        }

        $commerceOrderSequencePlan = app(Stage5CommerceOrderSequenceMigrationPlan::class);
        $commerceOrderSequencePlan->validate();

        $appliedMigrations = Schema::hasTable('migrations')
            ? DB::table('migrations')->pluck('migration')->all()
            : [];

        foreach (['preflight', 'expand', 'backfill', 'validate'] as $phase) {
            $steps = $commerceOrderSequencePlan->phaseSteps($phase);
            $missing = array_filter(
                $steps,
                static fn (array $step): bool => ! in_array($step['migration_name'], $appliedMigrations, true),
            );

            if ($missing === []) {
                continue;
            }

            $exit = Artisan::call('migration:stage5:commerce-order-sequence:controlled', [
                '--plan' => $commerceOrderSequencePlan->identity(),
                '--execution' => $commerceOrderSequencePlan->executionIdentity(),
                '--phase' => $phase,
                '--force' => true,
            ]);
            if ($exit !== 0) {
                throw new LogicException('Stage-5 commerce order-sequence controlled migration failed: '.Artisan::output());
            }

            $appliedMigrations = DB::table('migrations')->pluck('migration')->all();
        }

        CalendarWaitlistSchema::ensureMigrated();

        // Focused feature suites may build actors without calling reset().
        // The reference seeder is idempotent: immutable audit revisions are
        // insert-only while current policy pointers are safely reconciled.
        app(FoundationReferenceCatalogSeeder::class)->run();
        app(ResourceReferenceCatalogSeeder::class)->run();
        self::ensureSalesCrmAccessMigrated();
        self::ensureOfficeBulkActionTablesMigrated();
    }

    private static function ensureOfficeBulkActionTablesMigrated(): void
    {
        self::ensureSalesCrmSegmentsMigrated();

        foreach ([
            'sales_office_bulk_action_previews',
            'sales_office_bulk_action_batches',
            'sales_office_bulk_action_results',
        ] as $table) {
            if (! Schema::hasTable($table)) {
                throw new LogicException("Stage-5 CRM office bulk-actions migration did not create {$table}.");
            }
        }
        foreach (['idempotency_key', 'request_hash', 'conflict_count', 'denied_count'] as $column) {
            if (! Schema::hasColumn('sales_office_bulk_action_batches', $column)) {
                throw new LogicException("Stage-5 CRM office bulk-actions migration did not create {$column}.");
            }
        }
    }

    public static function ensureGroupTheoryMigrated(): void
    {
        $plan = app(Stage5GroupTheoryAttendanceMigrationPlan::class);
        $plan->validate();

        $appliedMigrations = Schema::hasTable('migrations')
            ? DB::table('migrations')->pluck('migration')->all()
            : [];

        foreach (['preflight', 'expand', 'validate'] as $phase) {
            $steps = $plan->phaseSteps($phase);
            $missing = array_filter(
                $steps,
                static fn (array $step): bool => ! in_array($step['migration_name'], $appliedMigrations, true),
            );

            if ($missing === []) {
                continue;
            }

            $exit = Artisan::call('migration:stage5:group-theory-attendance:controlled', [
                '--plan' => $plan->identity(),
                '--execution' => $plan->executionIdentity(),
                '--phase' => $phase,
                '--force' => true,
            ]);
            if ($exit !== 0) {
                throw new LogicException('Stage-5 group-theory attendance controlled migration failed: '.Artisan::output());
            }

            $appliedMigrations = DB::table('migrations')->pluck('migration')->all();
        }
    }

    public static function ensureCalendarWorktimeMigrated(): void
    {
        $plan = app(Stage5CalendarWorktimeMigrationPlan::class);
        $plan->validate();

        $appliedMigrations = Schema::hasTable('migrations')
            ? DB::table('migrations')->pluck('migration')->all()
            : [];

        foreach (['preflight', 'expand', 'validate'] as $phase) {
            $steps = $plan->phaseSteps($phase);
            $missing = array_filter(
                $steps,
                static fn (array $step): bool => ! in_array($step['migration_name'], $appliedMigrations, true),
            );

            if ($missing === []) {
                continue;
            }

            $exit = Artisan::call('migration:stage5:calendar-worktime:controlled', [
                '--plan' => $plan->identity(),
                '--execution' => $plan->executionIdentity(),
                '--phase' => $phase,
                '--force' => true,
            ]);
            if ($exit !== 0) {
                throw new LogicException('Stage-5 calendar worktime controlled migration failed: '.Artisan::output());
            }

            $appliedMigrations = DB::table('migrations')->pluck('migration')->all();
        }
    }

    public static function ensureCalendarRecurringSeriesMigrated(): void
    {
        $plan = app(Stage5CalendarRecurringSeriesMigrationPlan::class);
        $plan->validate();
        $appliedMigrations = Schema::hasTable('migrations') ? DB::table('migrations')->pluck('migration')->all() : [];
        foreach (['preflight', 'expand', 'validate'] as $phase) {
            $missing = array_filter($plan->phaseSteps($phase), static fn (array $step): bool => ! in_array($step['migration_name'], $appliedMigrations, true));
            if ($missing === []) continue;
            $exit = Artisan::call('migration:stage5:calendar-recurring-series:controlled', [
                '--plan' => $plan->identity(), '--execution' => $plan->executionIdentity(), '--phase' => $phase, '--force' => true,
            ]);
            if ($exit !== 0) throw new LogicException('Stage-5 recurring lesson series migration failed: '.Artisan::output());
            $appliedMigrations = DB::table('migrations')->pluck('migration')->all();
        }
    }

    public static function ensureCalendarRecurringSeriesMigrated(): void
    {
        $plan = app(Stage5CalendarRecurringSeriesMigrationPlan::class);
        $plan->validate();
        $appliedMigrations = Schema::hasTable('migrations') ? DB::table('migrations')->pluck('migration')->all() : [];
        foreach (['preflight', 'expand', 'validate'] as $phase) {
            $missing = array_filter($plan->phaseSteps($phase), static fn (array $step): bool => ! in_array($step['migration_name'], $appliedMigrations, true));
            if ($missing === []) continue;
            $exit = Artisan::call('migration:stage5:calendar-recurring-series:controlled', [
                '--plan' => $plan->identity(), '--execution' => $plan->executionIdentity(), '--phase' => $phase, '--force' => true,
            ]);
            if ($exit !== 0) throw new LogicException('Stage-5 recurring lesson series migration failed: '.Artisan::output());
            $appliedMigrations = DB::table('migrations')->pluck('migration')->all();
        }
    }

    public static function ensureStudentProgressMigrated(): void
    {
        self::ensureMigrated();

        $stage4Plan = app(MigrationPlan::class);
        $candidateKeyExists = DB::table('pg_constraint as con')
            ->join('pg_class as cls', 'cls.oid', '=', 'con.conrelid')
            ->join('pg_namespace as ns', 'ns.oid', '=', 'cls.relnamespace')
            ->whereRaw('ns.nspname = current_schema()')
            ->where('cls.relname', 'student_learning_accounts')
            ->where('con.contype', 'u')
            ->where('con.conname', 'student_learning_account_candidate_key_org_id_student')
            ->exists();

        if (! $candidateKeyExists) {
            $trainingCandidateKeyStep = null;
            foreach ($stage4Plan->phaseSteps('write_fence') as $step) {
                if ($step['node_id'] === 'MIG-CK-TRAINING') {
                    $trainingCandidateKeyStep = $step;
                    break;
                }
            }
            if ($trainingCandidateKeyStep === null) {
                throw new LogicException('Stage-4 training candidate-key write-fence is not registered.');
            }

            ControlledMigrationContext::enter(
                'write_fence',
                'MIG-CK-TRAINING',
                $stage4Plan->executionIdentity(),
            );
            try {
                $migration = require base_path($trainingCandidateKeyStep['migration_file']);
                $migration->up();
            } finally {
                ControlledMigrationContext::leave();
            }
        }

        $studentProgressPlan = app(Stage5StudentProgressMigrationPlan::class);
        $studentProgressPlan->validate();
        $appliedMigrations = Schema::hasTable('migrations')
            ? DB::table('migrations')->pluck('migration')->all()
            : [];

        foreach (['preflight', 'expand', 'validate'] as $phase) {
            $steps = $studentProgressPlan->phaseSteps($phase);
            $missing = array_filter(
                $steps,
                static fn (array $step): bool => ! in_array($step['migration_name'], $appliedMigrations, true),
            );
            if ($missing === []) {
                continue;
            }

            $exit = Artisan::call('migration:stage5:student-progress:controlled', [
                '--plan' => $studentProgressPlan->identity(),
                '--execution' => $studentProgressPlan->executionIdentity(),
                '--phase' => $phase,
                '--force' => true,
            ]);
            if ($exit !== 0) {
                throw new LogicException('Stage-5 student progress controlled migration failed: '.Artisan::output());
            }

            $appliedMigrations = DB::table('migrations')->pluck('migration')->all();
        }
    }

    public static function ensureLeadsMigrated(): void
    {
        $plan = app(Stage5SalesCrmLeadsMigrationPlan::class);
        $plan->validate();
        foreach (['preflight', 'expand', 'validate'] as $phase) {
            if (DB::table('migrations')->where('migration', $plan->phaseSteps($phase)[0]['migration_name'])->exists()) {
                continue;
            }
            $exit = Artisan::call('migration:stage5:sales-crm:controlled', [
                '--plan' => $plan->identity(),
                '--execution' => $plan->executionIdentity(),
                '--phase' => $phase,
                '--force' => true,
            ]);
            if ($exit !== 0) {
                throw new LogicException(Artisan::output());
            }
        }
    }

    public static function ensureContactsMigrated(): void
    {
        self::ensureLeadsMigrated();
        $plan = app(Stage5SalesCrmContactsMigrationPlan::class);
        $plan->validate();
        foreach (['preflight', 'expand', 'validate'] as $phase) {
            if (DB::table('migrations')->where('migration', $plan->phaseSteps($phase)[0]['migration_name'])->exists()) {
                continue;
            }
            $exit = Artisan::call('migration:stage5:sales-crm-contacts:controlled', [
                '--plan' => $plan->identity(),
                '--execution' => $plan->executionIdentity(),
                '--phase' => $phase,
                '--force' => true,
            ]);
            if ($exit !== 0) {
                throw new LogicException(Artisan::output());
            }
        }
    }

    public static function ensurePrivacyMigrated(): void
    {
        self::ensureContactsMigrated();
        $plan = app(Stage5SalesCrmPrivacyMigrationPlan::class);
        $plan->validate();
        foreach (['preflight', 'expand', 'validate'] as $phase) {
            if (DB::table('migrations')->where('migration', $plan->phaseSteps($phase)[0]['migration_name'])->exists()) {
                continue;
            }
            $exit = Artisan::call('migration:stage5:sales-crm-privacy:controlled', [
                '--plan' => $plan->identity(),
                '--execution' => $plan->executionIdentity(),
                '--phase' => $phase,
                '--force' => true,
            ]);
            if ($exit !== 0) {
                throw new LogicException(Artisan::output());
            }
        }
    }

    public static function ensureSalesCrmAccessMigrated(): void
    {
        self::ensurePrivacyMigrated();
        $plan = app(Stage5SalesCrmAccessMigrationPlan::class);
        $plan->validate();
        $appliedMigrations = Schema::hasTable('migrations')
            ? DB::table('migrations')->pluck('migration')->all()
            : [];

        foreach (['preflight', 'expand', 'validate'] as $phase) {
            $steps = $plan->phaseSteps($phase);
            $missing = array_filter(
                $steps,
                static fn (array $step): bool => ! in_array($step['migration_name'], $appliedMigrations, true),
            );
            if ($missing === []) {
                continue;
            }

            $exit = Artisan::call('migration:stage5:sales-crm-access:controlled', [
                '--plan' => $plan->identity(),
                '--execution' => $plan->executionIdentity(),
                '--phase' => $phase,
                '--force' => true,
            ]);
            if ($exit !== 0) {
                throw new LogicException('Stage-5 Sales CRM access controlled migration failed: '.Artisan::output());
            }
            $appliedMigrations = DB::table('migrations')->pluck('migration')->all();
        }
    }

    public static function ensureCrmRecordNotesMigrated(): void
    {
        self::ensurePrivacyMigrated();
        $plan = app(Stage5CrmRecordNotesMigrationPlan::class);
        $plan->validate();
        foreach (['preflight', 'expand', 'validate'] as $phase) {
            $steps = $plan->phaseSteps($phase);
            $missing = array_filter($steps, static fn (array $step): bool => ! DB::table('migrations')->where('migration', $step['migration_name'])->exists());
            if ($missing === []) {
                continue;
            }
            $exit = Artisan::call('migration:stage5:crm-record-notes:controlled', [
                '--plan' => $plan->identity(),
                '--execution' => $plan->executionIdentity(),
                '--phase' => $phase,
                '--force' => true,
            ]);
            if ($exit !== 0) {
                throw new LogicException('Stage-5 CRM record notes migration failed: '.Artisan::output());
            }
        }
    }

    public static function ensureCrmCommunicationTemplatesMigrated(): void
    {
        self::ensureCrmRecordNotesMigrated();
        $plan = app(Stage5CrmCommunicationTemplatesMigrationPlan::class);
        $plan->validate();

        foreach (['preflight', 'expand', 'validate'] as $phase) {
            $steps = $plan->phaseSteps($phase);
            $missing = array_filter(
                $steps,
                static fn (array $step): bool => ! DB::table('migrations')->where('migration', $step['migration_name'])->exists(),
            );
            if ($missing === []) {
                continue;
            }

            $exit = Artisan::call('migration:stage5:crm-communication-templates:controlled', [
                '--plan' => $plan->identity(),
                '--execution' => $plan->executionIdentity(),
                '--phase' => $phase,
                '--force' => true,
            ]);
            if ($exit !== 0) {
                throw new LogicException('Stage-5 CRM communication templates migration failed: '.Artisan::output());
            }
        }
    }

    public static function ensureSalesCrmSegmentsMigrated(): void
    {
        self::ensureCrmCommunicationTemplatesMigrated();
        $plan = app(Stage5SalesCrmSegmentsMigrationPlan::class);
        $plan->validate();

        foreach (['preflight', 'expand', 'validate'] as $phase) {
            $steps = $plan->phaseSteps($phase);
            $missing = array_filter(
                $steps,
                static fn (array $step): bool => ! DB::table('migrations')->where('migration', $step['migration_name'])->exists(),
            );
            if ($missing === []) {
                continue;
            }

            $exit = Artisan::call('migration:stage5:sales-crm-segments:controlled', [
                '--plan' => $plan->identity(),
                '--execution' => $plan->executionIdentity(),
                '--phase' => $phase,
                '--force' => true,
            ]);
            if ($exit !== 0) {
                throw new LogicException('Stage-5 Sales CRM segments controlled migration failed: '.Artisan::output());
            }
        }
    }

    public static function ensurePublicInquiriesMigrated(): void
    {
        self::ensureCrmCommunicationTemplatesMigrated();
        $plan = app(Stage5PublicInquiriesMigrationPlan::class);
        $plan->validate();

        foreach (['preflight', 'expand', 'validate'] as $phase) {
            $steps = $plan->phaseSteps($phase);
            $missing = array_filter(
                $steps,
                static fn (array $step): bool => ! DB::table('migrations')->where('migration', $step['migration_name'])->exists(),
            );
            if ($missing === []) {
                continue;
            }

            $exit = Artisan::call('migration:stage5:public-inquiries:controlled', [
                '--plan' => $plan->identity(),
                '--execution' => $plan->executionIdentity(),
                '--phase' => $phase,
                '--force' => true,
            ]);
            if ($exit !== 0) {
                throw new LogicException('Stage-5 public inquiries migration failed: '.Artisan::output());
            }
        }
    }

    public static function reset(): void
    {
        self::ensureMigrated();
        self::ensurePublicInquiriesMigrated();
        self::ensureSalesCrmSegmentsMigrated();
        self::ensureCalendarRecurringSeriesMigrated();
        if (Schema::hasTable('sales_lead_privacy_hold_events')) {
            DB::statement('TRUNCATE TABLE sales_lead_privacy_hold_events, sales_lead_privacy_holds, sales_crm_privacy_policies');
        }
        $crmEvidenceTables = ['crm_communication_template_events', 'crm_communication_templates', 'crm_record_attachment_events', 'crm_record_attachments', 'crm_record_note_events', 'crm_record_notes'];
        if (count(array_filter($crmEvidenceTables, static fn (string $table): bool => Schema::hasTable($table))) === count($crmEvidenceTables)) {
            DB::statement('TRUNCATE TABLE crm_communication_template_events, crm_communication_templates, crm_record_attachment_events, crm_record_attachments, crm_record_note_events, crm_record_notes');
        }

        foreach (self::TABLES as $table) {
            if (in_array($table, $crmEvidenceTables, true)) {
                continue;
            }
            if (! Schema::hasTable($table)) {
                continue;
            }

            // These evidence tables deliberately reject row-level DELETE through
            // PostgreSQL append-only triggers. TRUNCATE is reserved for this
            // isolated synthetic-test reset and leaves the production guards intact.
            if (in_array($table, ['recurring_driving_lesson_series_events', 'organization_expenses', 'calendar_waitlist_events', 'calendar_waitlist_entries', 'course_enrollment_lifecycle_events', 'training_hour_ledger_entries', 'sales_lead_contacts', 'sales_lead_contact_consents', 'sales_lead_lifecycle_events', 'sales_lead_task_history', 'sales_lead_privacy_hold_events', 'sales_crm_segment_members', 'sales_crm_segment_action_batches', 'sales_crm_segments', 'group_training_attendance_events', 'public_inquiry_events', 'crm_record_note_events', 'crm_record_attachment_events', 'crm_record_attachments', 'crm_record_notes'], true)) {
                DB::table($table)->truncate();

                continue;
            }

            DB::table($table)->delete();
        }

        app(FoundationReferenceCatalogSeeder::class)->run();
        app(ResourceReferenceCatalogSeeder::class)->run();
    }

    /** @return array{organization_id:string,user_id:string,membership_id:string,session_id:string} */
    public static function actorWithSalesCrm(bool $owner = true): array
    {
        if (! Schema::hasTable('organization_feature_access')) {
            if (! Schema::hasTable('organizations')) {
                self::ensureMigrated();
            } else {
                self::ensureSalesCrmAccessMigrated();
            }
        }
        $actor = self::actor($owner);
        DB::table('organization_feature_access')->updateOrInsert(
            ['organization_id' => $actor['organization_id'], 'feature_code' => 'sales_crm'],
            ['enabled' => true, 'version' => 1, 'created_at' => now(), 'updated_at' => now()],
        );

        return $actor;
    }

    public static function actor(bool $owner = true): array
    {
        $org = (string) Str::uuid7();
        $user = (string) Str::uuid7();
        $membership = (string) Str::uuid7();
        $session = (string) Str::uuid7();
        $now = now();

        DB::table('organizations')->insert([
            'id' => $org,
            'name' => 'Synthetic OSK',
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('organization_settings')->insert([
            'organization_id' => $org,
            'version' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('users')->insert([
            'id' => $user,
            'first_name' => 'Test',
            'last_name' => 'Owner',
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('organization_memberships')->insert([
            'id' => $membership,
            'organization_id' => $org,
            'user_id' => $user,
            'status' => 'active',
            'is_owner' => $owner,
            'version' => 1,
            'authorization_version' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('auth_sessions')->insert([
            'id' => $session,
            'user_id' => $user,
            'organization_membership_id' => $membership,
            'token_or_framework_session_hash' => hash('sha256', $session),
            'created_at' => $now,
        ]);

        foreach ([
            'staff.permissions.manage',
            'organization.members.manage',
            'organization.settings.manage',
            'locations.view', 'locations.create', 'locations.edit', 'locations.archive', 'locations.restore',
            'staff.view', 'staff.create', 'staff.edit', 'staff.archive', 'staff.restore', 'staff.accounts.manage',
            'vehicles.view', 'vehicles.create', 'vehicles.edit', 'vehicles.archive', 'vehicles.restore',
        ] as $permission) {
            self::grant($membership, $permission, ['organization']);
        }

        if ($owner) {
            foreach (['organization.view', 'sessions.manage.organization'] as $permission) {
                self::grant($membership, $permission, ['organization']);
            }
        }

        return [
            'organization_id' => $org,
            'user_id' => $user,
            'membership_id' => $membership,
            'session_id' => $session,
        ];
    }

    /** @param list<string> $scopes */
    public static function grant(string $membershipId, string $permission, array $scopes): void
    {
        if (! DB::table('permissions')->where('code', $permission)->exists()) {
            throw new LogicException("Synthetic fixture attempted unknown permission {$permission}.");
        }

        foreach ($scopes as $scope) {
            if (! DB::table('permission_scope_options')
                ->where('permission_code', $permission)
                ->where('scope_code', $scope)
                ->exists()) {
                throw new LogicException("Synthetic fixture attempted unsupported scope {$scope} for {$permission}.");
            }
        }

        DB::table('membership_permissions')->updateOrInsert(
            ['membership_id' => $membershipId, 'permission_code' => $permission],
            ['granted' => true, 'created_at' => now()],
        );
        DB::table('membership_permission_scopes')
            ->where('membership_id', $membershipId)
            ->where('permission_code', $permission)
            ->delete();
        foreach ($scopes as $scope) {
            DB::table('membership_permission_scopes')->insert([
                'membership_id' => $membershipId,
                'permission_code' => $permission,
                'scope_code' => $scope,
                'created_at' => now(),
            ]);
        }
    }

    public static function member(string $organizationId, bool $owner = false): string
    {
        $user = (string) Str::uuid7();
        $membership = (string) Str::uuid7();
        DB::table('users')->insert([
            'id' => $user,
            'first_name' => 'Synthetic',
            'last_name' => 'Member',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('organization_memberships')->insert([
            'id' => $membership,
            'organization_id' => $organizationId,
            'user_id' => $user,
            'status' => 'active',
            'is_owner' => $owner,
            'version' => 1,
            'authorization_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $membership;
    }
}
