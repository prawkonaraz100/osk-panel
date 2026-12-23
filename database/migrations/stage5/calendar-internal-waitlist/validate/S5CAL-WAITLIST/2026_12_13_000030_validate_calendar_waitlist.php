<?php

use App\Support\Migrations\ControlledMigrationContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        ControlledMigrationContext::assertActive('validate', 'S5CAL-WAITLIST');

        foreach (['calendar_waitlist_entries', 'calendar_waitlist_events', 'calendar_waitlist_settings', 'calendar_waitlist_consent_evidence', 'calendar_cancelled_lesson_offers'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new LogicException("Calendar waitlist validation failed: {$table} is absent.");
            }
        }

        if (! Schema::hasColumns('calendar_waitlist_entries', [
            'preferred_instructor_id', 'preferred_vehicle_id', 'contact_anonymized_at',
            'retention_legal_hold', 'retention_legal_hold_reason', 'retention_legal_hold_set_at',
            'retention_legal_hold_set_by_membership_id', 'retention_legal_hold_cleared_at',
            'offer_expires_at',
        ]) || ! Schema::hasTable('calendar_waitlist_consent_evidence')
            || ! Schema::hasColumns('calendar_waitlist_consent_evidence', [
                'evidence_type', 'evidence_reference', 'text_version', 'event_at',
                'captured_by_membership_id', 'redacted_at',
            ]) || ! Schema::hasColumns('calendar_waitlist_events', ['redacted_at'])
            || ! Schema::hasColumns('calendar_cancelled_lesson_offers', ['student_id', 'course_enrollment_id'])
            || ! Schema::hasColumns('calendar_waitlist_settings', ['offer_ttl_minutes', 'updated_by_membership_id'])) {
            throw new LogicException('Calendar waitlist consent evidence, retention and offer TTL schema is incomplete.');
        }
        $ttlConstraint = DB::table('pg_constraint')->where('conname', 'calendar_waitlist_settings_ttl_check')->where('convalidated', true)->exists();
        if (! $ttlConstraint) {
            throw new LogicException('Calendar waitlist offer TTL must have a validated bounded constraint.');
        }

        $contactColumns = DB::select(
            "SELECT t.relname, a.attname, a.attnotnull::text AS attnotnull
             FROM pg_attribute a
             JOIN pg_class t ON t.oid = a.attrelid
             JOIN pg_namespace n ON n.oid = t.relnamespace
             WHERE n.nspname = current_schema()
               AND ((t.relname = 'calendar_waitlist_entries' AND a.attname = 'student_id')
                 OR (t.relname = 'calendar_cancelled_lesson_offers' AND a.attname IN ('student_id', 'course_enrollment_id')))
               AND NOT a.attisdropped",
        );
        $nullableContactColumns = [];
        foreach ($contactColumns as $column) {
            if ($column->attnotnull === 'false') {
                $nullableContactColumns[] = (string) $column->relname.'.'.(string) $column->attname;
            }
        }
        sort($nullableContactColumns);
        if ($nullableContactColumns !== [
            'calendar_cancelled_lesson_offers.course_enrollment_id',
            'calendar_cancelled_lesson_offers.student_id',
            'calendar_waitlist_entries.student_id',
        ]) {
            throw new LogicException('Waitlist and cancelled-offer contact references must be nullable for controlled anonymization.');
        }

        $categoryColumn = DB::selectOne(
            "SELECT a.attnotnull::text AS attnotnull
             FROM pg_attribute a
             JOIN pg_class t ON t.oid = a.attrelid
             JOIN pg_namespace n ON n.oid = t.relnamespace
             WHERE n.nspname = current_schema()
               AND t.relname = 'calendar_waitlist_entries'
               AND a.attname = 'driving_category_id'
               AND NOT a.attisdropped",
        );
        if ($categoryColumn === null || $categoryColumn->attnotnull !== 'true') {
            throw new LogicException('Calendar waitlist driving_category_id must be NOT NULL in the active schema.');
        }

        $constraints = DB::select(
            "SELECT c.conname, lower(regexp_replace(pg_get_constraintdef(c.oid), '\\s+', ' ', 'g')) AS definition
             FROM pg_constraint c
             JOIN pg_class t ON t.oid = c.conrelid
             JOIN pg_namespace n ON n.oid = t.relnamespace
             WHERE n.nspname = current_schema()
               AND t.relname = 'calendar_waitlist_entries'
               AND c.convalidated
               AND c.conname IN ('calendar_waitlist_entries_org_id_id_unique', 'calendar_waitlist_entries_category_fk', 'calendar_waitlist_entries_contact_anonymization_check')",
        );
        $definitions = [];
        foreach ($constraints as $constraint) {
            $definitions[(string) $constraint->conname] = (string) $constraint->definition;
        }
        if (count($definitions) !== 3
            || ! str_contains($definitions['calendar_waitlist_entries_org_id_id_unique'] ?? '', 'unique (organization_id, id)')
            || ! str_contains($definitions['calendar_waitlist_entries_category_fk'] ?? '', 'foreign key (driving_category_id) references driving_categories(id)')
            || ! str_contains($definitions['calendar_waitlist_entries_contact_anonymization_check'] ?? '', 'contact_anonymized_at is not null')) {
            throw new LogicException('Calendar waitlist tenant and course-category constraints are not installed and validated in the active schema.');
        }

        $eventActorCheck = DB::selectOne(
            "SELECT pg_get_constraintdef(oid) AS definition
             FROM pg_constraint
             WHERE conrelid = 'calendar_waitlist_events'::regclass
               AND conname = 'calendar_waitlist_events_actor_check'",
        );
        $eventActorDefinition = strtolower((string) ($eventActorCheck->definition ?? ''));
        if (! str_contains($eventActorDefinition, 'actor_kind')
            || ! str_contains($eventActorDefinition, "'organization_membership'")
            || ! str_contains($eventActorDefinition, "'system'")
            || ! str_contains($eventActorDefinition, "'redacted'")
            || ! str_contains($eventActorDefinition, 'redacted_at')
            || ! str_contains($eventActorDefinition, 'is not null')) {
            throw new LogicException('Waitlist audit actor constraint must support only membership, explicit system and one-way redacted actors.');
        }

        $triggers = DB::select(
            "SELECT tr.tgname
             FROM pg_trigger tr
             JOIN pg_class t ON t.oid = tr.tgrelid
             JOIN pg_namespace n ON n.oid = t.relnamespace
             WHERE n.nspname = current_schema()
               AND NOT tr.tgisinternal
               AND tr.tgenabled = 'O'
               AND (
                 (t.relname = 'calendar_waitlist_entries' AND tr.tgname IN ('calendar_waitlist_entries_no_delete', 'calendar_waitlist_entries_tenant_guard'))
                 OR (t.relname = 'calendar_waitlist_events' AND tr.tgname IN ('calendar_waitlist_events_immutable', 'calendar_waitlist_events_tenant_guard'))
                 OR (t.relname = 'calendar_waitlist_settings' AND tr.tgname = 'calendar_waitlist_settings_tenant_guard')
                 OR (t.relname = 'calendar_waitlist_consent_evidence' AND tr.tgname = 'calendar_waitlist_consent_evidence_tenant_guard')
                 OR (t.relname = 'calendar_waitlist_consent_evidence' AND tr.tgname = 'calendar_waitlist_consent_evidence_redaction_guard')
                 OR (t.relname = 'calendar_cancelled_lesson_offers' AND tr.tgname IN ('calendar_cancelled_lesson_offers_tenant_guard', 'calendar_cancelled_lesson_offers_transition_guard'))
               )",
        );
        $names = array_map(static fn (object $row): string => (string) $row->tgname, $triggers);
        sort($names);
        if ($names !== [
            'calendar_cancelled_lesson_offers_tenant_guard',
            'calendar_cancelled_lesson_offers_transition_guard',
            'calendar_waitlist_consent_evidence_redaction_guard',
            'calendar_waitlist_consent_evidence_tenant_guard',
            'calendar_waitlist_entries_no_delete',
            'calendar_waitlist_entries_tenant_guard',
            'calendar_waitlist_events_immutable',
            'calendar_waitlist_events_tenant_guard',
            'calendar_waitlist_settings_tenant_guard',
        ]) {
            throw new LogicException('Calendar waitlist tenant isolation and immutable audit triggers are not installed and enabled in the active schema.');
        }
    }

    public function down(): void
    {
        throw new LogicException('Automatic destructive down is forbidden for calendar waitlist.');
    }
};
