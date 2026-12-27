<?php

namespace Tests\Feature;

use App\Modules\AuditNotification\AtomicAuditOutbox;
use App\Modules\OrganizationSettings\OrganizationSettingsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class AuditOutboxFoundationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FoundationSchema::reset();
    }

    public function test_shared_writer_preserves_all_existing_actor_scopes_and_outbox_payloads(): void
    {
        $actor = FoundationSchema::actor();
        $writer = app(AtomicAuditOutbox::class);
        $action = 'organization.settings.updated';
        $entityId = $actor['organization_id'];
        $requestId = (string) Str::uuid7();

        DB::transaction(function () use ($actor, $writer, $action, $entityId, $requestId): void {
            $before = ['fields' => ['phone'], 'version' => 1];
            $after = ['fields' => ['phone'], 'version' => 2];
            $results = [
                'organization_membership' => $writer->recordOrganizationEvent($actor['organization_id'], $actor['membership_id'], $actor['user_id'], $action, 'organization', $entityId, $requestId, $before, $after),
                'system' => $writer->recordOrganizationSystemEvent($actor['organization_id'], $action, 'organization', $entityId, $requestId, $before, $after),
                'global_user' => $writer->recordGlobalUserEvent($actor['user_id'], $action, 'organization', $entityId, $requestId, $before, $after),
            ];

            foreach ($results as $kind => $ids) {
                $global = $kind === 'global_user';
                $scope = $global ? 'platform_global' : 'organization';
                $organizationId = $global ? null : $actor['organization_id'];
                $audit = DB::table('audit_logs')->where('id', $ids['audit_log_id'])->firstOrFail();
                $event = DB::table('domain_events')->where('id', $ids['domain_event_id'])->firstOrFail();
                $outbox = DB::table('outbox_messages')->where('id', $ids['outbox_message_id'])->firstOrFail();

                $this->assertSame($kind, $audit->actor_kind);
                $this->assertSame($scope, $audit->audit_scope);
                $this->assertSame($organizationId, $audit->organization_id);
                $this->assertSame($kind === 'organization_membership' ? $actor['membership_id'] : null, $audit->actor_organization_membership_id);
                $this->assertSame($kind === 'system' ? null : $actor['user_id'], $audit->actor_user_id);
                $this->assertSame($scope, $event->event_scope);
                $this->assertSame($scope, $outbox->event_scope);
                $this->assertSame($organizationId, $event->organization_id);
                $this->assertSame($organizationId, $outbox->organization_id);
                $this->assertSame($audit->id, $event->required_audit_log_id);
                $this->assertSame($event->id, $outbox->domain_event_id);
                $this->assertSame($requestId, $outbox->request_id);
                $this->assertSame('pending', $outbox->publication_state);
                $this->assertNotNull($outbox->next_attempt_at);
                $this->assertSame($outbox->created_at, $outbox->next_attempt_at);
                $this->assertEquals([
                    'domain_event_id' => $event->id,
                    'event_type' => $action,
                    ...($global ? ['actor_user_id' => $actor['user_id']] : ['organization_id' => $organizationId]),
                ], json_decode((string) $outbox->payload, true, 512, JSON_THROW_ON_ERROR));
            }
        });

        $this->assertDatabaseCount('audit_logs', 3);
        $this->assertDatabaseCount('domain_events', 3);
        $this->assertDatabaseCount('outbox_messages', 3);
    }

    public function test_existing_scalar_audit_field_maps_remain_supported(): void
    {
        $actor = FoundationSchema::actor();
        $requestId = (string) Str::uuid7();

        DB::transaction(function () use ($actor, $requestId): void {
            app(AtomicAuditOutbox::class)->recordOrganizationEvent(
                $actor['organization_id'],
                $actor['membership_id'],
                $actor['user_id'],
                'sales_lead.status_changed',
                'sales_lead',
                (string) Str::uuid7(),
                $requestId,
                ['fields' => ['status' => 'new', 'lost_reason_code' => null], 'state' => 'new', 'archived' => false],
                ['fields' => ['status' => 'qualified', 'lost_reason_code' => null], 'state' => 'qualified', 'archived' => false],
            );
        });

        $audit = DB::table('audit_logs')->firstOrFail();
        $actual = json_decode((string) $audit->after_redacted_json, true, 512, JSON_THROW_ON_ERROR);
        $expected = ['fields' => ['status' => 'qualified', 'lost_reason_code' => null], 'state' => 'qualified', 'archived' => false];
        ksort($actual);
        ksort($expected);
        $this->assertSame($expected, $actual);
        $this->assertDatabaseCount('domain_events', 1);
        $this->assertDatabaseCount('outbox_messages', 1);
    }

    public function test_student_owner_audit_allows_tenant_membership_reference_without_raw_sensitive_data(): void
    {
        $actor = FoundationSchema::actor();
        $ownerMembershipId = FoundationSchema::member($actor['organization_id']);
        $requestId = (string) Str::uuid7();

        DB::transaction(function () use ($actor, $ownerMembershipId, $requestId): void {
            app(AtomicAuditOutbox::class)->recordOrganizationEvent(
                $actor['organization_id'],
                $actor['membership_id'],
                $actor['user_id'],
                'student.owner_assigned',
                'student',
                (string) Str::uuid7(),
                $requestId,
                ['fields' => ['owner_membership_id'], 'owner_membership_id' => null],
                ['fields' => ['owner_membership_id'], 'owner_membership_id' => $ownerMembershipId],
            );
        });

        $audit = DB::table('audit_logs')->where('action', 'student.owner_assigned')->firstOrFail();
        $before = json_decode((string) $audit->before_redacted_json, true, 512, JSON_THROW_ON_ERROR);
        $after = json_decode((string) $audit->after_redacted_json, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['fields' => ['owner_membership_id'], 'owner_membership_id' => null], $before);
        $this->assertSame(['fields' => ['owner_membership_id'], 'owner_membership_id' => $ownerMembershipId], $after);
        $this->assertDatabaseCount('audit_logs', 1);
        $this->assertDatabaseCount('domain_events', 1);
        $this->assertDatabaseCount('outbox_messages', 1);
    }

    public function test_pesel_changed_is_a_safe_field_name_marker_but_raw_pesel_is_rejected(): void
    {
        $actor = FoundationSchema::actor();
        $requestId = (string) Str::uuid7();

        DB::transaction(function () use ($actor, $requestId): void {
            app(AtomicAuditOutbox::class)->recordOrganizationEvent(
                $actor['organization_id'],
                $actor['membership_id'],
                $actor['user_id'],
                'staff.created',
                'staff_profile',
                (string) Str::uuid7(),
                $requestId,
                ['fields' => [], 'state' => 'absent', 'has_login_account' => false],
                ['fields' => ['first_name', 'pesel_changed'], 'state' => 'active', 'has_login_account' => false],
            );
        });

        $this->assertDatabaseCount('audit_logs', 1);
        $this->assertDatabaseCount('domain_events', 1);
        $this->assertDatabaseCount('outbox_messages', 1);
        $audit = DB::table('audit_logs')->firstOrFail();
        $actual = json_decode((string) $audit->after_redacted_json, true, 512, JSON_THROW_ON_ERROR);
        $expected = ['fields' => ['first_name', 'pesel_changed'], 'state' => 'active', 'has_login_account' => false];
        ksort($actual);
        ksort($expected);
        $this->assertSame($expected, $actual);

        try {
            DB::transaction(function () use ($actor, $requestId): void {
                app(AtomicAuditOutbox::class)->recordOrganizationEvent(
                    $actor['organization_id'],
                    $actor['membership_id'],
                    $actor['user_id'],
                    'staff.created',
                    'staff_profile',
                    (string) Str::uuid7(),
                    $requestId,
                    ['fields' => [], 'state' => 'absent', 'has_login_account' => false],
                    ['fields' => ['pesel'], 'state' => 'active', 'has_login_account' => false],
                );
            });
            $this->fail('Expected raw PESEL field metadata rejection.');
        } catch (LogicException $exception) {
            $this->assertSame('Sensitive audit payload key rejected.', $exception->getMessage());
        }

        $this->assertDatabaseCount('audit_logs', 1);
        $this->assertDatabaseCount('domain_events', 1);
        $this->assertDatabaseCount('outbox_messages', 1);
    }

    public function test_sensitive_credentials_are_rejected_before_any_audit_or_outbox_record_is_written(): void
    {
        $actor = FoundationSchema::actor();
        $requestId = (string) Str::uuid7();

        try {
            DB::transaction(function () use ($actor, $requestId): void {
                app(AtomicAuditOutbox::class)->recordOrganizationEvent(
                    $actor['organization_id'],
                    $actor['membership_id'],
                    $actor['user_id'],
                    'organization.settings.updated',
                    'organization',
                    $actor['organization_id'],
                    $requestId,
                    ['fields' => ['phone'], 'version' => 1],
                    ['fields' => ['phone'], 'version' => 2, 'password_reset_token' => 'synthetic-secret-marker'],
                );
            });
            $this->fail('Expected sensitive audit payload rejection.');
        } catch (LogicException $exception) {
            $this->assertSame('Sensitive audit payload key rejected.', $exception->getMessage());
        }

        $this->assertDatabaseCount('audit_logs', 0);
        $this->assertDatabaseCount('domain_events', 0);
        $this->assertDatabaseCount('outbox_messages', 0);
    }

    public function test_nested_sensitive_credentials_are_rejected_before_any_audit_or_outbox_record_is_written(): void
    {
        $actor = FoundationSchema::actor();
        $requestId = (string) Str::uuid7();

        try {
            DB::transaction(function () use ($actor, $requestId): void {
                app(AtomicAuditOutbox::class)->recordOrganizationEvent(
                    $actor['organization_id'],
                    $actor['membership_id'],
                    $actor['user_id'],
                    'organization.settings.updated',
                    'organization',
                    $actor['organization_id'],
                    $requestId,
                    ['fields' => ['phone'], 'version' => 1],
                    ['fields' => ['phone' => true, 'password_reset_token' => 'synthetic-secret-marker'], 'version' => 2],
                );
            });
            $this->fail('Expected nested sensitive audit payload rejection.');
        } catch (LogicException $exception) {
            $this->assertSame('Sensitive audit payload key rejected.', $exception->getMessage());
        }

        $this->assertDatabaseCount('audit_logs', 0);
        $this->assertDatabaseCount('domain_events', 0);
        $this->assertDatabaseCount('outbox_messages', 0);
    }

    public function test_arbitrary_content_and_urls_cannot_hide_inside_audit_metadata_lists(): void
    {
        $actor = FoundationSchema::actor();
        $requestId = (string) Str::uuid7();
        $payloads = [
            ['fields' => ['signed_url' => 'https://storage.example.test/signed?token=synthetic-secret']],
            ['fields' => ['document_content' => 'synthetic-personal-document-content']],
            ['fields' => ['file_bytes' => base64_encode(str_repeat('synthetic-file-bytes', 20))]],
            ['fields' => ['status' => ['personal_data' => 'synthetic']]],
            ['fields' => 'not-a-list'],
            ['fields' => [0 => 'phone', 2 => 'email']],
            ['fields' => ['status' => 'https://storage.example.test/signed?token=synthetic-secret']],
            ['fields' => ['status' => base64_encode(str_repeat('synthetic-file-bytes', 20))]],
            ['fields' => ['signed_url']],
        ];

        foreach ($payloads as $after) {
            try {
                DB::transaction(function () use ($actor, $requestId, $after): void {
                    app(AtomicAuditOutbox::class)->recordOrganizationEvent(
                        $actor['organization_id'],
                        $actor['membership_id'],
                        $actor['user_id'],
                        'organization.settings.updated',
                        'organization',
                        $actor['organization_id'],
                        $requestId,
                        ['fields' => ['phone'], 'version' => 1],
                        [...$after, 'version' => 2],
                    );
                });
                $this->fail('Expected unsafe audit metadata rejection.');
            } catch (LogicException $exception) {
                $this->assertContains($exception->getMessage(), [
                    'Sensitive audit payload key rejected.',
                    'Complex audit payload rejected.',
                    'Audit field metadata must be a list or scalar field map.',
                    'Audit field metadata map keys must be field names.',
                    'Audit metadata must contain only safe field or scope names.',
                    'Audit payload scalar exceeds the safe metadata boundary.',
                ]);
            }
        }

        $this->assertDatabaseCount('audit_logs', 0);
        $this->assertDatabaseCount('domain_events', 0);
        $this->assertDatabaseCount('outbox_messages', 0);
    }

    public function test_dbt_aud_003_missing_current_audit_policy_rolls_back_business_effect(): void
    {
        $actor = FoundationSchema::actor();
        DB::table('audit_action_policy_currents')->where('action', 'organization.settings.updated')->delete();

        try {
            app(OrganizationSettingsService::class)->update(
                $actor['session_id'],
                1,
                ['company_name' => 'Rollback Me'],
                (string) Str::uuid7(),
            );
            $this->fail('Expected audit policy failure.');
        } catch (LogicException) {
            $this->assertSame('Synthetic OSK', DB::table('organizations')->where('id', $actor['organization_id'])->value('name'));
            $this->assertSame(1, (int) DB::table('organization_settings')->where('organization_id', $actor['organization_id'])->value('version'));
            $this->assertDatabaseCount('audit_logs', 0);
            $this->assertDatabaseCount('domain_events', 0);
            $this->assertDatabaseCount('outbox_messages', 0);
        }
    }

    public function test_dbt_aud_005_business_audit_domain_event_and_outbox_commit_together(): void
    {
        $actor = FoundationSchema::actor();
        $requestId = (string) Str::uuid7();

        app(OrganizationSettingsService::class)->update(
            $actor['session_id'],
            1,
            ['phone' => '+48123456789'],
            $requestId,
        );

        $audit = DB::table('audit_logs')->first();
        $event = DB::table('domain_events')->first();
        $outbox = DB::table('outbox_messages')->first();

        $this->assertNotNull($audit);
        $this->assertNotNull($event);
        $this->assertNotNull($outbox);
        $this->assertSame($actor['organization_id'], $audit->organization_id);
        $this->assertSame($actor['organization_id'], $event->organization_id);
        $this->assertSame($actor['organization_id'], $outbox->organization_id);
        $this->assertSame($audit->id, $event->required_audit_log_id);
        $this->assertSame($event->id, $outbox->domain_event_id);
        $this->assertSame($requestId, $audit->request_id);
        $this->assertSame($requestId, $event->request_id);
        $this->assertSame($requestId, $outbox->request_id);
    }
}
