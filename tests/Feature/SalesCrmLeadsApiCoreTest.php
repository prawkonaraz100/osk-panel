<?php

namespace Tests\Feature;

use App\Modules\ResourcesCore\ResourceDomainException;
use App\Modules\SalesCrm\SalesLeadService;
use App\Support\Migrations\Stage5SalesCrmLeadsMigrationPlan;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class SalesCrmLeadsApiCoreTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FoundationSchema::reset();
        $plan = app(Stage5SalesCrmLeadsMigrationPlan::class);
        $plan->validate();
        foreach (['preflight', 'expand', 'validate'] as $phase) {
            $exit = Artisan::call('migration:stage5:sales-crm:controlled', [
                '--plan' => $plan->identity(),
                '--execution' => $plan->executionIdentity(),
                '--phase' => $phase,
                '--force' => true,
            ]);
            $this->assertSame(0, $exit, Artisan::output());
        }
    }

    public function test_lead_create_list_detail_and_update_are_tenant_scoped_audited_and_versioned(): void
    {
        $actor = FoundationSchema::actor();
        $other = FoundationSchema::actor();
        foreach (['sales_leads.view', 'sales_leads.create', 'sales_leads.edit'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
            FoundationSchema::grant($other['membership_id'], $permission, ['organization']);
        }

        $service = app(SalesLeadService::class);
        $lead = $service->create($actor['session_id'], [
            'first_name' => 'Anna',
            'last_name' => 'Testowa',
            'phone' => '+48 500 100 200',
            'email' => 'Anna.Testowa@example.test',
            'source_code' => 'phone',
        ], (string) Str::uuid7());

        $this->assertSame('new', $lead['status']);
        $this->assertSame(1, $lead['version']);
        $this->assertSame(1, DB::table('audit_logs')->where('organization_id', $actor['organization_id'])->where('action', 'sales_lead.created')->count());
        $this->assertSame(1, DB::table('domain_events')->where('organization_id', $actor['organization_id'])->where('event_type', 'sales_lead.created')->count());
        $this->assertSame(1, DB::table('outbox_messages')->where('organization_id', $actor['organization_id'])->where('event_type', 'sales_lead.created')->count());

        $listed = $service->list($actor['session_id'], 1, 25, 'anna', [], null, null, 'created_at', 'desc');
        $this->assertSame(1, $listed['meta']['total']);
        $this->assertSame($lead['id'], $listed['data'][0]['id']);
        $this->assertSame($lead['id'], $service->get($actor['session_id'], $lead['id'])['id']);

        $updated = $service->update($actor['session_id'], $lead['id'], [
            'phone' => '+48 600 700 800',
            'next_follow_up_at' => now()->addDay()->toISOString(),
        ], (string) Str::uuid7(), '"v1"');
        $this->assertSame(2, $updated['version']);
        $this->assertSame('+48600700800', DB::table('sales_leads')->where('id', $lead['id'])->value('phone_normalized'));

        $this->expectException(ResourceDomainException::class);
        $service->get($other['session_id'], $lead['id']);
    }

    public function test_update_rejects_stale_version_and_create_requires_a_contact_channel(): void
    {
        $actor = FoundationSchema::actor();
        foreach (['sales_leads.view', 'sales_leads.create', 'sales_leads.edit'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $service = app(SalesLeadService::class);
        $lead = $service->create($actor['session_id'], [
            'first_name' => 'Jan',
            'last_name' => 'Przykładowy',
            'email' => 'jan@example.test',
        ], (string) Str::uuid7());

        try {
            $service->update($actor['session_id'], $lead['id'], ['last_name' => 'Nowy'], (string) Str::uuid7(), '"v9"');
            $this->fail('Stale ETag must be rejected.');
        } catch (ResourceDomainException $exception) {
            $this->assertSame(409, $exception->httpStatus);
        }

        try {
            $service->create($actor['session_id'], ['first_name' => 'Bez', 'last_name' => 'Kontaktu'], (string) Str::uuid7());
            $this->fail('A lead without a contact channel must be rejected.');
        } catch (ResourceDomainException $exception) {
            $this->assertSame(422, $exception->httpStatus);
        }
        $this->assertSame(1, DB::table('sales_leads')->where('organization_id', $actor['organization_id'])->count());
    }

    public function test_lead_assignment_and_follow_up_tasks_are_permission_gated_tenant_scoped_and_audited(): void
    {
        $actor = FoundationSchema::actor();
        $assigneeId = FoundationSchema::member($actor['organization_id']);
        foreach (['sales_leads.view', 'sales_leads.create', 'sales_leads.assign', 'sales_lead_tasks.view', 'sales_lead_tasks.manage'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $service = app(SalesLeadService::class);
        $lead = $service->create($actor['session_id'], [
            'first_name' => 'Ewa',
            'last_name' => 'Kandydatka',
            'phone' => '+48 500 111 222',
        ], (string) Str::uuid7());

        $assigned = $service->assign($actor['session_id'], $lead['id'], $assigneeId, (string) Str::uuid7(), '"v1"');
        $this->assertSame($assigneeId, $assigned['assigned_membership_id']);
        $this->assertSame(2, $assigned['version']);

        $task = $service->createTask($actor['session_id'], $lead['id'], [
            'title' => 'Oddzwonić w sprawie kursu',
            'due_at' => now()->addDay()->toISOString(),
            'assigned_membership_id' => $assigneeId,
        ], (string) Str::uuid7());
        $this->assertSame('open', $task['status']);
        $this->assertSame(1, $task['version']);
        $this->assertCount(1, $service->listTasks($actor['session_id'], $lead['id']));

        $completed = $service->changeTaskStatus($actor['session_id'], $lead['id'], $task['id'], 'completed', (string) Str::uuid7(), '"v1"');
        $this->assertSame('completed', $completed['status']);
        $this->assertSame(2, $completed['version']);
        $this->assertNotNull($completed['completed_at']);
        $this->assertSame(1, DB::table('audit_logs')->where('organization_id', $actor['organization_id'])->where('action', 'sales_lead.assigned')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('organization_id', $actor['organization_id'])->where('action', 'sales_lead_task.created')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('organization_id', $actor['organization_id'])->where('action', 'sales_lead_task.completed')->count());
        $this->assertSame(3, DB::table('sales_lead_lifecycle_events')->where('organization_id', $actor['organization_id'])->where('sales_lead_id', $lead['id'])->count());
        $this->assertSame(3, DB::table('outbox_messages')->where('organization_id', $actor['organization_id'])->whereIn('event_type', [
            'sales_lead.assigned', 'sales_lead_task.created', 'sales_lead_task.completed',
        ])->count());
    }

    public function test_task_projection_requires_its_own_permission_and_task_mutations_reject_stale_versions(): void
    {
        $actor = FoundationSchema::actor();
        $assigneeId = FoundationSchema::member($actor['organization_id']);
        foreach (['sales_leads.view', 'sales_leads.create', 'sales_lead_tasks.manage'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $service = app(SalesLeadService::class);
        $lead = $service->create($actor['session_id'], [
            'first_name' => 'Jan',
            'last_name' => 'Kandydat',
            'email' => 'jan.candidate@example.test',
        ], (string) Str::uuid7());

        try {
            $service->assign($actor['session_id'], $lead['id'], $assigneeId, (string) Str::uuid7(), '"v1"');
            $this->fail('Lead assignment must require sales_leads.assign.');
        } catch (AuthorizationException) {
            $this->assertSame(1, DB::table('sales_leads')->where('id', $lead['id'])->value('version'));
        }

        $task = $service->createTask($actor['session_id'], $lead['id'], [
            'title' => 'Przygotować ofertę',
            'due_at' => now()->addDay()->toISOString(),
            'assigned_membership_id' => $assigneeId,
        ], (string) Str::uuid7());

        try {
            $service->listTasks($actor['session_id'], $lead['id']);
            $this->fail('Task listing must require sales_lead_tasks.view.');
        } catch (AuthorizationException) {
            $this->assertSame(1, DB::table('sales_lead_tasks')->where('sales_lead_id', $lead['id'])->count());
        }

        FoundationSchema::grant($actor['membership_id'], 'sales_lead_tasks.view', ['organization']);
        try {
            $service->changeTaskStatus($actor['session_id'], $lead['id'], $task['id'], 'completed', (string) Str::uuid7(), '"v9"');
            $this->fail('A stale task ETag must be rejected.');
        } catch (ResourceDomainException $exception) {
            $this->assertSame(409, $exception->httpStatus);
        }
    }

    public function test_new_sales_permissions_are_default_deny(): void
    {
        $actor = FoundationSchema::actor(false);

        try {
            app(SalesLeadService::class)->list($actor['session_id'], 1, 25, null, [], null, null, null, 'desc');
            $this->fail('Sales lead access must be denied without an explicit permission grant.');
        } catch (AuthorizationException) {
            $this->assertSame(0, DB::table('sales_leads')->where('organization_id', $actor['organization_id'])->count());
        }
    }
}
