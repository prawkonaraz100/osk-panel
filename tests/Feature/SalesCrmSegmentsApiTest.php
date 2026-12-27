<?php

namespace Tests\Feature;

use App\Modules\ResourcesCore\StaffService;
use App\Modules\SalesCrm\SalesCrmLeadSegmentProjection;
use App\Modules\SalesCrm\SalesLeadService;
use App\Modules\SalesCrm\SalesOfficeSegmentBulkActionService;
use App\Modules\StudentsCourses\CourseEnrollmentService;
use App\Modules\StudentsCourses\Models\Student;
use App\Modules\StudentsCourses\StudentService;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class SalesCrmSegmentsApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FoundationSchema::reset();
    }

    public function test_segment_permissions_are_default_deny_and_visibility_is_private_to_the_owner(): void
    {
        $owner = FoundationSchema::actorWithSalesCrm();
        FoundationSchema::grant($owner['membership_id'], 'sales_leads.view', ['organization']);
        FoundationSchema::grant($owner['membership_id'], 'sales_leads.create', ['organization']);
        $ownerSession = ['auth_session_id' => $owner['session_id']];

        $this->withSession($ownerSession)->getJson('/api/v1/sales/segments')->assertForbidden();

        foreach (['sales_segments.view', 'sales_segments.manage'] as $permission) {
            FoundationSchema::grant($owner['membership_id'], $permission, ['organization']);
        }
        $this->withSession($ownerSession)->getJson('/api/v1/sales/segments')->assertOk()->assertExactJson(['data' => []]);

        $lead = app(SalesLeadService::class)->create($owner['session_id'], [
            'first_name' => 'Ewa',
            'last_name' => 'Segment',
            'phone' => '500111222',
            'source_code' => 'web',
        ], (string) Str::uuid7());
        $created = $this->withSession($ownerSession)->postJson('/api/v1/sales/segments', [
            'name' => 'Moje leady',
            'criteria' => ['source_code' => 'web'],
        ], ['Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json();

        $this->assertSame($lead['id'], $this->withSession($ownerSession)
            ->getJson('/api/v1/sales/segments/'.$created['id'].'/leads')
            ->assertOk()->json('data.0.id'));

        $other = FoundationSchema::actorWithSalesCrm();
        foreach (['sales_leads.view', 'sales_segments.view'] as $permission) {
            FoundationSchema::grant($other['membership_id'], $permission, ['organization']);
        }
        $otherSession = ['auth_session_id' => $other['session_id']];
        $this->withSession($otherSession)->getJson('/api/v1/sales/segments')->assertOk()->assertExactJson(['data' => []]);
        $this->withSession($otherSession)->getJson('/api/v1/sales/segments/'.$created['id'].'/leads')->assertNotFound();
        $this->withSession($otherSession)->patchJson('/api/v1/sales/segments/'.$created['id'], ['name' => 'Przejęty'], [
            'If-Match' => '"v1"',
            'Idempotency-Key' => (string) Str::uuid7(),
        ])->assertNotFound();
    }

    public function test_dynamic_segment_snapshot_and_bulk_tag_action_are_audited_atomic_and_idempotent(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach ([
            'sales_leads.view', 'sales_leads.create', 'sales_leads.edit',
            'sales_segments.view', 'sales_segments.manage', 'sales_segment_actions.execute',
            'sales_lead_tags.manage',
        ] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        DB::table('organizations')->where('id', $actor['organization_id'])->update(['timezone' => 'Europe/Warsaw']);
        $service = app(SalesLeadService::class);
        $first = $service->create($actor['session_id'], [
            'first_name' => 'Anna', 'last_name' => 'Nowa', 'phone' => '500222111', 'source_code' => 'web',
        ], (string) Str::uuid7());
        $second = $service->create($actor['session_id'], [
            'first_name' => 'Jan', 'last_name' => 'Nowy', 'phone' => '500222112', 'source_code' => 'web',
        ], (string) Str::uuid7());
        $excluded = $service->create($actor['session_id'], [
            'first_name' => 'Ola', 'last_name' => 'Inna', 'phone' => '500222113', 'source_code' => 'walk_in',
        ], (string) Str::uuid7());
        $session = ['auth_session_id' => $actor['session_id']];

        $dynamic = $this->withSession($session)->postJson('/api/v1/sales/segments', [
            'name' => 'Zapytania web',
            'criteria' => ['source_code' => 'WEB', 'statuses' => ['new']],
        ], ['Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json();
        $this->assertSame(2, $dynamic['member_count']);
        $members = $this->withSession($session)->getJson('/api/v1/sales/segments/'.$dynamic['id'].'/leads')
            ->assertOk()->json('data');
        $this->assertEqualsCanonicalizing([$first['id'], $second['id']], array_column($members, 'id'));
        $this->assertNotContains($excluded['id'], array_column($members, 'id'));

        $snapshot = $this->withSession($session)->postJson('/api/v1/sales/segments/'.$dynamic['id'].'/snapshots', [
            'name' => 'Migawka web',
            'lead_ids' => [$first['id'], $second['id']],
        ], ['Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json();
        $this->assertSame('snapshot', $snapshot['type']);
        $this->assertSame(2, DB::table('sales_crm_segment_members')->where('segment_id', $snapshot['id'])->count());

        $previewKey = (string) Str::uuid7();
        $preview = $this->withSession($session)->postJson('/api/v1/sales/segments/'.$snapshot['id'].'/bulk-actions/preview', [
            'action' => 'add_tag',
            'lead_ids' => [$first['id'], $second['id']],
            'payload' => ['label' => 'Priorytet'],
        ], ['Idempotency-Key' => $previewKey])->assertOk()->assertJsonPath('can_execute', true)->assertJsonPath('count', 2)->json();
        $this->assertNotEmpty($preview['preview_token']);

        $executePayload = ['preview_token' => $preview['preview_token'], 'confirm_count' => 2];
        $executeHeaders = ['Idempotency-Key' => $previewKey];
        $result = $this->withSession($session)->postJson('/api/v1/sales/segments/'.$snapshot['id'].'/bulk-actions/execute', $executePayload, $executeHeaders)
            ->assertOk()->assertJsonPath('count', 2)->assertJsonPath('atomic', true)->json();
        $replay = $this->withSession($session)->postJson('/api/v1/sales/segments/'.$snapshot['id'].'/bulk-actions/execute', $executePayload, $executeHeaders)
            ->assertOk()->json();
        $this->assertSame([
            'batch_id', 'segment_id', 'action', 'count', 'results', 'executed_at', 'atomic',
        ], array_keys($result));
        $this->assertSame(array_keys($result), array_keys($replay));
        $this->assertSame($result, $replay);
        $this->assertSame(2, DB::table('sales_lead_tag_assignments')->where('organization_id', $actor['organization_id'])->whereNull('removed_at')->count());
        $this->assertSame(1, DB::table('sales_crm_segment_action_batches')->where('organization_id', $actor['organization_id'])->count());
        $this->assertSame($result['batch_id'], DB::table('sales_crm_segment_action_batches')->where('organization_id', $actor['organization_id'])->value('id'));
        $this->assertSame(2, DB::table('audit_logs')->where('organization_id', $actor['organization_id'])->where('action', 'sales_lead.tag_assigned')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('organization_id', $actor['organization_id'])->where('action', 'sales_segment.bulk_action.executed')->count());
        $this->assertSame(2, DB::table('sales_crm_segment_members')->where('segment_id', $snapshot['id'])->count());
    }

    public function test_bulk_preview_rejects_out_of_segment_selection_and_stale_or_mismatched_confirmation_without_writes(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach ([
            'sales_leads.view', 'sales_leads.create', 'sales_leads.edit',
            'sales_segments.view', 'sales_segments.manage', 'sales_segment_actions.execute',
            'sales_lead_tags.manage',
        ] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $service = app(SalesLeadService::class);
        $included = $service->create($actor['session_id'], ['first_name' => 'A', 'last_name' => 'Included', 'phone' => '500333111', 'source_code' => 'web'], (string) Str::uuid7());
        $excluded = $service->create($actor['session_id'], ['first_name' => 'B', 'last_name' => 'Excluded', 'phone' => '500333112', 'source_code' => 'office'], (string) Str::uuid7());
        $session = ['auth_session_id' => $actor['session_id']];
        $segment = $this->withSession($session)->postJson('/api/v1/sales/segments', [
            'name' => 'Web only', 'criteria' => ['source_code' => 'web'],
        ], ['Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json();

        $blocked = $this->withSession($session)->postJson('/api/v1/sales/segments/'.$segment['id'].'/bulk-actions/preview', [
            'action' => 'add_tag', 'lead_ids' => [$included['id'], $excluded['id']], 'payload' => ['label' => 'Nie zapisuj'],
        ], ['Idempotency-Key' => (string) Str::uuid7()])->assertOk()
            ->assertJsonPath('can_execute', false)->assertJsonPath('eligible_count', 1)->json();
        $this->assertNull($blocked['preview_token']);
        $this->assertSame(0, DB::table('sales_lead_tags')->count());

        $key = (string) Str::uuid7();
        $preview = $this->withSession($session)->postJson('/api/v1/sales/segments/'.$segment['id'].'/bulk-actions/preview', [
            'action' => 'add_tag', 'lead_ids' => [$included['id']], 'payload' => ['label' => 'Stale'],
        ], ['Idempotency-Key' => $key])->assertOk()->json();
        $service->update($actor['session_id'], $included['id'], ['source_code' => 'changed'], (string) Str::uuid7(), '"v1"');
        $this->withSession($session)->postJson('/api/v1/sales/segments/'.$segment['id'].'/bulk-actions/execute', [
            'preview_token' => $preview['preview_token'], 'confirm_count' => 1,
        ], ['Idempotency-Key' => $key])->assertStatus(409);
        $this->assertSame(0, DB::table('sales_lead_tags')->count());
        $this->assertSame(0, DB::table('sales_crm_segment_action_batches')->count());
    }

    public function test_new_segment_and_bulk_action_permissions_are_not_auto_granted(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        FoundationSchema::grant($actor['membership_id'], 'sales_leads.view', ['organization']);
        $session = ['auth_session_id' => $actor['session_id']];

        $this->withSession($session)->getJson('/api/v1/sales/segments')->assertForbidden();
        $this->withSession($session)->postJson('/api/v1/sales/segments', [
            'name' => 'Brak zgody', 'criteria' => ['source_code' => 'web'],
        ], ['Idempotency-Key' => (string) Str::uuid7()])->assertForbidden();

        $this->assertSame(0, DB::table('membership_permissions')
            ->where('membership_id', $actor['membership_id'])
            ->whereIn('permission_code', ['sales_segments.view', 'sales_segments.manage', 'sales_segment_actions.execute'])
            ->where('granted', true)->count());
    }

    public function test_office_bulk_parallel_idempotency_commits_each_record_once(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach (['sales_leads.view', 'sales_leads.create', 'sales_segments.view', 'sales_segments.manage', 'sales_segment_actions.execute', 'sales_lead_tasks.view', 'sales_lead_tasks.manage'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $leads = app(SalesLeadService::class);
        for ($index = 0; $index < 2; $index++) {
            $leads->create($actor['session_id'], [
                'first_name' => 'Równoległy',
                'last_name' => 'Idempotencja '.$index,
                'phone' => sprintf('520%06d', $index),
                'source_code' => 'parallel-bulk-idempotency',
            ], (string) Str::uuid7());
        }
        $session = ['auth_session_id' => $actor['session_id']];
        $segment = $this->withSession($session)->postJson('/api/v1/sales/segments', [
            'name' => 'Równoległa idempotencja', 'criteria' => ['source_code' => 'parallel-bulk-idempotency'],
        ], ['Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json();
        $preview = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions/preview', [
            'action' => 'create_follow_up_task',
            'subject_type' => 'lead',
            'title' => 'Jedno zadanie na lead',
            'due_at' => now()->addDay()->toIso8601String(),
        ])->assertOk()->assertJsonPath('count', 2)->json();
        $key = (string) Str::uuid7();
        $payload = [
            'title' => 'Jedno zadanie na lead',
            'due_at' => $preview['effect']['due_at'],
            'priority' => 2,
        ];
        $results = Concurrency::run([
            fn (): array => app(SalesOfficeSegmentBulkActionService::class)->execute($actor['session_id'], $segment['id'], $preview['preview_token'], 2, $payload, $key, (string) Str::uuid7()),
            fn (): array => app(SalesOfficeSegmentBulkActionService::class)->execute($actor['session_id'], $segment['id'], $preview['preview_token'], 2, $payload, $key, (string) Str::uuid7()),
        ]);

        $batchIds = array_values(array_unique(array_map(static fn (array $result): string => $result['batch_id'], $results)));
        $this->assertCount(1, $batchIds);
        $batchId = $batchIds[0];
        $this->assertSame(1, DB::table('sales_office_bulk_action_batches')->where('id', $batchId)->count());
        $this->assertSame(2, DB::table('sales_office_bulk_action_results')->where('batch_id', $batchId)->count());
        $this->assertSame(2, DB::table('sales_office_bulk_action_results')->where('batch_id', $batchId)->where('status', 'success')->count());
        $this->assertSame(2, DB::table('sales_lead_tasks')->where('organization_id', $actor['organization_id'])->where('title', 'Jedno zadanie na lead')->count());
        foreach ($results as $result) {
            $this->assertSame(2, $result['success_count']);
            $this->assertSame('completed', $result['status']);
        }
    }

    public function test_office_bulk_all_segment_mode_processes_every_page_and_returns_one_aggregate_report(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach (['sales_leads.view', 'sales_leads.create', 'sales_segments.view', 'sales_segments.manage', 'sales_segment_actions.execute', 'sales_lead_tasks.view', 'sales_lead_tasks.manage'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $leads = app(SalesLeadService::class);
        for ($index = 0; $index < 251; $index++) {
            $leads->create($actor['session_id'], [
                'first_name' => 'Partia',
                'last_name' => 'Pełny '.$index,
                'phone' => sprintf('510%06d', $index),
                'source_code' => 'all-segment-251',
            ], (string) Str::uuid7());
        }
        $session = ['auth_session_id' => $actor['session_id']];
        $segment = $this->withSession($session)->postJson('/api/v1/sales/segments', [
            'name' => 'Pełny segment 251', 'criteria' => ['source_code' => 'all-segment-251'],
        ], ['Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json();

        $preview = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions/preview', [
            'action' => 'create_follow_up_task',
            'subject_type' => 'lead',
            'selection_mode' => 'all_segment',
            'title' => 'Zadanie dla pełnego segmentu',
            'due_at' => now()->addDay()->toIso8601String(),
        ])->assertOk()
            ->assertJsonPath('count', 251)
            ->assertJsonPath('selection.total', 251)
            ->assertJsonPath('selection.per_page', 50)
            ->assertJsonPath('selection.last_page', 6)
            ->json();

        $idempotencyKey = (string) Str::uuid7();
        $report = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions', [
            'preview_token' => $preview['preview_token'],
            'confirm_count' => 251,
            'title' => 'Zadanie dla pełnego segmentu',
            'due_at' => $preview['effect']['due_at'],
        ], ['Idempotency-Key' => $idempotencyKey])->assertOk()
            ->assertJsonPath('total_count', 251)
            ->assertJsonPath('success_count', 50)
            ->assertJsonPath('status', 'paused')
            ->assertJsonPath('processed_count', 50)
            ->assertJsonPath('remaining_count', 201)
            ->assertJsonCount(50, 'results')
            ->json();

        $paused = $this->withSession($session)->postJson('/api/v1/sales/office-segments/bulk-action-reports/'.$report['batch_id'].'/pause')
            ->assertOk()->assertJsonPath('status', 'paused')->assertJsonPath('stop_requested', true);
        // Simulate a worker/process interruption after committed records: the persisted
        // checkpoint can remain in "running" state and must still be recoverable.
        DB::table('sales_office_bulk_action_batches')->where('id', $report['batch_id'])->update(['status' => 'running']);
        $interrupted = $this->withSession($session)->getJson('/api/v1/sales/office-segments/bulk-action-reports/'.$report['batch_id'])
            ->assertOk()->assertJsonPath('status', 'running')->assertJsonPath('can_resume', true);
        $this->assertSame(50, $interrupted->json('processed_count'));
        // Simulate the durable database state left if the PHP request/process
        // is terminated after the first committed 50-record chunk but before it
        // can persist the normal paused checkpoint. Resume must recover "running".
        DB::table('sales_office_bulk_action_batches')->where('id', $report['batch_id'])->update([
            'status' => 'running',
            'stop_requested_at' => null,
            'updated_at' => now(),
        ]);

        $resumed = null;
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $resumed = $this->withSession($session)->postJson('/api/v1/sales/office-segments/bulk-action-reports/'.$report['batch_id'].'/resume')
                ->assertOk()->json();
            if ($resumed['status'] === 'completed') {
                break;
            }
        }
        $this->assertNotNull($resumed);
        $this->assertSame(251, $resumed['total_count']);
        $this->assertSame(251, $resumed['success_count']);
        $this->assertSame('completed', $resumed['status']);
        $this->assertSame(251, $resumed['processed_count']);
        $this->assertSame(0, $resumed['remaining_count']);
        $this->assertCount(251, $resumed['results']);

        $this->assertSame(251, DB::table('sales_office_bulk_action_results')->where('batch_id', $resumed['batch_id'])->count());
        $this->assertSame(251, DB::table('sales_lead_tasks')->where('organization_id', $actor['organization_id'])->where('title', 'Zadanie dla pełnego segmentu')->count());
        $this->assertSame(1, DB::table('sales_office_bulk_action_batches')->where('id', $report['batch_id'])->count());
    }

    public function test_office_bulk_preview_selects_an_explicit_page_without_truncating_the_segment(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach (['sales_leads.view', 'sales_leads.create', 'sales_segments.view', 'sales_segments.manage', 'sales_segment_actions.execute', 'sales_lead_tasks.view', 'sales_lead_tasks.manage'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $service = app(SalesLeadService::class);
        $service->create($actor['session_id'], ['first_name' => 'A', 'last_name' => 'Partia', 'phone' => '500333221', 'source_code' => 'bulk-page'], (string) Str::uuid7());
        $service->create($actor['session_id'], ['first_name' => 'B', 'last_name' => 'Partia', 'phone' => '500333222', 'source_code' => 'bulk-page'], (string) Str::uuid7());
        $session = ['auth_session_id' => $actor['session_id']];
        $segment = $this->withSession($session)->postJson('/api/v1/sales/segments', [
            'name' => 'Segment stronicowany',
            'criteria' => ['source_code' => 'bulk-page'],
        ], ['Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json();

        $dueAt = now()->addDay()->toIso8601String();
        $preview = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions/preview', [
            'action' => 'create_follow_up_task',
            'subject_type' => 'lead',
            'title' => 'Kontakt z leadem',
            'due_at' => $dueAt,
            'selection_page' => 2,
            'selection_per_page' => 1,
        ])->assertOk()->assertJsonPath('count', 1)->assertJsonPath('selection.page', 2)
            ->assertJsonPath('selection.per_page', 1)->assertJsonPath('selection.total', 2)
            ->assertJsonPath('selection.last_page', 2)
            ->assertJsonPath('records.0.label', 'B Partia')->json();

        $this->assertCount(1, $preview['records']);
        $this->assertSame('B Partia', $preview['records'][0]['label']);
        $this->assertNotEmpty($preview['preview_token']);

        $executePayload = [
            'preview_token' => $preview['preview_token'],
            'confirm_count' => 1,
            'title' => 'Kontakt z leadem',
            'due_at' => $dueAt,
        ];
        $executionKey = (string) Str::uuid7();
        $result = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions', $executePayload, [
            'Idempotency-Key' => $executionKey,
        ])->assertOk()->assertJsonPath('total_count', 1)->assertJsonPath('success_count', 1)
            ->assertJsonPath('failure_count', 0)->json();
        $replay = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions', $executePayload, [
            'Idempotency-Key' => $executionKey,
        ])->assertOk()->json();
        $mismatchedReplay = [...$executePayload, 'title' => 'Inny payload'];
        $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions', $mismatchedReplay, [
            'Idempotency-Key' => $executionKey,
        ])->assertStatus(409);
        $this->assertSame($result, $replay);
        $this->assertSame(1, DB::table('sales_office_bulk_action_batches')->where('id', $result['batch_id'])->count());
        $this->assertSame(1, DB::table('sales_office_bulk_action_results')->where('batch_id', $result['batch_id'])->count());
        $this->assertSame(1, DB::table('audit_logs')->where('organization_id', $actor['organization_id'])
            ->where('action', 'sales_office_segment.bulk_action.record_succeeded')->count());
        $this->withSession($session)->getJson('/api/v1/sales/office-segments/bulk-action-reports/'.$result['batch_id'])
            ->assertOk()->assertJsonPath('success_count', 1);
    }

    public function test_office_bulk_preview_returns_422_when_lead_projection_has_no_display_label(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach (['sales_leads.view', 'sales_segments.view', 'sales_segment_actions.execute', 'sales_lead_tasks.manage'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $projection = new class implements SalesCrmLeadSegmentProjection
        {
            public function leads(string $sessionId, string $segmentId, int $page, int $perPage): array
            {
                return [
                    'data' => [[
                        'id' => (string) Str::uuid7(),
                        'first_name' => 'Brak',
                        'last_name' => 'Etykiety',
                        'status' => 'new',
                        'version' => 1,
                    ]],
                    'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => 1, 'last_page' => 1],
                ];
            }
        };
        $this->app->instance(SalesCrmLeadSegmentProjection::class, $projection);

        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->postJson('/api/v1/sales/office-segments/'.(string) Str::uuid7().'/bulk-actions/preview', [
                'action' => 'create_follow_up_task',
                'subject_type' => 'lead',
                'title' => 'Kontakt z leadem',
                'due_at' => now()->addDay()->toIso8601String(),
            ])->assertUnprocessable()
            ->assertJsonValidationErrors(['segment']);
    }

    public function test_office_student_segments_are_default_deny_while_authorized_lead_projection_remains_available(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        FoundationSchema::grant($actor['membership_id'], 'sales_leads.view', ['organization']);
        $session = ['auth_session_id' => $actor['session_id']];

        $this->withSession($session)->getJson('/api/v1/sales/office-segments?subject_type=student')->assertForbidden();
        $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.(string) Str::uuid7().'/bulk-actions/preview', [
            'action' => 'assign_student_owner', 'subject_type' => 'student', 'assigned_membership_id' => (string) Str::uuid7(),
        ])->assertForbidden();
        $this->withSession($session)->getJson('/api/v1/course-owner-members')->assertForbidden();
        $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.(string) Str::uuid7().'/bulk-actions/preview', [
            'action' => 'transition_course_stage', 'subject_type' => 'student', 'target_stage' => 'theory',
        ])->assertForbidden();
        $this->withSession($session)->getJson('/api/v1/sales/office-segments?subject_type=lead')
            ->assertOk()
            ->assertJsonPath('subject_type', 'lead')
            ->assertJsonPath('data', []);

        $this->assertSame(0, DB::table('membership_permissions')
            ->where('membership_id', $actor['membership_id'])
            ->whereIn('permission_code', ['crm_office_segments.view_students', 'crm_office_segments.manage_students', 'crm_office_segment_actions.execute_students'])
            ->where('granted', true)->count());
    }

    public function test_team_saved_views_are_separate_and_require_explicit_view_and_manage_grants(): void
    {
        $owner = FoundationSchema::actorWithSalesCrm();
        $ownerSession = ['auth_session_id' => $owner['session_id']];
        $this->withSession($ownerSession)->getJson('/api/v1/private-views/leads/team')->assertForbidden();
        $this->withSession($ownerSession)->putJson('/api/v1/private-views/leads/team', [
            'revision' => str_repeat('0', 64), 'items' => [],
        ])->assertForbidden();

        FoundationSchema::grant($owner['membership_id'], 'sales_leads.view', ['organization']);
        FoundationSchema::grant($owner['membership_id'], 'crm_saved_views.view_team', ['organization']);
        FoundationSchema::grant($owner['membership_id'], 'crm_saved_views.manage_team', ['organization']);
        $empty = $this->withSession($ownerSession)->getJson('/api/v1/private-views/leads/team')->assertOk()->json();
        $saved = $this->withSession($ownerSession)->putJson('/api/v1/private-views/leads/team', [
            'revision' => $empty['revision'],
            'items' => [['name' => 'Zaległe leady', 'filters' => ['followUpFilter' => 'overdue']]],
        ])->assertOk()->assertJsonCount(1, 'items')->json();
        $this->assertSame('Zaległe leady', $saved['items'][0]['name']);
        $this->assertArrayNotHasKey('created_by_membership_id', $saved['items'][0]);
        $this->withSession($ownerSession)->putJson('/api/v1/private-views/leads/team', [
            'revision' => $saved['revision'], 'items' => [['name' => 'Niedozwolony', 'filters' => ['sql' => '1=1']]],
        ])->assertUnprocessable();

        $private = $this->withSession($ownerSession)->getJson('/api/v1/private-views/leads')->assertOk()->json();
        $this->assertSame([], $private['items']);

        $memberMembership = FoundationSchema::member($owner['organization_id']);
        $memberUserId = DB::table('organization_memberships')->where('id', $memberMembership)->value('user_id');
        $memberSessionId = (string) Str::uuid7();
        DB::table('auth_sessions')->insert([
            'id' => $memberSessionId, 'user_id' => $memberUserId, 'organization_membership_id' => $memberMembership,
            'token_or_framework_session_hash' => hash('sha256', $memberSessionId), 'created_at' => now(),
        ]);
        FoundationSchema::grant($memberMembership, 'crm_saved_views.view_team', ['organization']);
        $memberSession = ['auth_session_id' => $memberSessionId];
        $this->withSession($memberSession)->getJson('/api/v1/private-views/leads/team')
            ->assertOk()->assertJsonPath('items.0.name', 'Zaległe leady');
        $this->withSession($memberSession)->putJson('/api/v1/private-views/leads/team', [
            'revision' => $saved['revision'], 'items' => [],
        ])->assertForbidden();
        $this->assertSame(0, DB::table('membership_permissions')
            ->where('membership_id', $memberMembership)
            ->where('permission_code', 'crm_saved_views.manage_team')
            ->where('granted', true)->count());
    }

    public function test_student_office_segment_definitions_are_persisted_versioned_private_and_audited(): void
    {
        $owner = FoundationSchema::actorWithSalesCrm();
        FoundationSchema::grant($owner['membership_id'], 'crm_office_segments.view_students', ['organization']);
        FoundationSchema::grant($owner['membership_id'], 'crm_office_segments.manage_students', ['organization']);
        $session = ['auth_session_id' => $owner['session_id']];

        $this->withSession($session)->getJson('/api/v1/sales/office-segments/saved?subject_type=student')->assertOk()->assertJsonPath('data', []);
        $created = $this->withSession($session)->postJson('/api/v1/sales/office-segments', [
            'subject_type' => 'student',
            'name' => 'Kursanci bez postępu',
            'filters' => ['no_progress' => true],
        ])->assertCreated()->assertJsonPath('subject_type', 'student')->assertJsonPath('version', 1)->json();

        $listed = $this->withSession($session)->getJson('/api/v1/sales/office-segments/saved?subject_type=student')
            ->assertOk()->assertJsonPath('data.0.id', $created['id'])->assertJsonPath('data.0.filters.no_progress', true)->json();
        $this->assertSame(2, $listed['revision']);
        $stored = DB::table('organization_settings')->where('organization_id', $owner['organization_id'])->value('preferences');
        $this->assertSame($created['id'], json_decode((string) $stored, true, 512, JSON_THROW_ON_ERROR)['office_segments']['student'][$created['id']]['id']);

        $updated = $this->withSession($session)->patchJson('/api/v1/sales/office-segments/'.$created['id'], [
            'name' => 'Kursanci bez jazd',
            'filters' => ['no_progress' => true, 'next_due_before' => '2027-01-31T23:59:59Z'],
        ], ['If-Match' => '"v1"'])->assertOk()->assertJsonPath('version', 2)->json();

        $this->withSession($session)->patchJson('/api/v1/sales/office-segments/'.$created['id'], [
            'name' => 'Nieaktualna wersja',
            'filters' => ['no_progress' => false],
        ], ['If-Match' => '"v1"'])->assertStatus(409);

        $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$created['id'].'/archive', [], [
            'If-Match' => '"v2"',
        ])->assertOk()->assertJsonPath('version', 3);
        $this->withSession($session)->getJson('/api/v1/sales/office-segments/saved?subject_type=student')
            ->assertOk()->assertJsonPath('data', []);

        $otherMembership = FoundationSchema::member($owner['organization_id']);
        $otherUserId = DB::table('organization_memberships')->where('id', $otherMembership)->value('user_id');
        $otherSessionId = (string) Str::uuid7();
        DB::table('auth_sessions')->insert([
            'id' => $otherSessionId,
            'user_id' => $otherUserId,
            'organization_membership_id' => $otherMembership,
            'token_or_framework_session_hash' => hash('sha256', $otherSessionId),
            'created_at' => now(),
        ]);
        FoundationSchema::grant($otherMembership, 'crm_office_segments.view_students', ['organization']);
        FoundationSchema::grant($otherMembership, 'crm_office_segments.manage_students', ['organization']);
        $otherSession = ['auth_session_id' => $otherSessionId];
        $this->withSession($otherSession)->getJson('/api/v1/sales/office-segments/saved?subject_type=student')
            ->assertOk()->assertJsonPath('data', []);
        $this->withSession($otherSession)->patchJson('/api/v1/sales/office-segments/'.$created['id'], [
            'name' => 'Nie moje', 'filters' => [],
        ], ['If-Match' => '"v3"'])->assertNotFound();

        $this->assertGreaterThanOrEqual(3, DB::table('audit_logs')->where('organization_id', $owner['organization_id'])
            ->where('action', 'organization.settings.updated')->count());
        $this->assertSame(2, $updated['version']);
    }

    public function test_student_segment_visibility_does_not_replace_underlying_student_and_course_grants(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        FoundationSchema::grant($actor['membership_id'], 'crm_office_segments.view_students', ['organization']);
        $session = ['auth_session_id' => $actor['session_id']];

        $this->withSession($session)->getJson('/api/v1/sales/office-segments/saved?subject_type=student')
            ->assertOk()->assertJsonPath('data', []);
        $this->withSession($session)->getJson('/api/v1/sales/office-segments?subject_type=student')
            ->assertForbidden();

        FoundationSchema::grant($actor['membership_id'], 'students.view', ['organization']);
        $this->withSession($session)->getJson('/api/v1/sales/office-segments?subject_type=student')
            ->assertForbidden();

        FoundationSchema::grant($actor['membership_id'], 'courses.view', ['organization']);
        $this->withSession($session)->getJson('/api/v1/sales/office-segments?subject_type=student')
            ->assertOk()->assertJsonPath('subject_type', 'student');
    }

    public function test_student_office_segment_management_is_default_deny(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        $session = ['auth_session_id' => $actor['session_id']];

        $this->withSession($session)->getJson('/api/v1/sales/office-segments/saved?subject_type=student')->assertForbidden();
        $this->withSession($session)->postJson('/api/v1/sales/office-segments', [
            'subject_type' => 'student', 'name' => 'Bez grantu', 'filters' => [],
        ])->assertForbidden();

        FoundationSchema::grant($actor['membership_id'], 'crm_office_segments.view_students', ['organization']);
        FoundationSchema::grant($actor['membership_id'], 'crm_office_segments.manage_students', ['organization']);
        $this->withSession($session)->postJson('/api/v1/sales/office-segments', [
            'subject_type' => 'student', 'name' => 'Wszyscy kursanci', 'filters' => [],
        ])->assertCreated()->assertJsonPath('filters', []);
    }

    public function test_office_lead_bulk_owner_assignment_and_status_transition_use_existing_domain_commands(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        $assigneeMembership = FoundationSchema::member($actor['organization_id']);
        foreach ([
            'sales_leads.view', 'sales_leads.create', 'sales_leads.assign',
            'sales_leads.transition', 'sales_segments.view', 'sales_segments.manage', 'sales_segment_actions.execute',
        ] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $service = app(SalesLeadService::class);
        $lead = $service->create($actor['session_id'], [
            'first_name' => 'Ala', 'last_name' => 'Bulk', 'phone' => '500333991', 'source_code' => 'office-bulk-domain',
        ], (string) Str::uuid7());
        $session = ['auth_session_id' => $actor['session_id']];
        $segment = $this->withSession($session)->postJson('/api/v1/sales/segments', [
            'name' => 'Lead bulk domain',
            'criteria' => ['source_code' => 'office-bulk-domain'],
        ], ['Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json();

        $assignment = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions/preview', [
            'action' => 'assign_lead_owner',
            'subject_type' => 'lead',
            'assigned_membership_id' => $assigneeMembership,
        ])->assertOk()->assertJsonPath('count', 1)->json();
        $assigned = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions', [
            'preview_token' => $assignment['preview_token'],
            'confirm_count' => 1,
            'assigned_membership_id' => $assigneeMembership,
        ], ['Idempotency-Key' => (string) Str::uuid7()])->assertOk()->assertJsonPath('success_count', 1)->json();
        $this->assertSame($assigneeMembership, DB::table('sales_leads')->where('id', $lead['id'])->value('assigned_membership_id'));

        $transition = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions/preview', [
            'action' => 'transition_lead_status',
            'subject_type' => 'lead',
            'target_status' => 'contacted',
        ])->assertOk()->assertJsonPath('count', 1)->json();
        $changed = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions', [
            'preview_token' => $transition['preview_token'],
            'confirm_count' => 1,
            'target_status' => 'contacted',
        ], ['Idempotency-Key' => (string) Str::uuid7()])->assertOk()->assertJsonPath('success_count', 1)->json();

        $this->assertSame('contacted', DB::table('sales_leads')->where('id', $lead['id'])->value('status'));
        $this->assertSame(2, DB::table('sales_office_bulk_action_batches')->whereIn('id', [$assigned['batch_id'], $changed['batch_id']])->count());
    }

    public function test_office_bulk_action_rejects_student_only_action_for_lead_segment(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach (['sales_leads.view', 'sales_leads.create', 'sales_segments.view', 'sales_segments.manage', 'courses.edit'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        app(SalesLeadService::class)->create($actor['session_id'], [
            'first_name' => 'Lead', 'last_name' => 'BezInstruktora', 'phone' => '500333661', 'source_code' => 'wrong-subject-action',
        ], (string) Str::uuid7());
        $session = ['auth_session_id' => $actor['session_id']];
        $segment = $this->withSession($session)->postJson('/api/v1/sales/segments', [
            'name' => 'Lead segment', 'criteria' => ['source_code' => 'wrong-subject-action'],
        ], ['Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json();
        $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions/preview', [
            'action' => 'assign_student_owner', 'subject_type' => 'lead', 'assigned_membership_id' => (string) Str::uuid7(),
        ])->assertUnprocessable()->assertJsonValidationErrors(['subject_type']);
    }

    public function test_office_lead_bulk_actions_require_an_explicit_execution_grant(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach (['sales_leads.view', 'sales_leads.create', 'sales_leads.assign', 'sales_segments.view', 'sales_segments.manage'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $lead = app(SalesLeadService::class)->create($actor['session_id'], [
            'first_name' => 'Bez', 'last_name' => 'Grantu', 'phone' => '500333759', 'source_code' => 'default-deny-bulk',
        ], (string) Str::uuid7());
        $session = ['auth_session_id' => $actor['session_id']];
        $segment = $this->withSession($session)->postJson('/api/v1/sales/segments', [
            'name' => 'Bez grantu akcji', 'criteria' => ['source_code' => 'default-deny-bulk'],
        ], ['Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json();

        $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions/preview', [
            'action' => 'assign_lead_owner',
            'subject_type' => 'lead',
            'assigned_membership_id' => FoundationSchema::member($actor['organization_id']),
            'selection_ids' => [$lead['id']],
        ])->assertForbidden();

        $this->assertSame(0, DB::table('sales_office_bulk_action_previews')->where('organization_id', $actor['organization_id'])->count());
        $this->assertSame(0, DB::table('sales_office_bulk_action_batches')->where('organization_id', $actor['organization_id'])->count());
    }

    public function test_office_bulk_lead_preview_contains_only_explicitly_selected_segment_members(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        $assignee = FoundationSchema::member($actor['organization_id']);
        foreach (['sales_leads.view', 'sales_leads.create', 'sales_leads.assign', 'sales_segments.view', 'sales_segments.manage', 'sales_segment_actions.execute'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $leads = app(SalesLeadService::class);
        $selected = $leads->create($actor['session_id'], [
            'first_name' => 'Wybrany', 'last_name' => 'Lead', 'phone' => '500333761', 'source_code' => 'explicit-selection',
        ], (string) Str::uuid7());
        $notSelected = $leads->create($actor['session_id'], [
            'first_name' => 'Pominięty', 'last_name' => 'Lead', 'phone' => '500333762', 'source_code' => 'explicit-selection',
        ], (string) Str::uuid7());
        $outside = $leads->create($actor['session_id'], [
            'first_name' => 'Poza', 'last_name' => 'Segmentem', 'phone' => '500333763', 'source_code' => 'not-in-explicit-selection',
        ], (string) Str::uuid7());
        $session = ['auth_session_id' => $actor['session_id']];
        $segment = $this->withSession($session)->postJson('/api/v1/sales/segments', [
            'name' => 'Jawny wybór leadów', 'criteria' => ['source_code' => 'explicit-selection'],
        ], ['Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json();

        $preview = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions/preview', [
            'action' => 'assign_lead_owner',
            'subject_type' => 'lead',
            'assigned_membership_id' => $assignee,
            'selection_ids' => [$selected['id']],
        ])->assertOk()->assertJsonPath('count', 1)->json();

        $this->assertSame([$selected['id']], array_column($preview['records'], 'id'));
        $this->assertNotContains($notSelected['id'], array_column($preview['records'], 'id'));
        $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions/preview', [
            'action' => 'assign_lead_owner',
            'subject_type' => 'lead',
            'assigned_membership_id' => $assignee,
            'selection_ids' => [$outside['id']],
        ])->assertUnprocessable();
    }

    public function test_office_bulk_action_persists_success_and_stale_record_conflict_independently(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        $assignee = FoundationSchema::member($actor['organization_id']);
        foreach (['sales_leads.view', 'sales_leads.create', 'sales_leads.assign', 'sales_segments.view', 'sales_segments.manage', 'sales_segment_actions.execute', 'sales_lead_tasks.view'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $leads = app(SalesLeadService::class);
        $first = $leads->create($actor['session_id'], ['first_name' => 'Pierwszy', 'last_name' => 'Częściowy', 'phone' => '500333771', 'source_code' => 'partial-office'], (string) Str::uuid7());
        $second = $leads->create($actor['session_id'], ['first_name' => 'Drugi', 'last_name' => 'Konflikt', 'phone' => '500333772', 'source_code' => 'partial-office'], (string) Str::uuid7());
        $session = ['auth_session_id' => $actor['session_id']];
        $segment = $this->withSession($session)->postJson('/api/v1/sales/segments', [
            'name' => 'Partial office batch', 'criteria' => ['source_code' => 'partial-office'],
        ], ['Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json();
        $preview = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions/preview', [
            'action' => 'assign_lead_owner', 'subject_type' => 'lead', 'assigned_membership_id' => $assignee,
        ])->assertOk()->assertJsonPath('count', 2)->json();
        DB::table('sales_leads')->where('id', $second['id'])->update(['version' => 2, 'updated_at' => now()]);
        $report = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions', [
            'preview_token' => $preview['preview_token'], 'confirm_count' => 2, 'assigned_membership_id' => $assignee,
        ], ['Idempotency-Key' => (string) Str::uuid7()])->assertOk()
            ->assertJsonPath('total_count', 2)->assertJsonPath('success_count', 1)->assertJsonPath('conflict_count', 1)->assertJsonPath('failure_count', 0)->json();
        $this->assertSame($assignee, DB::table('sales_leads')->where('id', $first['id'])->value('assigned_membership_id'));
        $this->assertNull(DB::table('sales_leads')->where('id', $second['id'])->value('assigned_membership_id'));
        $this->assertEqualsCanonicalizing(['success', 'conflict'], array_column($report['results'], 'status'));
        $this->assertSame(1, DB::table('sales_office_bulk_action_results')->where('batch_id', $report['batch_id'])->where('status', 'success')->count());
        $this->assertSame(1, DB::table('sales_office_bulk_action_results')->where('batch_id', $report['batch_id'])->where('status', 'conflict')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('organization_id', $actor['organization_id'])->where('action', 'sales_office_segment.bulk_action.record_succeeded')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('organization_id', $actor['organization_id'])->where('action', 'sales_office_segment.bulk_action.record_conflicted')->count());
    }

    public function test_office_bulk_course_stage_execution_rechecks_explicit_grant_after_preview(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach (['students.view', 'students.create', 'courses.view', 'courses.create', 'courses.edit', 'courses.stage.change', 'staff.create', 'crm_office_segments.view_students', 'crm_office_segments.manage_students', 'crm_office_segment_actions.execute_students'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $instructor = app(StaffService::class)->create($actor['session_id'], [
            'email' => 'stage.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
            'first_name' => 'Jan', 'last_name' => 'Etap', 'staff_type_codes' => ['Instructor'], 'category_ids' => [], 'location_ids' => [],
        ], (string) Str::uuid7());
        $student = app(StudentService::class)->create($actor['session_id'], [
            'first_name' => 'Kursant', 'last_name' => 'Zmiana Etapu', 'pesel' => '02070803628',
        ], (string) Str::uuid7());
        $course = app(CourseEnrollmentService::class)->create($actor['session_id'], $student['id'], [
            'training_type' => 'basic', 'driving_category_code' => 'B', 'pkk_number' => 'STAGE-'.str_replace('-', '', (string) Str::uuid7()),
            'started_at' => '2026-09-11T08:00:00+02:00', 'lead_instructor_id' => $instructor['id'],
        ], (string) Str::uuid7());
        $session = ['auth_session_id' => $actor['session_id']];
        $segment = $this->withSession($session)->postJson('/api/v1/sales/office-segments', [
            'subject_type' => 'student', 'name' => 'Kursanci do zmiany etapu', 'filters' => ['course_id' => $course['id']],
        ])->assertCreated()->json();
        $preview = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions/preview', [
            'action' => 'transition_course_stage', 'subject_type' => 'student', 'target_stage' => 'theory',
        ])->assertOk()->assertJsonPath('count', 1)->json();

        DB::table('membership_permissions')
            ->where('membership_id', $actor['membership_id'])
            ->where('permission_code', 'courses.stage.change')
            ->update(['granted' => false]);

        $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions', [
            'preview_token' => $preview['preview_token'], 'confirm_count' => 1, 'target_stage' => 'theory',
        ], ['Idempotency-Key' => (string) Str::uuid7()])->assertForbidden();

        $this->assertSame(1, (int) DB::table('course_enrollments')->where('id', $course['id'])->value('version'));
        $this->assertSame(0, DB::table('sales_office_bulk_action_batches')->where('organization_id', $actor['organization_id'])->count());
        $this->assertSame(0, DB::table('sales_office_bulk_action_results')->where('organization_id', $actor['organization_id'])->count());
    }

    public function test_student_segment_status_uses_course_lifecycle_and_stage_uses_training_stage_independently(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach (['students.view', 'students.create', 'courses.view', 'courses.create', 'courses.edit', 'courses.stage.change', 'courses.cancel', 'staff.create', 'crm_office_segments.view_students', 'crm_office_segments.manage_students'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $instructor = app(StaffService::class)->create($actor['session_id'], [
            'email' => 'segment-status.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
            'first_name' => 'Instruktor', 'last_name' => 'Status', 'staff_type_codes' => ['Instructor'], 'category_ids' => [], 'location_ids' => [],
        ], (string) Str::uuid7());
        $courses = app(CourseEnrollmentService::class);
        $students = app(StudentService::class);
        $activeStudent = $students->create($actor['session_id'], [
            'first_name' => 'Kursant', 'last_name' => 'Aktywny', 'birth_date' => '1990-01-01', 'no_pesel' => true,
        ], (string) Str::uuid7());
        $cancelledStudent = $students->create($actor['session_id'], [
            'first_name' => 'Kursant', 'last_name' => 'Anulowany', 'birth_date' => '1991-01-01', 'no_pesel' => true,
        ], (string) Str::uuid7());
        $activeCourse = $courses->create($actor['session_id'], $activeStudent['id'], [
            'training_type' => 'basic', 'driving_category_code' => 'B', 'pkk_number' => 'SEGMENT-ACTIVE-'.str_replace('-', '', (string) Str::uuid7()),
            'started_at' => '2026-09-11T08:00:00+02:00', 'lead_instructor_id' => $instructor['id'],
        ], (string) Str::uuid7());
        $cancelledCourse = $courses->create($actor['session_id'], $cancelledStudent['id'], [
            'training_type' => 'basic', 'driving_category_code' => 'B', 'pkk_number' => 'SEGMENT-CANCELLED-'.str_replace('-', '', (string) Str::uuid7()),
            'started_at' => '2026-09-12T08:00:00+02:00', 'lead_instructor_id' => $instructor['id'],
        ], (string) Str::uuid7());
        $courses->changeStage($actor['session_id'], $activeCourse['id'], 'practice', 'Próba filtra etapu', (string) Str::uuid7(), '"v1"');
        $courses->cancel($actor['session_id'], $cancelledCourse['id'], 'Próba filtra statusu', (string) Str::uuid7(), '"v1"');

        $session = ['auth_session_id' => $actor['session_id']];
        $activeSegment = $this->withSession($session)->postJson('/api/v1/sales/office-segments', [
            'subject_type' => 'student', 'name' => 'Aktywni na praktyce',
            'filters' => ['status' => ['active'], 'stage' => 'practice'],
        ])->assertCreated()->json();
        $activeResults = $this->withSession($session)->getJson('/api/v1/sales/office-segments?subject_type=student&saved_segment_id='.$activeSegment['id'])
            ->assertOk()->assertJsonPath('meta.total', 1)->json('data');
        $this->assertSame($activeCourse['id'], $activeResults[0]['course_id']);

        $cancelledSegment = $this->withSession($session)->postJson('/api/v1/sales/office-segments', [
            'subject_type' => 'student', 'name' => 'Anulowane kursy',
            'filters' => ['status' => ['cancelled']],
        ])->assertCreated()->json();
        $cancelledResults = $this->withSession($session)->getJson('/api/v1/sales/office-segments?subject_type=student&saved_segment_id='.$cancelledSegment['id'])
            ->assertOk()->assertJsonPath('meta.total', 1)->json('data');
        $this->assertSame($cancelledCourse['id'], $cancelledResults[0]['course_id']);
    }

    public function test_student_all_segment_bulk_owner_assignment_recovers_interrupted_running_batch_over_250_courses(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach (['students.view', 'students.create', 'courses.view', 'courses.create', 'courses.edit', 'staff.create', 'staff.view', 'crm_office_segments.view_students', 'crm_office_segments.manage_students', 'crm_office_segment_actions.execute_students'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $targetOwnerMembershipId = FoundationSchema::member($actor['organization_id']);
        $instructor = app(StaffService::class)->create($actor['session_id'], [
            'email' => 'all-segment-student.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
            'first_name' => 'Instruktor', 'last_name' => 'PartiaKursantów', 'staff_type_codes' => ['Instructor'], 'category_ids' => [], 'location_ids' => [],
        ], (string) Str::uuid7());
        $students = app(StudentService::class);
        $courses = app(CourseEnrollmentService::class);
        $courseIds = [];
        for ($index = 0; $index < 251; $index++) {
            $student = $students->create($actor['session_id'], [
                'first_name' => 'Kursant',
                'last_name' => 'Partia '.$index,
                'birth_date' => '1990-01-01',
                'no_pesel' => true,
            ], (string) Str::uuid7());
            $course = $courses->create($actor['session_id'], $student['id'], [
                'training_type' => 'basic',
                'driving_category_code' => 'B',
                'pkk_number' => 'OFFICE-ALL-'.str_replace('-', '', (string) Str::uuid7()),
                'started_at' => '2026-09-11T08:00:00+02:00',
                'lead_instructor_id' => $instructor['id'],
            ], (string) Str::uuid7());
            $courseIds[] = $course['id'];
        }

        $session = ['auth_session_id' => $actor['session_id']];
        $segment = $this->withSession($session)->postJson('/api/v1/sales/office-segments', [
            'subject_type' => 'student',
            'name' => 'Pełny segment kursantów 251',
            'filters' => [],
        ])->assertCreated()->json();
        $preview = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions/preview', [
            'action' => 'assign_student_owner',
            'subject_type' => 'student',
            'assigned_membership_id' => $targetOwnerMembershipId,
            'selection_mode' => 'all_segment',
        ])->assertOk()
            ->assertJsonPath('count', 251)
            ->assertJsonPath('selection.total', 251)
            ->assertJsonPath('selection.per_page', 50)
            ->assertJsonPath('selection.last_page', 6)
            ->json();

        $report = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions', [
            'preview_token' => $preview['preview_token'],
            'confirm_count' => 251,
            'assigned_membership_id' => $targetOwnerMembershipId,
        ], ['Idempotency-Key' => (string) Str::uuid7()])->assertOk()
            ->assertJsonPath('total_count', 251)
            ->assertJsonPath('success_count', 50)
            ->assertJsonPath('status', 'paused')
            ->assertJsonPath('processed_count', 50)
            ->assertJsonPath('remaining_count', 201)
            ->assertJsonCount(50, 'results')
            ->json();

        $resumed = null;
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $resumed = $this->withSession($session)->postJson('/api/v1/sales/office-segments/bulk-action-reports/'.$report['batch_id'].'/resume')
                ->assertOk()->json();
            if ($resumed['status'] === 'completed') {
                break;
            }
        }

        $this->assertNotNull($resumed);
        $this->assertSame(251, $resumed['total_count']);
        $this->assertSame(251, $resumed['success_count']);
        $this->assertSame('completed', $resumed['status']);
        $this->assertSame(251, $resumed['processed_count']);
        $this->assertSame(0, $resumed['remaining_count']);
        $this->assertCount(251, $resumed['results']);
        $this->assertSame(251, DB::table('sales_office_bulk_action_results')->where('batch_id', $report['batch_id'])->count());
        $this->assertSame(251, DB::table('course_enrollments')->whereIn('id', $courseIds)->where('owner_membership_id', $targetOwnerMembershipId)->count());
        $this->assertSame(251, DB::table('course_enrollments')->whereIn('id', $courseIds)->where('lead_instructor_id', $instructor['id'])->count());
        $this->assertSame(251, DB::table('audit_logs')->where('organization_id', $actor['organization_id'])
            ->where('action', 'sales_office_segment.bulk_action.record_succeeded')->count());
        $this->assertSame(1, DB::table('sales_office_bulk_action_batches')->where('id', $report['batch_id'])->count());
    }

    public function test_office_bulk_student_owner_assignment_uses_versioned_course_update_and_audit(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach (['students.view', 'students.create', 'courses.view', 'courses.create', 'courses.edit', 'staff.create', 'staff.view', 'crm_office_segments.view_students', 'crm_office_segments.manage_students', 'crm_office_segment_actions.execute_students'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $instructorService = app(StaffService::class);
        $currentInstructor = $instructorService->create($actor['session_id'], [
            'email' => 'current.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
            'first_name' => 'Jan', 'last_name' => 'Obecny', 'staff_type_codes' => ['Instructor'], 'category_ids' => [], 'location_ids' => [],
        ], (string) Str::uuid7());
        $nextInstructor = $instructorService->create($actor['session_id'], [
            'email' => 'next.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
            'first_name' => 'Anna', 'last_name' => 'Nowa', 'staff_type_codes' => ['Instructor'], 'category_ids' => [], 'location_ids' => [],
        ], (string) Str::uuid7());
        $student = app(StudentService::class)->create($actor['session_id'], [
            'first_name' => 'Kursant', 'last_name' => 'Opiekun', 'pesel' => '02070803628',
        ], (string) Str::uuid7());
        $course = app(CourseEnrollmentService::class)->create($actor['session_id'], $student['id'], [
            'training_type' => 'basic', 'driving_category_code' => 'B', 'pkk_number' => 'OWNER-'.str_replace('-', '', (string) Str::uuid7()),
            'started_at' => '2026-09-11T08:00:00+02:00', 'lead_instructor_id' => $currentInstructor['id'],
        ], (string) Str::uuid7());
        $session = ['auth_session_id' => $actor['session_id']];
        $ownerMembershipId = FoundationSchema::member($actor['organization_id']);
        $this->withSession($session)->getJson('/api/v1/course-owner-members')
            ->assertOk()->assertJsonFragment(['id' => $ownerMembershipId]);
        $segment = $this->withSession($session)->postJson('/api/v1/sales/office-segments', [
            'subject_type' => 'student', 'name' => 'Kursanci do zmiany opiekuna', 'filters' => ['course_id' => $course['id']],
        ])->assertCreated()->json();
        $preview = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions/preview', [
            'action' => 'assign_student_owner', 'subject_type' => 'student', 'assigned_membership_id' => $ownerMembershipId,
        ])->assertOk()->assertJsonPath('count', 1)->json();
        $report = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions', [
            'preview_token' => $preview['preview_token'], 'confirm_count' => 1, 'assigned_membership_id' => $ownerMembershipId,
        ], ['Idempotency-Key' => (string) Str::uuid7()])->assertOk()->assertJsonPath('success_count', 1)->json();
        $this->assertSame($ownerMembershipId, DB::table('course_enrollments')->where('id', $course['id'])->value('owner_membership_id'));
        $this->assertSame($currentInstructor['id'], DB::table('course_enrollments')->where('id', $course['id'])->value('lead_instructor_id'));
        $this->assertSame(2, (int) DB::table('course_enrollments')->where('id', $course['id'])->value('version'));
        $this->assertSame(1, DB::table('sales_office_bulk_action_results')->where('batch_id', $report['batch_id'])->where('status', 'success')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('organization_id', $actor['organization_id'])->where('action', 'sales_office_segment.bulk_action.record_succeeded')->count());
        $this->assertSame($ownerMembershipId, app(CourseEnrollmentService::class)->get($actor['session_id'], $course['id'])['owner_membership_id']);
        // Student-only operators can read and control their own batch without a
        // sales_lead_tasks.view grant; access follows the batch subject's domain.
        $this->withSession($session)->getJson('/api/v1/sales/office-segments/bulk-action-reports/'.$report['batch_id'])
            ->assertOk()->assertJsonPath('subject_type', 'student');
        DB::table('sales_office_bulk_action_batches')->where('id', $report['batch_id'])->update([
            'status' => 'paused', 'next_offset' => 0, 'completed_at' => null, 'stop_requested_at' => null,
        ]);
        $this->withSession($session)->postJson('/api/v1/sales/office-segments/bulk-action-reports/'.$report['batch_id'].'/pause')
            ->assertOk()->assertJsonPath('status', 'paused')->assertJsonPath('stop_requested', true);
        $this->withSession($session)->postJson('/api/v1/sales/office-segments/bulk-action-reports/'.$report['batch_id'].'/resume')
            ->assertOk()->assertJsonPath('status', 'completed')->assertJsonPath('processed_count', 1);
        $foreignOrganization = FoundationSchema::actorWithSalesCrm();
        $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions/preview', [
            'action' => 'assign_student_owner', 'subject_type' => 'student',
            'assigned_membership_id' => $foreignOrganization['membership_id'],
        ])->assertUnprocessable()->assertJsonValidationErrors(['assigned_membership_id']);
    }

    public function test_office_student_owner_bulk_action_records_stale_course_snapshot_as_conflict(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach (['students.view', 'students.create', 'courses.view', 'courses.create', 'courses.edit', 'staff.create', 'staff.view', 'crm_office_segments.view_students', 'crm_office_segments.manage_students', 'crm_office_segment_actions.execute_students'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $instructor = app(StaffService::class)->create($actor['session_id'], [
            'email' => 'stale-owner.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
            'first_name' => 'Instruktor', 'last_name' => 'BezZmian', 'staff_type_codes' => ['Instructor'], 'category_ids' => [], 'location_ids' => [],
        ], (string) Str::uuid7());
        $courseIds = [];
        for ($index = 0; $index < 2; $index++) {
            $student = app(StudentService::class)->create($actor['session_id'], [
                'first_name' => 'Kursant', 'last_name' => 'Konflikt '.$index,
                'birth_date' => '1990-01-01', 'no_pesel' => true,
            ], (string) Str::uuid7());
            $course = app(CourseEnrollmentService::class)->create($actor['session_id'], $student['id'], [
                'training_type' => 'basic', 'driving_category_code' => 'B',
                'pkk_number' => 'STALE-OWNER-'.str_replace('-', '', (string) Str::uuid7()),
                'started_at' => '2026-09-11T08:00:00+02:00', 'lead_instructor_id' => $instructor['id'],
            ], (string) Str::uuid7());
            $courseIds[] = $course['id'];
        }

        $session = ['auth_session_id' => $actor['session_id']];
        $ownerMembershipId = FoundationSchema::member($actor['organization_id']);
        $segment = $this->withSession($session)->postJson('/api/v1/sales/office-segments', [
            'subject_type' => 'student', 'name' => 'Właściciel z kontrolą wersji', 'filters' => [],
        ])->assertCreated()->json();
        $preview = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions/preview', [
            'action' => 'assign_student_owner', 'subject_type' => 'student', 'assigned_membership_id' => $ownerMembershipId,
        ])->assertOk()->assertJsonPath('count', 2)->json();

        // Simulate a legitimate concurrent edit after preview. Going through
        // CourseEnrollmentService preserves the lifecycle-history invariant;
        // a raw version increment would be rejected by the PostgreSQL guard.
        app(CourseEnrollmentService::class)->update(
            $actor['session_id'],
            $courseIds[1],
            ['owner_membership_id' => $actor['membership_id']],
            (string) Str::uuid7(),
            '"v1"',
        );
        $report = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions', [
            'preview_token' => $preview['preview_token'], 'confirm_count' => 2, 'assigned_membership_id' => $ownerMembershipId,
        ], ['Idempotency-Key' => (string) Str::uuid7()])->assertOk()
            ->assertJsonPath('total_count', 2)
            ->assertJsonPath('success_count', 1)
            ->assertJsonPath('conflict_count', 1)
            ->assertJsonPath('failure_count', 0)
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('processed_count', 2)
            ->json();

        $this->assertSame($ownerMembershipId, DB::table('course_enrollments')->where('id', $courseIds[0])->value('owner_membership_id'));
        $this->assertSame($actor['membership_id'], DB::table('course_enrollments')->where('id', $courseIds[1])->value('owner_membership_id'));
        $this->assertSame(2, DB::table('course_enrollments')->whereIn('id', $courseIds)->where('lead_instructor_id', $instructor['id'])->count());
        $this->assertEqualsCanonicalizing(['success', 'conflict'], array_column($report['results'], 'status'));
        $this->assertSame(1, DB::table('audit_logs')->where('organization_id', $actor['organization_id'])->where('action', 'sales_office_segment.bulk_action.record_succeeded')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('organization_id', $actor['organization_id'])->where('action', 'sales_office_segment.bulk_action.record_conflicted')->count());
    }

    public function test_student_owner_picker_and_bulk_preview_require_explicit_staff_visibility(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach (['students.view', 'students.create', 'courses.view', 'courses.create', 'courses.edit', 'staff.create', 'crm_office_segments.view_students', 'crm_office_segments.manage_students', 'crm_office_segment_actions.execute_students'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $instructor = app(StaffService::class)->create($actor['session_id'], [
            'email' => 'visibility.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
            'first_name' => 'Instruktor', 'last_name' => 'Widoczny', 'staff_type_codes' => ['Instructor'], 'category_ids' => [], 'location_ids' => [],
        ], (string) Str::uuid7());
        $student = app(StudentService::class)->create($actor['session_id'], [
            'first_name' => 'Kursant', 'last_name' => 'BezWidocznosci', 'pesel' => '02070803628',
        ], (string) Str::uuid7());
        $course = app(CourseEnrollmentService::class)->create($actor['session_id'], $student['id'], [
            'training_type' => 'basic', 'driving_category_code' => 'B', 'pkk_number' => 'STAFF-VIEW-'.str_replace('-', '', (string) Str::uuid7()),
            'started_at' => '2026-09-11T08:00:00+02:00', 'lead_instructor_id' => $instructor['id'],
        ], (string) Str::uuid7());
        $ownerMembershipId = FoundationSchema::member($actor['organization_id']);
        $session = ['auth_session_id' => $actor['session_id']];
        $segment = $this->withSession($session)->postJson('/api/v1/sales/office-segments', [
            'subject_type' => 'student', 'name' => 'Brak grantu widoczności pracowników', 'filters' => ['course_id' => $course['id']],
        ])->assertCreated()->json();

        // actorWithSalesCrm() starts from the Owner template. Explicitly deny staff.view
        // and remove its scope so this test really exercises default-deny rather than
        // inheriting the owner's pre-existing grant.
        DB::table('membership_permissions')
            ->where('membership_id', $actor['membership_id'])
            ->where('permission_code', 'staff.view')
            ->update(['granted' => false]);
        DB::table('membership_permission_scopes')
            ->where('membership_id', $actor['membership_id'])
            ->where('permission_code', 'staff.view')
            ->delete();
        $this->assertSame(0, DB::table('membership_permissions')
            ->where('membership_id', $actor['membership_id'])
            ->where('permission_code', 'staff.view')
            ->where('granted', true)->count());

        $this->withSession($session)->getJson('/api/v1/course-owner-members')->assertForbidden();
        $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions/preview', [
            'action' => 'assign_student_owner', 'subject_type' => 'student', 'assigned_membership_id' => $ownerMembershipId,
        ])->assertForbidden();

        FoundationSchema::grant($actor['membership_id'], 'staff.view', ['organization']);
        $this->withSession($session)->getJson('/api/v1/course-owner-members')
            ->assertOk()->assertJsonFragment(['id' => $ownerMembershipId]);
        $preview = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions/preview', [
            'action' => 'assign_student_owner', 'subject_type' => 'student', 'assigned_membership_id' => $ownerMembershipId,
        ])->assertOk()->assertJsonPath('count', 1)->json();

        DB::table('membership_permissions')
            ->where('membership_id', $actor['membership_id'])
            ->where('permission_code', 'staff.view')
            ->update(['granted' => false]);
        DB::table('membership_permission_scopes')
            ->where('membership_id', $actor['membership_id'])
            ->where('permission_code', 'staff.view')
            ->delete();
        $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions', [
            'preview_token' => $preview['preview_token'], 'confirm_count' => 1, 'assigned_membership_id' => $ownerMembershipId,
        ], ['Idempotency-Key' => (string) Str::uuid7()])->assertForbidden();
        $this->assertSame(0, DB::table('sales_office_bulk_action_batches')->where('organization_id', $actor['organization_id'])->count());
        $this->assertNull(DB::table('course_enrollments')->where('id', $course['id'])->value('owner_membership_id'));

        FoundationSchema::grant($actor['membership_id'], 'staff.view', ['organization']);
        $report = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions', [
            'preview_token' => $preview['preview_token'], 'confirm_count' => 1, 'assigned_membership_id' => $ownerMembershipId,
        ], ['Idempotency-Key' => (string) Str::uuid7()])->assertOk()->assertJsonPath('success_count', 1)->json();
        DB::table('sales_office_bulk_action_batches')->where('id', $report['batch_id'])->update([
            'status' => 'paused', 'next_offset' => 0, 'completed_at' => null, 'stop_requested_at' => null,
        ]);
        DB::table('membership_permissions')
            ->where('membership_id', $actor['membership_id'])
            ->where('permission_code', 'staff.view')
            ->update(['granted' => false]);
        DB::table('membership_permission_scopes')
            ->where('membership_id', $actor['membership_id'])
            ->where('permission_code', 'staff.view')
            ->delete();
        $this->withSession($session)->postJson('/api/v1/sales/office-segments/bulk-action-reports/'.$report['batch_id'].'/resume')
            ->assertForbidden();
        $this->assertSame($ownerMembershipId, DB::table('course_enrollments')->where('id', $course['id'])->value('owner_membership_id'));
        $this->assertSame(1, DB::table('sales_office_bulk_action_results')->where('batch_id', $report['batch_id'])->count());
    }

    public function test_office_bulk_idempotency_key_is_organization_scoped_and_actor_replay_conflicts_without_leaking_report(): void
    {
        $owner = FoundationSchema::actorWithSalesCrm();
        $memberMembership = FoundationSchema::member($owner['organization_id']);
        $memberUserId = DB::table('organization_memberships')->where('id', $memberMembership)->value('user_id');
        $memberSessionId = (string) Str::uuid7();
        DB::table('auth_sessions')->insert([
            'id' => $memberSessionId,
            'user_id' => $memberUserId,
            'organization_membership_id' => $memberMembership,
            'token_or_framework_session_hash' => hash('sha256', $memberSessionId),
            'created_at' => now(),
        ]);

        foreach ([
            $owner['membership_id'] => $owner['session_id'],
            $memberMembership => $memberSessionId,
        ] as $membershipId => $sessionId) {
            foreach (['sales_leads.view', 'sales_leads.create', 'sales_segments.view', 'sales_segments.manage', 'sales_segment_actions.execute', 'sales_lead_tasks.view', 'sales_lead_tasks.manage'] as $permission) {
                FoundationSchema::grant((string) $membershipId, $permission, ['organization']);
            }
        }

        $leadService = app(SalesLeadService::class);
        $ownerLead = $leadService->create($owner['session_id'], [
            'first_name' => 'Właściciel', 'last_name' => 'Partii', 'phone' => '500333881', 'source_code' => 'owner-idempotency',
        ], (string) Str::uuid7());
        $memberLead = $leadService->create($memberSessionId, [
            'first_name' => 'Członek', 'last_name' => 'Partii', 'phone' => '500333882', 'source_code' => 'member-idempotency',
        ], (string) Str::uuid7());

        $ownerSession = ['auth_session_id' => $owner['session_id']];
        $memberSession = ['auth_session_id' => $memberSessionId];
        $ownerSegment = $this->withSession($ownerSession)->postJson('/api/v1/sales/segments', [
            'name' => 'Owner idempotency segment', 'criteria' => ['source_code' => 'owner-idempotency'],
        ], ['Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json();
        $memberSegment = $this->withSession($memberSession)->postJson('/api/v1/sales/segments', [
            'name' => 'Member idempotency segment', 'criteria' => ['source_code' => 'member-idempotency'],
        ], ['Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json();

        $ownerPreview = $this->withSession($ownerSession)->postJson('/api/v1/sales/office-segments/'.$ownerSegment['id'].'/bulk-actions/preview', [
            'action' => 'create_follow_up_task', 'subject_type' => 'lead',
            'title' => 'Kontakt właściciela', 'due_at' => now()->addDay()->toIso8601String(),
        ])->assertOk()->json();
        $memberPreview = $this->withSession($memberSession)->postJson('/api/v1/sales/office-segments/'.$memberSegment['id'].'/bulk-actions/preview', [
            'action' => 'create_follow_up_task', 'subject_type' => 'lead',
            'title' => 'Kontakt członka', 'due_at' => now()->addDay()->toIso8601String(),
        ])->assertOk()->json();

        $sharedKey = (string) Str::uuid7();
        $ownerPayload = [
            'preview_token' => $ownerPreview['preview_token'], 'confirm_count' => 1,
            'title' => 'Kontakt właściciela', 'due_at' => $ownerPreview['effect']['due_at'],
        ];
        $memberPayload = [
            'preview_token' => $memberPreview['preview_token'], 'confirm_count' => 1,
            'title' => 'Kontakt członka', 'due_at' => $memberPreview['effect']['due_at'],
        ];

        $this->withSession($ownerSession)->postJson('/api/v1/sales/office-segments/'.$ownerSegment['id'].'/bulk-actions', $ownerPayload, [
            'Idempotency-Key' => $sharedKey,
        ])->assertOk()->assertJsonPath('success_count', 1);

        $this->withSession($memberSession)->postJson('/api/v1/sales/office-segments/'.$memberSegment['id'].'/bulk-actions', $memberPayload, [
            'Idempotency-Key' => $sharedKey,
        ])->assertStatus(409);

        $this->assertSame(1, DB::table('sales_office_bulk_action_batches')->where('organization_id', $owner['organization_id'])->count());
        $this->assertSame(1, DB::table('sales_lead_tasks')->where('organization_id', $owner['organization_id'])->count());
        $this->assertNotSame($ownerLead['id'], $memberLead['id']);
    }

    public function test_office_student_bulk_course_status_actions_cancel_and_restore_with_mixed_results(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach (['students.view', 'students.create', 'courses.view', 'courses.create', 'courses.edit', 'courses.cancel', 'courses.restore', 'staff.create', 'crm_office_segments.view_students', 'crm_office_segments.manage_students', 'crm_office_segment_actions.execute_students'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $instructor = app(StaffService::class)->create($actor['session_id'], [
            'email' => 'bulk-course-status.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
            'first_name' => 'Instruktor', 'last_name' => 'StatusMasowy', 'staff_type_codes' => ['Instructor'], 'category_ids' => [], 'location_ids' => [],
        ], (string) Str::uuid7());
        $courses = app(CourseEnrollmentService::class);
        $courseIds = [];
        for ($index = 0; $index < 2; $index++) {
            $student = app(StudentService::class)->create($actor['session_id'], [
                'first_name' => 'Kursant', 'last_name' => 'StatusMasowy'.$index, 'birth_date' => '1990-01-01', 'no_pesel' => true,
            ], (string) Str::uuid7());
            $course = $courses->create($actor['session_id'], $student['id'], [
                'training_type' => 'basic', 'driving_category_code' => 'B',
                'pkk_number' => 'BULK-STATUS-'.str_replace('-', '', (string) Str::uuid7()),
                'started_at' => '2026-09-11T08:00:00+02:00', 'lead_instructor_id' => $instructor['id'],
            ], (string) Str::uuid7());
            $courseIds[] = $course['id'];
        }
        $courses->cancel($actor['session_id'], $courseIds[1], 'Anulowanie przed podglądem', (string) Str::uuid7(), '"v1"');

        $session = ['auth_session_id' => $actor['session_id']];
        $segment = $this->withSession($session)->postJson('/api/v1/sales/office-segments', [
            'subject_type' => 'student', 'name' => 'Statusy kursów do masowej zmiany', 'filters' => [],
        ])->assertCreated()->json();

        $cancelPreview = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions/preview', [
            'action' => 'cancel_course', 'subject_type' => 'student', 'selection_mode' => 'all_segment',
            'reason' => 'Masowe anulowanie po weryfikacji biura',
        ])->assertOk()->assertJsonPath('count', 2)->json();
        $cancelReport = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions', [
            'preview_token' => $cancelPreview['preview_token'], 'confirm_count' => 2,
            'reason' => 'Masowe anulowanie po weryfikacji biura',
        ], ['Idempotency-Key' => (string) Str::uuid7()])->assertOk()
            ->assertJsonPath('total_count', 2)
            ->assertJsonPath('success_count', 1)
            ->assertJsonPath('conflict_count', 1)
            ->assertJsonPath('status', 'completed')
            ->json();

        $this->assertNotNull(DB::table('course_enrollments')->where('id', $courseIds[0])->value('cancelled_at'));
        $this->assertNotNull(DB::table('course_enrollments')->where('id', $courseIds[1])->value('cancelled_at'));
        $this->assertEqualsCanonicalizing(['success', 'conflict'], array_column($cancelReport['results'], 'status'));

        $restorePreview = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions/preview', [
            'action' => 'restore_course', 'subject_type' => 'student', 'selection_mode' => 'all_segment',
        ])->assertOk()->assertJsonPath('count', 2)->json();
        $restoreReport = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions', [
            'preview_token' => $restorePreview['preview_token'], 'confirm_count' => 2,
        ], ['Idempotency-Key' => (string) Str::uuid7()])->assertOk()
            ->assertJsonPath('total_count', 2)
            ->assertJsonPath('success_count', 2)
            ->assertJsonPath('conflict_count', 0)
            ->assertJsonPath('status', 'completed')
            ->json();

        foreach ($courseIds as $courseId) {
            $this->assertNull(DB::table('course_enrollments')->where('id', $courseId)->value('cancelled_at'));
        }
        $this->assertCount(2, $restoreReport['results']);
        $this->assertSame(2, DB::table('audit_logs')->where('organization_id', $actor['organization_id'])->where('action', 'course.cancelled')->count());
        $this->assertSame(2, DB::table('audit_logs')->where('organization_id', $actor['organization_id'])->where('action', 'course.restored')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('organization_id', $actor['organization_id'])->where('action', 'sales_office_segment.bulk_action.record_conflicted')->count());

        $deniedPreview = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions/preview', [
            'action' => 'cancel_course', 'subject_type' => 'student', 'selection_mode' => 'all_segment',
            'reason' => 'Grant ma być sprawdzony ponownie',
        ])->assertOk()->json();
        DB::table('membership_permissions')
            ->where('membership_id', $actor['membership_id'])
            ->where('permission_code', 'courses.cancel')
            ->update(['granted' => false]);
        $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions/preview', [
            'action' => 'cancel_course', 'subject_type' => 'student', 'selection_mode' => 'all_segment',
            'reason' => 'Brak grantu ma blokować także podgląd',
        ])->assertForbidden();
        $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions', [
            'preview_token' => $deniedPreview['preview_token'], 'confirm_count' => 2,
            'reason' => 'Grant ma być sprawdzony ponownie',
        ], ['Idempotency-Key' => (string) Str::uuid7()])->assertForbidden();
        foreach ($courseIds as $courseId) {
            $this->assertNull(DB::table('course_enrollments')->where('id', $courseId)->value('cancelled_at'));
        }
        $this->assertSame(2, DB::table('sales_office_bulk_action_batches')->where('organization_id', $actor['organization_id'])->count());
    }

    public function test_office_bulk_student_record_owner_is_independent_of_course_enrollments_and_default_deny(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        $assignee = FoundationSchema::member($actor['organization_id']);
        foreach (['students.view', 'students.create', 'courses.view', 'courses.create', 'staff.create', 'staff.view',
            'crm_office_segments.view_students', 'crm_office_segments.manage_students', 'crm_office_segment_actions.execute_students'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $session = ['auth_session_id' => $actor['session_id']];
        $students = app(StudentService::class);
        $withoutCourse = $students->create($actor['session_id'], [
            'first_name' => 'Bez', 'last_name' => 'Zapisu', 'birth_date' => '1990-01-01', 'no_pesel' => true,
        ], (string) Str::uuid7());
        $instructor = app(StaffService::class)->create($actor['session_id'], [
            'email' => 'student-record-owner.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
            'first_name' => 'Instruktor', 'last_name' => 'Wielokrotny', 'staff_type_codes' => ['Instructor'], 'category_ids' => [], 'location_ids' => [],
        ], (string) Str::uuid7());
        $withCourses = $students->create($actor['session_id'], [
            'first_name' => 'Wiele', 'last_name' => 'Zapisow', 'birth_date' => '1990-01-01', 'no_pesel' => true,
        ], (string) Str::uuid7());
        $courses = app(CourseEnrollmentService::class);
        foreach (['B', 'B'] as $index => $category) {
            $courses->create($actor['session_id'], $withCourses['id'], [
                'training_type' => 'basic', 'driving_category_code' => $category,
                'pkk_number' => 'STUDENT-OWNER-'.str_replace('-', '', (string) Str::uuid7()),
                'started_at' => '2026-09-11T08:00:00+02:00', 'lead_instructor_id' => $instructor['id'],
            ], (string) Str::uuid7());
        }
        $segment = $this->withSession($session)->postJson('/api/v1/sales/office-segments', [
            'subject_type' => 'student', 'name' => 'Właściciel rekordu kursanta', 'filters' => [],
        ])->assertCreated()->json();

        $payload = ['action' => 'assign_student_record_owner', 'subject_type' => 'student', 'selection_mode' => 'all_segment', 'assigned_membership_id' => $assignee];
        $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions/preview', $payload)
            ->assertForbidden();
        FoundationSchema::grant($actor['membership_id'], 'students.owner.assign', ['organization']);
        $preview = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions/preview', $payload)
            ->assertOk()->assertJsonPath('count', 2)->json();
        $report = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions', [
            'preview_token' => $preview['preview_token'], 'confirm_count' => 2, 'assigned_membership_id' => $assignee,
        ], ['Idempotency-Key' => (string) Str::uuid7()])->assertOk()
            ->assertJsonPath('total_count', 2)->assertJsonPath('status', 'completed')->json();
        $this->assertSame(2, $report['success_count'], 'Student owner bulk results: '.json_encode($report['results'], JSON_THROW_ON_ERROR));

        $this->assertSame($assignee, DB::table('students')->where('id', $withoutCourse['id'])->value('owner_membership_id'));
        $this->assertSame($assignee, DB::table('students')->where('id', $withCourses['id'])->value('owner_membership_id'));
        $studentModel = Student::query()->with(['ownerMembership', 'courseEnrollments'])->findOrFail($withCourses['id']);
        $this->assertSame($assignee, (string) $studentModel->ownerMembership->getKey());
        $this->assertCount(2, $studentModel->courseEnrollments);
        $unEnrolledModel = Student::query()->with(['ownerMembership', 'courseEnrollments'])->findOrFail($withoutCourse['id']);
        $this->assertSame($assignee, (string) $unEnrolledModel->ownerMembership->getKey());
        $this->assertCount(0, $unEnrolledModel->courseEnrollments);
        $segmentProjection = $this->withSession($session)->getJson('/api/v1/sales/office-segments?subject_type=student&saved_segment_id='.$segment['id'])
            ->assertOk()->json();
        $this->assertCount(2, $segmentProjection['data']);
        $this->assertEqualsCanonicalizing([$withoutCourse['id'], $withCourses['id']], array_column($segmentProjection['data'], 'id'));
        foreach ($segmentProjection['data'] as $studentRow) {
            $this->assertSame($assignee, $studentRow['owner_membership_id']);
        }
        $this->assertSame(2, DB::table('course_enrollments')->where('student_id', $withCourses['id'])->whereNull('owner_membership_id')->count());
        $this->assertCount(2, $report['results']);
        $studentOwnerAuditRows = DB::table('audit_logs')->where('organization_id', $actor['organization_id'])
            ->where('action', 'student.owner_assigned')->get(['before_redacted_json', 'after_redacted_json']);
        $this->assertCount(2, $studentOwnerAuditRows);
        foreach ($studentOwnerAuditRows as $studentOwnerAuditRow) {
            $before = json_decode((string) $studentOwnerAuditRow->before_redacted_json, true, 512, JSON_THROW_ON_ERROR);
            $after = json_decode((string) $studentOwnerAuditRow->after_redacted_json, true, 512, JSON_THROW_ON_ERROR);
            $this->assertArrayHasKey('owner_membership_id', $before['fields']);
            $this->assertArrayHasKey('owner_membership_id', $after['fields']);
            $this->assertIsString($after['fields']['owner_membership_id']);
        }
        $bulkAuditRows = DB::table('audit_logs')->where('organization_id', $actor['organization_id'])
            ->where('action', 'sales_office_segment.bulk_action.record_succeeded')->where('entity_type', 'student')->get();
        $this->assertCount(2, $bulkAuditRows);
        foreach ($bulkAuditRows as $bulkAuditRow) {
            $after = json_decode((string) $bulkAuditRow->after_redacted_json, true, 512, JSON_THROW_ON_ERROR);
            $this->assertFalse($after['fields']['reason_recorded']);
            $this->assertArrayNotHasKey('reason', $after['fields']);
        }

        $secondPreview = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions/preview', $payload)->assertOk()->json();
        DB::table('membership_permissions')->where('membership_id', $actor['membership_id'])
            ->where('permission_code', 'students.owner.assign')->update(['granted' => false]);
        $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions', [
            'preview_token' => $secondPreview['preview_token'], 'confirm_count' => 2, 'assigned_membership_id' => $assignee,
        ], ['Idempotency-Key' => (string) Str::uuid7()])->assertForbidden();
        $this->assertSame(2, DB::table('sales_office_bulk_action_batches')->where('organization_id', $actor['organization_id'])->count());
    }

    public function test_office_student_bulk_interrupt_resume_is_audited_mixed_and_rechecks_grants(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach (['students.view', 'students.create', 'courses.view', 'courses.create', 'courses.interrupt', 'courses.resume', 'staff.create',
            'crm_office_segments.view_students', 'crm_office_segments.manage_students', 'crm_office_segment_actions.execute_students'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $session = ['auth_session_id' => $actor['session_id']];
        $instructor = app(StaffService::class)->create($actor['session_id'], [
            'email' => 'bulk-interrupt.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
            'first_name' => 'Instruktor', 'last_name' => 'Przerwanie', 'staff_type_codes' => ['Instructor'], 'category_ids' => [], 'location_ids' => [],
        ], (string) Str::uuid7());
        $courseService = app(CourseEnrollmentService::class);
        $courseIds = [];
        for ($index = 0; $index < 2; $index++) {
            $student = app(StudentService::class)->create($actor['session_id'], [
                'first_name' => 'Kursant', 'last_name' => 'Przerwanie'.$index, 'birth_date' => '1990-01-01', 'no_pesel' => true,
            ], (string) Str::uuid7());
            $course = $courseService->create($actor['session_id'], $student['id'], [
                'training_type' => 'basic', 'driving_category_code' => 'B',
                'pkk_number' => 'INTERRUPT-'.str_replace('-', '', (string) Str::uuid7()),
                'started_at' => '2026-09-11T08:00:00+02:00', 'lead_instructor_id' => $instructor['id'],
            ], (string) Str::uuid7());
            $courseIds[] = $course['id'];
        }
        $courseService->interrupt($actor['session_id'], $courseIds[1], 'Przerwano przed podglądem', (string) Str::uuid7(), '"v1"');
        $segment = $this->withSession($session)->postJson('/api/v1/sales/office-segments', [
            'subject_type' => 'student', 'name' => 'Przerwane i aktywne kursy', 'filters' => [],
        ])->assertCreated()->json();

        $interruptPayload = ['action' => 'interrupt_course', 'subject_type' => 'student', 'selection_mode' => 'all_segment', 'reason' => 'Powód przerwania wymagany'];
        DB::table('membership_permissions')->where('membership_id', $actor['membership_id'])
            ->where('permission_code', 'courses.interrupt')->update(['granted' => false]);
        $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions/preview', $interruptPayload)
            ->assertForbidden();
        FoundationSchema::grant($actor['membership_id'], 'courses.interrupt', ['organization']);
        $interruptPreview = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions/preview', $interruptPayload)
            ->assertOk()->assertJsonPath('count', 2)->json();
        $interruptReport = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions', [
            'preview_token' => $interruptPreview['preview_token'], 'confirm_count' => 2, 'reason' => $interruptPayload['reason'],
        ], ['Idempotency-Key' => (string) Str::uuid7()])->assertOk()
            ->assertJsonPath('success_count', 1)->assertJsonPath('conflict_count', 1)->assertJsonPath('status', 'completed')->json();
        $this->assertEqualsCanonicalizing(['success', 'conflict'], array_column($interruptReport['results'], 'status'));
        foreach ($courseIds as $courseId) {
            $this->assertNotNull(DB::table('course_enrollments')->where('id', $courseId)->value('interrupted_at'));
        }

        $resumePayload = ['action' => 'resume_course', 'subject_type' => 'student', 'selection_mode' => 'all_segment', 'reason' => 'Powód wznowienia wymagany'];
        $resumePreview = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions/preview', $resumePayload)
            ->assertOk()->assertJsonPath('count', 2)->json();
        DB::table('membership_permissions')->where('membership_id', $actor['membership_id'])
            ->where('permission_code', 'courses.resume')->update(['granted' => false]);
        $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions', [
            'preview_token' => $resumePreview['preview_token'], 'confirm_count' => 2, 'reason' => $resumePayload['reason'],
        ], ['Idempotency-Key' => (string) Str::uuid7()])->assertForbidden();
        foreach ($courseIds as $courseId) {
            $this->assertNotNull(DB::table('course_enrollments')->where('id', $courseId)->value('interrupted_at'));
        }
        FoundationSchema::grant($actor['membership_id'], 'courses.resume', ['organization']);
        $resumePreview = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions/preview', $resumePayload)
            ->assertOk()->json();
        $resumeReport = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions', [
            'preview_token' => $resumePreview['preview_token'], 'confirm_count' => 2, 'reason' => $resumePayload['reason'],
        ], ['Idempotency-Key' => (string) Str::uuid7()])->assertOk()
            ->assertJsonPath('success_count', 2)->assertJsonPath('conflict_count', 0)->assertJsonPath('status', 'completed')->json();
        $this->assertCount(2, $resumeReport['results']);
        foreach ($courseIds as $courseId) {
            $this->assertNull(DB::table('course_enrollments')->where('id', $courseId)->value('interrupted_at'));
        }
        $interruptedAuditCount = DB::table('audit_logs')->where('organization_id', $actor['organization_id'])->where('action', 'course.interrupted')->count();
        $this->assertSame(2, $interruptedAuditCount, 'One audit event is created by the pre-interrupted fixture and one by the successful bulk interruption.');
        $this->assertSame(2, DB::table('audit_logs')->where('organization_id', $actor['organization_id'])->where('action', 'course.resumed')->count());
    }

    public function test_office_bulk_failed_student_owner_command_rolls_back_domain_write_and_persists_failure_audit(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        $targetOwnerMembershipId = FoundationSchema::member($actor['organization_id']);
        foreach (['students.view', 'students.create', 'students.archive', 'staff.view',
            'crm_office_segments.view_students', 'crm_office_segments.manage_students',
            'crm_office_segment_actions.execute_students', 'students.owner.assign'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $session = ['auth_session_id' => $actor['session_id']];
        $students = app(StudentService::class);
        $failedStudent = $students->create($actor['session_id'], [
            'first_name' => 'Kursant', 'last_name' => 'Rollback audytu',
            'birth_date' => '1990-01-01', 'no_pesel' => true,
        ], (string) Str::uuid7());
        $successfulStudent = $students->create($actor['session_id'], [
            'first_name' => 'Kursant', 'last_name' => 'Sukces audytu',
            'birth_date' => '1991-01-01', 'no_pesel' => true,
        ], (string) Str::uuid7());
        $segment = $this->withSession($session)->postJson('/api/v1/sales/office-segments', [
            'subject_type' => 'student', 'name' => 'Rollback audytu per rekord', 'filters' => [],
        ])->assertCreated()->json();
        $preview = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions/preview', [
            'action' => 'assign_student_record_owner',
            'subject_type' => 'student',
            'selection_mode' => 'all_segment',
            'assigned_membership_id' => $targetOwnerMembershipId,
        ])->assertOk()->assertJsonPath('count', 2)->json();

        // Fail only the domain audit insert for one student. StudentService has
        // already issued its owner UPDATE when AtomicAuditOutbox reaches this
        // trigger, so the nested transaction must roll that UPDATE back to its
        // savepoint. The outer per-record transaction must still persist its
        // failed outcome and the bulk failure audit event.
        $functionName = 'fail_one_student_owner_audit_for_bulk_test';
        $triggerName = 'fail_one_student_owner_audit_for_bulk_test_trigger';
        DB::unprepared("CREATE FUNCTION {$functionName}() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN
            IF NEW.action = 'student.owner_assigned' AND NEW.entity_id = '{$failedStudent['id']}' THEN
                RAISE EXCEPTION 'injected student owner audit failure' USING ERRCODE = '23514';
            END IF;
            RETURN NEW;
        END; $$");
        DB::unprepared("CREATE TRIGGER {$triggerName} BEFORE INSERT ON audit_logs FOR EACH ROW EXECUTE FUNCTION {$functionName}()");

        try {
            $report = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions', [
                'preview_token' => $preview['preview_token'],
                'confirm_count' => 2,
                'assigned_membership_id' => $targetOwnerMembershipId,
            ], ['Idempotency-Key' => (string) Str::uuid7()])->assertOk()
                ->assertJsonPath('total_count', 2)
                ->assertJsonPath('success_count', 1)
                ->assertJsonPath('failure_count', 1)
                ->assertJsonPath('conflict_count', 0)
                ->assertJsonPath('status', 'completed')
                ->json();

            $this->assertEqualsCanonicalizing(['failed', 'success'], array_column($report['results'], 'status'));
            $this->assertSame(1, DB::table('students')->where('id', $failedStudent['id'])->whereNull('owner_membership_id')->count(),
                'The failed domain command must not leave its owner UPDATE committed.');
            $this->assertSame($targetOwnerMembershipId, DB::table('students')->where('id', $successfulStudent['id'])->value('owner_membership_id'));
            $this->assertSame(1, DB::table('sales_office_bulk_action_results')->where('batch_id', $report['batch_id'])->where('record_id', $failedStudent['id'])->where('status', 'failed')->count());
            $this->assertSame(1, DB::table('sales_office_bulk_action_results')->where('batch_id', $report['batch_id'])->where('record_id', $successfulStudent['id'])->where('status', 'success')->count());
            $this->assertSame(1, DB::table('audit_logs')->where('organization_id', $actor['organization_id'])
                ->where('action', 'sales_office_segment.bulk_action.record_failed')->where('entity_id', $failedStudent['id'])->count());
            $this->assertSame(1, DB::table('audit_logs')->where('organization_id', $actor['organization_id'])
                ->where('action', 'student.owner_assigned')->where('entity_id', $successfulStudent['id'])->count());

            $replayedReport = $this->withSession($session)->getJson('/api/v1/sales/office-segments/bulk-action-reports/'.$report['batch_id'])
                ->assertOk()->json();
            $this->assertSame($report, $replayedReport);
        } finally {
            DB::unprepared("DROP TRIGGER IF EXISTS {$triggerName} ON audit_logs");
            DB::unprepared("DROP FUNCTION IF EXISTS {$functionName}()");
        }
    }

    public function test_office_manager_cannot_read_or_pause_student_batch_without_student_visibility_grant(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        $targetOwnerMembershipId = FoundationSchema::member($actor['organization_id']);
        foreach (['students.view', 'students.create', 'staff.view',
            'crm_office_segments.view_students', 'crm_office_segments.manage_students',
            'crm_office_segment_actions.execute_students', 'students.owner.assign'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $session = ['auth_session_id' => $actor['session_id']];
        $student = app(StudentService::class)->create($actor['session_id'], [
            'first_name' => 'Kursant', 'last_name' => 'Raport chroniony',
            'birth_date' => '1990-01-01', 'no_pesel' => true,
        ], (string) Str::uuid7());
        $segment = $this->withSession($session)->postJson('/api/v1/sales/office-segments', [
            'subject_type' => 'student', 'name' => 'Raport tylko dla uprawnionych', 'filters' => [],
        ])->assertCreated()->json();
        $preview = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions/preview', [
            'action' => 'assign_student_record_owner',
            'subject_type' => 'student',
            'selection_mode' => 'all_segment',
            'assigned_membership_id' => $targetOwnerMembershipId,
        ])->assertOk()->assertJsonPath('count', 1)->json();
        $report = $this->withSession($session)->postJson('/api/v1/sales/office-segments/'.$segment['id'].'/bulk-actions', [
            'preview_token' => $preview['preview_token'],
            'confirm_count' => 1,
            'assigned_membership_id' => $targetOwnerMembershipId,
        ], ['Idempotency-Key' => (string) Str::uuid7()])->assertOk()->json();

        $managerMembershipId = FoundationSchema::member($actor['organization_id']);
        $managerUserId = DB::table('organization_memberships')->where('id', $managerMembershipId)->value('user_id');
        $managerSessionId = (string) Str::uuid7();
        DB::table('auth_sessions')->insert([
            'id' => $managerSessionId,
            'user_id' => $managerUserId,
            'organization_membership_id' => $managerMembershipId,
            'token_or_framework_session_hash' => hash('sha256', $managerSessionId),
            'created_at' => now(),
        ]);
        FoundationSchema::grant($managerMembershipId, 'sales_lead_tasks.manage', ['organization']);
        $managerSession = ['auth_session_id' => $managerSessionId];

        $this->withSession($managerSession)->getJson('/api/v1/sales/office-segments/bulk-action-reports/'.$report['batch_id'])
            ->assertForbidden();
        $this->withSession($managerSession)->postJson('/api/v1/sales/office-segments/bulk-action-reports/'.$report['batch_id'].'/pause')
            ->assertForbidden();
        $this->assertSame(0, DB::table('membership_permissions')->where('membership_id', $managerMembershipId)
            ->where('permission_code', 'crm_office_segments.view_students')->where('granted', true)->count());
        $this->assertSame(0, DB::table('membership_permissions')->where('membership_id', $managerMembershipId)
            ->where('permission_code', 'students.view')->where('granted', true)->count());

        FoundationSchema::grant($managerMembershipId, 'crm_office_segments.view_students', ['organization']);
        $this->withSession($managerSession)->getJson('/api/v1/sales/office-segments/bulk-action-reports/'.$report['batch_id'])
            ->assertOk()->assertJsonPath('batch_id', $report['batch_id'])->assertJsonPath('total_count', 1);
        $this->assertSame($student['id'], $report['results'][0]['record_id']);
    }


}
