<?php

namespace Tests\Feature;

use App\Modules\CalendarTraining\TrainingSessionService;
use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\ResourcesCore\ResourceDomainException;
use App\Modules\ResourcesCore\StaffService;
use App\Modules\SalesCrm\SalesLeadPrivacyService;
use App\Modules\SalesCrm\SalesLeadService;
use App\Modules\SalesCrm\SalesReportService;
use App\Modules\StudentsCourses\CourseEnrollmentService;
use App\Modules\StudentsCourses\StudentService;
use App\Support\Migrations\Stage5SalesCrmLeadsMigrationPlan;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;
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

    public function test_contacts_are_versioned_idempotent_append_only_and_scoped(): void
    {
        FoundationSchema::ensureContactsMigrated();
        $actor = FoundationSchema::actorWithSalesCrm();
        $other = FoundationSchema::actorWithSalesCrm();
        foreach ([$actor, $other] as $user) {
            foreach (['sales_leads.create', 'sales_leads.edit', 'sales_leads.view'] as $permission) {
                FoundationSchema::grant($user['membership_id'], $permission, ['organization']);
            }
        }
        $service = app(SalesLeadService::class);
        $session = $actor['session_id'];
        $auth = ['auth_session_id' => $session];
        $foreign = ['auth_session_id' => $other['session_id']];
        $lead = $service->create($session, ['first_name' => 'Ewa', 'last_name' => 'Test', 'phone' => '500333222'], (string) Str::uuid7());
        $url = '/api/v1/sales/leads/'.$lead['id'].'/contacts';
        $data = [
            'channel' => 'phone', 'direction' => 'outbound', 'outcome' => 'no_answer',
            'occurred_at' => '2025-03-10T10:00:00+01:00', 'follow_up_at' => '2030-10-10T10:00:00Z', 'schedule' => true,
        ];
        $headers = ['Idempotency-Key' => (string) Str::uuid7(), 'If-Match' => '"v1"'];
        $this->withSession($auth)->getJson($url)->assertOk()->assertJsonPath('total', 0);
        $this->withSession($foreign)->getJson($url)->assertNotFound();
        $this->withSession($foreign)->postJson($url, $data, $headers)->assertNotFound();
        $this->withSession($auth)->postJson($url, ['occurred_at' => '2099-01-01T10:00:00Z'] + $data, $headers)->assertStatus(422);
        $this->withSession($auth)->postJson($url, ['outcome' => 'unknown'] + $data, $headers)->assertStatus(422);
        $first = $this->withSession($auth)->postJson($url, $data, $headers)->assertOk()->assertJsonPath('version', 2)->json();
        $this->withSession($auth)->postJson($url, $data, $headers)->assertExactJson($first);
        $storedContact = DB::table('sales_lead_contacts')->where('id', $first['contact_id'])->first();
        $this->assertSame('2025-03-10T09:00:00+00:00', CarbonImmutable::parse($storedContact->occurred_at)->utc()->toIso8601String());
        $this->assertSame('2030-10-10T10:00:00+00:00', CarbonImmutable::parse($storedContact->follow_up_at)->utc()->toIso8601String());
        $this->withSession($auth)->postJson($url, ['outcome' => 'reached'] + $data, $headers)->assertStatus(409);
        $current = $service->get($session, $lead['id']);
        $this->assertSame('new', $current['status']);
        $this->assertNotNull($current['next_follow_up_at']);
        $this->assertSame(0, DB::table('sales_lead_tasks')->where('sales_lead_id', $lead['id'])->count());
        $fix = [
            'corrects_id' => $first['contact_id'], 'correction_reason' => 'classification',
            'outcome' => 'message_left', 'schedule' => false, 'follow_up_at' => null,
        ] + $data;
        $fresh = ['Idempotency-Key' => (string) Str::uuid7(), 'If-Match' => '"v2"'];
        $this->withSession($auth)->postJson($url, $fix, ['If-Match' => '"v1"'] + $fresh)->assertStatus(409);
        $this->withSession($auth)->postJson($url, ['corrects_id' => (string) Str::uuid7()] + $fix, $fresh)->assertNotFound();
        $revision = $this->withSession($auth)->postJson($url, $fix, $fresh)->assertOk()->assertJsonPath('version', 3)->json();
        $this->withSession($auth)->postJson($url, $fix, ['Idempotency-Key' => (string) Str::uuid7(), 'If-Match' => '"v3"'])->assertStatus(409);
        $this->withSession($auth)->getJson($url)->assertOk()->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.corrects_id', $first['contact_id'])->assertJsonPath('data.0.is_self', true)
            ->assertJsonPath('data.1.replaced_by', $revision['contact_id'])->assertJsonPath('data.1.outcome', 'no_answer');
        $this->assertSame($current['next_follow_up_at'], $service->get($session, $lead['id'])['next_follow_up_at']);
        FoundationSchema::grant($actor['membership_id'], 'sales_leads.edit', []);
        $this->withSession($auth)->postJson($url, $fix, $fresh)->assertForbidden();
        FoundationSchema::grant($actor['membership_id'], 'sales_leads.view', []);
        $this->withSession($auth)->getJson($url)->assertForbidden();
        $this->expectException(QueryException::class);
        DB::table('sales_lead_contacts')->where('id', $first['contact_id'])->update(['outcome' => 'reached']);
    }

    public function test_person_search_narrows_stably_without_per_row_queries(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach (['sales_leads.view', 'students.view'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $now = now();
        $rows = [];
        $leads = [];
        for ($i = 0; $i < 1000; $i++) {
            $phone = (string) (500100000 + $i);
            $base = [
                'organization_id' => $actor['organization_id'], 'first_name' => 'Łucja', 'last_name' => 'Żółć',
                'version' => 1, 'created_at' => $now, 'updated_at' => $now,
            ];
            $rows[] = $base + ['id' => (string) Str::uuid7(), 'phone' => $phone, 'no_pesel_declared' => true, 'birth_date' => '1990-01-01'];
            $leads[] = $base + [
                'id' => (string) Str::uuid7(), 'phone_display' => $phone, 'phone_normalized' => $phone,
                'status' => 'new', 'created_by_membership_id' => $actor['membership_id'],
            ];
        }
        DB::table('students')->insert($rows);
        DB::table('sales_leads')->insert($leads);
        $session = $actor['session_id'];
        $students = app(StudentService::class);
        $sales = app(SalesLeadService::class);
        foreach ([
            static fn (int $page, int $size, string $term): array => $students->list($session, $page, $size, $term, 'full_name', 'asc', [], [], false, false),
            static fn (int $page, int $size, string $term): array => $sales->list($session, $page, $size, $term, [], null, null, 'last_name', 'asc'),
        ] as $read) {
            DB::enableQueryLog();
            try {
                DB::flushQueryLog();
                $one = $read(1, 1, 'zolc');
                $queries = count(DB::getQueryLog());
                DB::flushQueryLog();
                $first = $read(1, 25, 'zolc');
                $this->assertSame($queries, count(DB::getQueryLog()));
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }
            $this->assertSame(1000, $first['meta']['total']);
            $this->assertSame($one['data'][0]['id'], $first['data'][0]['id']);
            $second = $read(2, 25, 'zolc');
            $ids = array_column(array_merge($first['data'], $second['data']), 'id');
            $this->assertCount(50, array_unique($ids));
            $this->assertSame($ids, array_column($read(1, 50, 'Żółć Łucja')['data'], 'id'));
            $this->assertSame(1, $read(1, 25, '500 100-777')['meta']['total']);
        }
    }

    public function test_office_search_and_follow_up_segments_after_conversion(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        $id = $actor['membership_id'];
        foreach (['sales_leads.create', 'sales_leads.view', 'sales_leads.convert', 'students.create', 'students.edit', 'students.view', 'courses.create', 'courses.view', 'training_sessions.view', 'training_sessions.create', 'exams.view', 'formal_documents.view'] as $permission) {
            FoundationSchema::grant($id, $permission, ['organization']);
        }
        $session = $actor['session_id'];
        DB::table('organizations')->where('id', $actor['organization_id'])->update(['timezone' => 'Europe/Warsaw']);
        $service = app(SalesLeadService::class);
        $lead = $service->create($session, [
            'first_name' => 'Łucja', 'last_name' => 'Żółć', 'phone' => '+48 500 123 987',
            'next_follow_up_at' => '2026-03-29T22:00:00Z',
        ], (string) Str::uuid7());
        $converted = $service->convert($session, $lead['id'], 'create_student', null, false, (string) Str::uuid7(), '"v1"');
        $auth = ['auth_session_id' => $session];
        foreach (['zolc lucja', 'ŁUCJA ŻÓŁĆ', '500-123 987'] as $term) {
            $this->assertSame(1, $service->list($session, 1, 25, $term, [], null, null, null, 'asc')['meta']['total']);
            $this->withSession($auth)->getJson('/api/v1/students?q='.rawurlencode($term))
                ->assertOk()->assertJsonPath('data.0.id', $converted['converted_student_id']);
        }
        $this->withSession($auth)->getJson('/api/v1/students?q=%25')->assertOk()->assertJsonPath('meta.total', 0);
        app(StudentService::class)->update($session, $converted['converted_student_id'], [
            'no_pesel' => true, 'birth_date' => '1990-01-01',
        ], (string) Str::uuid7(), '"v1"');
        $staff = app(StaffService::class)->create($session, [
            'email' => 'office-segment@example.test', 'first_name' => 'Jan', 'last_name' => 'Instruktor',
            'staff_type_codes' => ['Instructor'], 'category_ids' => [], 'location_ids' => [],
        ], (string) Str::uuid7());
        $course = app(CourseEnrollmentService::class)->create($session, $converted['converted_student_id'], [
            'training_type' => 'supplementary', 'driving_category_code' => 'B',
            'pkk_number' => 'PKK-'.str_replace('-', '', (string) Str::uuid7()),
            'started_at' => '2026-03-28T08:00:00+01:00',
            'declared_theory_minutes' => 60, 'declared_practical_minutes' => 0,
            'lead_instructor_id' => $staff['id'],
        ], (string) Str::uuid7());
        $dispatch = $this->withSession($auth)->getJson('/api/v1/sales/leads?contact_queue=needs_schedule')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.lead_id', $lead['id'])
            ->assertJsonPath('data.0.student_id', $converted['converted_student_id'])
            ->assertJsonPath('data.0.course_enrollment_id', $course['id'])
            ->assertJsonPath('data.0.driving_category_code', 'B')
            ->json();
        $this->assertSame('unassigned', $dispatch['data'][0]['training_stage']);
        $attention = $this->withSession($auth)->getJson('/api/v1/sales/student-attention-queue')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.course_id', $course['id'])
            ->assertJsonPath('data.0.student_id', $converted['converted_student_id'])
            ->assertJsonPath('data.0.no_credited_training_minutes', true)
            ->json();
        $this->assertIsArray($attention['data'][0]['document_issues']);
        $this->assertSame(0, $attention['data'][0]['upcoming_practical_count']);
        $this->assertTrue($attention['data'][0]['no_upcoming_practical_lesson']);
        $this->assertSame(0, $attention['data'][0]['unfinished_past_practical_count']);
        $this->withSession($auth)->getJson('/api/v1/sales/student-attention-queue?kind=needs_schedule')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.no_upcoming_practical_lesson', true);
        $this->withSession($auth)->getJson('/api/v1/sales/student-attention-queue?kind=unfinished_sessions')
            ->assertOk()->assertJsonPath('meta.total', 0);

        $futureStart = now()->addDays(3)->startOfHour();
        app(TrainingSessionService::class)->create($session, $course['id'], [
            'session_type' => 'practical',
            'starts_at' => $futureStart->toIso8601String(),
            'ends_at' => $futureStart->copy()->addHour()->toIso8601String(),
            'instructor_id' => $staff['id'],
        ], (string) Str::uuid7());
        $this->withSession($auth)->getJson('/api/v1/sales/student-attention-queue?kind=needs_schedule')
            ->assertOk()->assertJsonPath('meta.total', 0);
        FoundationSchema::grant($id, 'formal_documents.view', []);
        $this->withSession($auth)->getJson('/api/v1/sales/student-attention-queue')->assertForbidden();
        FoundationSchema::grant($id, 'formal_documents.view', ['organization']);
        $this->withSession($auth)->getJson('/api/v1/sales/leads?contact_queue=needs_schedule&queue_scope=mine')
            ->assertOk()->assertJsonPath('meta.total', 0);
        $url = '/api/v1/students?course_progress=true&category=B&contact_on=';
        $this->withSession($auth)->getJson($url.'2026-03-29')->assertOk()->assertJsonPath('meta.total', 0);
        $this->withSession($auth)->getJson($url.'2026-03-30')->assertOk()->assertJsonPath('data.0.course_id', $course['id']);
        FoundationSchema::grant($id, 'sales_leads.view', []);
        $this->withSession($auth)->getJson($url.'2026-03-30')->assertForbidden();
    }

    public function test_private_exam_views_are_hidden_during_revocation_and_survive_other_edits(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        $session = ['auth_session_id' => $actor['session_id']];
        $path = '/api/v1/private-views/students';
        $this->withSession($session)->getJson('/api/v1/private-views/unknown')->assertNotFound();
        foreach (['students.view', 'courses.view', 'exams.view'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $view = ['name' => 'Egzaminy', 'filters' => [
            'includeArchived' => false, 'missingExam' => true, 'selectedCategories' => ['B'], 'selectedStages' => ['practice'],
        ]];
        $data = $this->withSession($session)->getJson($path)->assertOk()->json();
        $data['items'] = [$view];
        $this->withSession($session)->putJson($path, $data)->assertOk();
        FoundationSchema::grant($actor['membership_id'], 'exams.view', []);
        $limited = $this->withSession($session)->getJson($path)->assertOk()->assertJsonPath('items', [])->json();
        $limited['items'] = [$view];
        $this->withSession($session)->putJson($path, $limited)->assertForbidden();
        $limited['items'][0]['filters']['missingExam'] = false;
        $limited['items'][0]['name'] = 'Praktyka';
        $this->withSession($session)->putJson($path, $limited)->assertOk()->assertJsonCount(1, 'items');
        FoundationSchema::grant($actor['membership_id'], 'exams.view', ['organization']);
        $this->withSession($session)->getJson($path)->assertJsonCount(2, 'items')->assertJsonFragment(['name' => 'Egzaminy']);
    }

    public function test_private_views_isolate_memberships_validate_filters_and_recheck_permissions(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        $other = FoundationSchema::actorWithSalesCrm();
        $member = FoundationSchema::member($actor['organization_id']);
        $session = ['auth_session_id' => $actor['session_id']];
        $path = '/api/v1/private-views/queue';
        foreach ([$actor['membership_id'], $member, $other['membership_id']] as $id) {
            FoundationSchema::grant($id, 'sales_leads.view', ['organization']);
            FoundationSchema::grant($id, 'sales_lead_tasks.view', ['organization']);
        }
        $empty = $this->withSession($session)->getJson($path)->assertOk()->json();
        $view = ['name' => 'Dzisiaj', 'filters' => ['period' => 'today', 'owner' => 'mine', 'date' => '']];
        $payload = ['revision' => $empty['revision'], 'items' => [$view]];
        $saved = $this->withSession($session)->putJson($path, $payload)->assertOk()->assertJsonPath('items.0', $view)->json();
        $this->withSession($session)->putJson($path, $empty)->assertStatus(409);
        $invalid = $saved;
        $invalid['items'][0]['filters']['phone'] = '123';
        $this->withSession($session)->putJson($path, $invalid)->assertStatus(422);
        $this->withSession($session)->getJson($path)->assertExactJson($saved);
        $this->withSession($session)->getJson('/api/v1/private-views/leads')->assertJsonPath('items', []);
        $this->withSession(['auth_session_id' => $other['session_id']])->getJson($path)->assertJsonPath('items', []);
        $this->withSession(['auth_session_id' => $other['session_id']])->putJson($path, $payload)->assertStatus(409);

        $auth = DB::table('auth_sessions')->where('id', $actor['session_id']);
        $auth->update(['organization_membership_id' => $member, 'user_id' => DB::table('organization_memberships')->where('id', $member)->value('user_id')]);
        $this->withSession($session)->getJson($path)->assertOk()->assertJsonPath('items', []);
        $this->withSession($session)->putJson($path, $payload)->assertStatus(409);
        $auth->update(['organization_membership_id' => $actor['membership_id'], 'user_id' => $actor['user_id']]);
        FoundationSchema::grant($actor['membership_id'], 'sales_lead_tasks.view', []);
        $this->withSession($session)->getJson($path)->assertForbidden();
        $this->withSession($session)->putJson($path, $saved)->assertForbidden();
        FoundationSchema::grant($actor['membership_id'], 'sales_lead_tasks.view', ['organization']);
        $fresh = $this->withSession($session)->getJson($path)->assertJsonPath('items.0.name', 'Dzisiaj')->json();
        $fresh['items'] = [];
        $this->withSession($session)->putJson($path, $fresh)->assertOk()->assertJsonPath('items', []);
    }

    public function test_lead_create_list_detail_and_update_are_tenant_scoped_audited_and_versioned(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        $other = FoundationSchema::actorWithSalesCrm();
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
            'preferred_contact_channel' => 'phone',
            'source_code' => 'phone',
        ], (string) Str::uuid7());

        $this->assertSame('new', $lead['status']);
        $this->assertSame('phone', $lead['preferred_contact_channel']);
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
            'preferred_contact_channel' => 'email',
            'next_follow_up_at' => now()->addDay()->toISOString(),
        ], (string) Str::uuid7(), '"v1"');
        $this->assertSame(2, $updated['version']);
        $this->assertSame('email', $updated['preferred_contact_channel']);
        $this->assertNotNull($updated['next_follow_up_at']);
        $this->assertSame($updated['next_follow_up_at'], (string) DB::table('sales_leads')->where('id', $lead['id'])->value('next_follow_up_at'));
        $this->assertSame('email', DB::table('sales_leads')->where('id', $lead['id'])->value('preferred_contact_channel'));
        $this->assertSame('+48600700800', DB::table('sales_leads')->where('id', $lead['id'])->value('phone_normalized'));

        $this->expectException(ResourceDomainException::class);
        $service->get($other['session_id'], $lead['id']);
    }

    public function test_lead_list_can_filter_by_source_code_case_insensitively_and_remains_tenant_scoped(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        $other = FoundationSchema::actorWithSalesCrm();
        foreach ([$actor, $other] as $member) {
            FoundationSchema::grant($member['membership_id'], 'sales_leads.view', ['organization']);
            FoundationSchema::grant($member['membership_id'], 'sales_leads.create', ['organization']);
        }

        $service = app(SalesLeadService::class);
        $webLead = $service->create($actor['session_id'], [
            'first_name' => 'Anna',
            'last_name' => 'Strona',
            'email' => 'anna.web@example.test',
            'source_code' => 'web',
        ], (string) Str::uuid7());
        $service->create($actor['session_id'], [
            'first_name' => 'Jan',
            'last_name' => 'Polecenie',
            'email' => 'jan.referral@example.test',
            'source_code' => 'referral',
        ], (string) Str::uuid7());
        $service->create($other['session_id'], [
            'first_name' => 'Obca',
            'last_name' => 'Organizacja',
            'email' => 'foreign.web@example.test',
            'source_code' => 'web',
        ], (string) Str::uuid7());

        $listed = $service->list($actor['session_id'], 1, 25, null, [], null, null, 'created_at', 'desc', 'WEB');

        $this->assertSame(1, $listed['meta']['total']);
        $this->assertSame($webLead['id'], $listed['data'][0]['id']);
        $this->assertSame('web', $listed['data'][0]['source_code']);
    }

    public function test_lead_list_filters_by_preferred_contact_channel_without_cross_tenant_leaks(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        $other = FoundationSchema::actorWithSalesCrm();
        foreach ([$actor, $other] as $member) {
            FoundationSchema::grant($member['membership_id'], 'sales_leads.view', ['organization']);
            FoundationSchema::grant($member['membership_id'], 'sales_leads.create', ['organization']);
        }

        $service = app(SalesLeadService::class);
        $phoneLead = $service->create($actor['session_id'], [
            'first_name' => 'Anna', 'last_name' => 'Telefon', 'email' => 'anna.phone@example.test',
            'preferred_contact_channel' => 'phone',
        ], (string) Str::uuid7());
        $emailLead = $service->create($actor['session_id'], [
            'first_name' => 'Ewa', 'last_name' => 'E-mail', 'email' => 'ewa.email@example.test',
            'preferred_contact_channel' => 'email',
        ], (string) Str::uuid7());
        $smsLead = $service->create($actor['session_id'], [
            'first_name' => 'Jan', 'last_name' => 'SMS', 'email' => 'jan.sms@example.test',
            'preferred_contact_channel' => 'sms',
        ], (string) Str::uuid7());
        $service->create($actor['session_id'], [
            'first_name' => 'Ola', 'last_name' => 'Bez preferencji', 'email' => 'ola.none@example.test',
        ], (string) Str::uuid7());
        $service->create($other['session_id'], [
            'first_name' => 'Obca', 'last_name' => 'Organizacja', 'email' => 'foreign.phone@example.test',
            'preferred_contact_channel' => 'phone',
        ], (string) Str::uuid7());

        $phone = $service->list($actor['session_id'], 1, 25, null, [], null, null, 'created_at', 'desc', null, null, null, null, 'phone');
        $email = $service->list($actor['session_id'], 1, 25, null, [], null, null, 'created_at', 'desc', null, null, null, null, 'email');
        $sms = $service->list($actor['session_id'], 1, 25, null, [], null, null, 'created_at', 'desc', null, null, null, null, 'sms');
        $all = $service->list($actor['session_id'], 1, 25, null, [], null, null, 'created_at', 'desc');

        $this->assertSame([$phoneLead['id']], array_column($phone['data'], 'id'));
        $this->assertSame(1, $phone['meta']['total']);
        $this->assertSame([$emailLead['id']], array_column($email['data'], 'id'));
        $this->assertSame(1, $email['meta']['total']);
        $this->assertSame([$smsLead['id']], array_column($sms['data'], 'id'));
        $this->assertSame(1, $sms['meta']['total']);
        $this->assertSame(4, $all['meta']['total']);
    }

    public function test_lead_list_filters_requested_driving_category_and_updates_it_without_cross_tenant_leaks(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        $other = FoundationSchema::actorWithSalesCrm();
        foreach ([$actor, $other] as $member) {
            FoundationSchema::grant($member['membership_id'], 'sales_leads.view', ['organization']);
            FoundationSchema::grant($member['membership_id'], 'sales_leads.create', ['organization']);
            FoundationSchema::grant($member['membership_id'], 'sales_leads.edit', ['organization']);
        }

        $categoryB = (string) DB::table('driving_categories')->where('code', 'B')->where('active', true)->value('id');
        $categoryC = (string) DB::table('driving_categories')->where('code', 'C')->where('active', true)->value('id');
        $this->assertNotSame('', $categoryB);
        $this->assertNotSame('', $categoryC);

        $service = app(SalesLeadService::class);
        $leadB = $service->create($actor['session_id'], [
            'first_name' => 'Anna',
            'last_name' => 'Kategoria B',
            'email' => 'anna.category-b@example.test',
            'requested_category_id' => $categoryB,
        ], (string) Str::uuid7());
        $leadC = $service->create($actor['session_id'], [
            'first_name' => 'Jan',
            'last_name' => 'Kategoria C',
            'email' => 'jan.category-c@example.test',
            'requested_category_id' => $categoryC,
        ], (string) Str::uuid7());
        $unclassified = $service->create($actor['session_id'], [
            'first_name' => 'Ewa',
            'last_name' => 'Bez kategorii',
            'email' => 'ewa.no-category@example.test',
        ], (string) Str::uuid7());
        $service->create($other['session_id'], [
            'first_name' => 'Obca',
            'last_name' => 'Organizacja',
            'email' => 'foreign.category-b@example.test',
            'requested_category_id' => $categoryB,
        ], (string) Str::uuid7());

        $listedB = $service->list($actor['session_id'], 1, 25, null, [], null, null, 'created_at', 'desc', null, null, null, $categoryB);
        $listedC = $service->list($actor['session_id'], 1, 25, null, [], null, null, 'created_at', 'desc', null, null, null, $categoryC);
        $this->assertSame([$leadB['id']], array_column($listedB['data'], 'id'));
        $this->assertSame(1, $listedB['meta']['total']);
        $this->assertSame([$leadC['id']], array_column($listedC['data'], 'id'));
        $this->assertSame(1, $listedC['meta']['total']);

        $updated = $service->update(
            $actor['session_id'],
            $unclassified['id'],
            ['requested_category_id' => $categoryC],
            (string) Str::uuid7(),
            '"v1"',
        );
        $this->assertSame($categoryC, $updated['requested_category_id']);
        $listedC = $service->list($actor['session_id'], 1, 25, null, [], null, null, 'created_at', 'desc', null, null, null, $categoryC);
        $this->assertEqualsCanonicalizing([$leadC['id'], $unclassified['id']], array_column($listedC['data'], 'id'));
        $this->assertSame(2, $listedC['meta']['total']);
    }

    public function test_lead_list_filters_creation_dates_inclusively_and_remains_tenant_scoped(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        $other = FoundationSchema::actorWithSalesCrm();
        foreach ([$actor, $other] as $member) {
            FoundationSchema::grant($member['membership_id'], 'sales_leads.view', ['organization']);
            FoundationSchema::grant($member['membership_id'], 'sales_leads.create', ['organization']);
        }

        $service = app(SalesLeadService::class);
        $first = $service->create($actor['session_id'], [
            'first_name' => 'Anna',
            'last_name' => 'Początek',
            'email' => 'anna.range-start@example.test',
        ], (string) Str::uuid7());
        $last = $service->create($actor['session_id'], [
            'first_name' => 'Jan',
            'last_name' => 'Koniec',
            'email' => 'jan.range-end@example.test',
        ], (string) Str::uuid7());
        $outside = $service->create($actor['session_id'], [
            'first_name' => 'Ewa',
            'last_name' => 'Poza zakresem',
            'email' => 'ewa.range-outside@example.test',
        ], (string) Str::uuid7());
        $foreign = $service->create($other['session_id'], [
            'first_name' => 'Obca',
            'last_name' => 'Organizacja',
            'email' => 'foreign.range@example.test',
        ], (string) Str::uuid7());

        DB::table('sales_leads')->where('id', $first['id'])->update(['created_at' => '2030-01-15 12:00:00']);
        DB::table('sales_leads')->where('id', $last['id'])->update(['created_at' => '2030-01-16 12:00:00']);
        DB::table('sales_leads')->where('id', $outside['id'])->update(['created_at' => '2030-01-17 12:00:00']);
        DB::table('sales_leads')->where('id', $foreign['id'])->update(['created_at' => '2030-01-15 12:00:00']);

        $range = $service->list($actor['session_id'], 1, 25, null, [], null, null, 'created_at', 'desc', null, '2030-01-15', '2030-01-16');
        $fromOnly = $service->list($actor['session_id'], 1, 25, null, [], null, null, 'created_at', 'desc', null, '2030-01-16');
        $toOnly = $service->list($actor['session_id'], 1, 25, null, [], null, null, 'created_at', 'desc', null, null, '2030-01-15');

        $this->assertSame(2, $range['meta']['total']);
        $this->assertEqualsCanonicalizing([$first['id'], $last['id']], array_column($range['data'], 'id'));
        $this->assertEqualsCanonicalizing([$last['id'], $outside['id']], array_column($fromOnly['data'], 'id'));
        $this->assertSame([$first['id']], array_column($toOnly['data'], 'id'));
    }

    public function test_lead_list_distinguishes_overdue_and_upcoming_follow_ups_without_leaking_tenants(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        $other = FoundationSchema::actorWithSalesCrm();
        foreach ([$actor, $other] as $member) {
            FoundationSchema::grant($member['membership_id'], 'sales_leads.view', ['organization']);
            FoundationSchema::grant($member['membership_id'], 'sales_leads.create', ['organization']);
        }

        $service = app(SalesLeadService::class);
        $overdueLead = $service->create($actor['session_id'], [
            'first_name' => 'Anna',
            'last_name' => 'Zaległa',
            'email' => 'anna.overdue@example.test',
            'next_follow_up_at' => now()->subDay()->toISOString(),
        ], (string) Str::uuid7());
        $upcomingLead = $service->create($actor['session_id'], [
            'first_name' => 'Jan',
            'last_name' => 'Nadchodzący',
            'email' => 'jan.upcoming@example.test',
            'next_follow_up_at' => now()->addDay()->toISOString(),
        ], (string) Str::uuid7());
        $service->create($actor['session_id'], [
            'first_name' => 'Ewa',
            'last_name' => 'Bez terminu',
            'email' => 'ewa.no-date@example.test',
        ], (string) Str::uuid7());
        $service->create($other['session_id'], [
            'first_name' => 'Obca',
            'last_name' => 'Organizacja',
            'email' => 'foreign.upcoming@example.test',
            'next_follow_up_at' => now()->addDay()->toISOString(),
        ], (string) Str::uuid7());

        $overdue = $service->list($actor['session_id'], 1, 25, null, [], null, true, 'created_at', 'desc');
        $upcoming = $service->list($actor['session_id'], 1, 25, null, [], null, false, 'created_at', 'desc');

        $this->assertSame([$overdueLead['id']], array_column($overdue['data'], 'id'));
        $this->assertSame(1, $overdue['meta']['total']);
        $this->assertSame([$upcomingLead['id']], array_column($upcoming['data'], 'id'));
        $this->assertSame(1, $upcoming['meta']['total']);
    }

    public function test_update_rejects_stale_version_and_create_requires_a_contact_channel(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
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

    public function test_sales_http_local_datetime_inputs_are_resolved_by_the_active_organization_timezone(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        DB::table('organizations')->where('id', $actor['organization_id'])->update(['timezone' => 'Europe/Warsaw']);
        foreach (['sales_leads.view', 'sales_leads.create', 'sales_lead_tasks.view', 'sales_lead_tasks.manage'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }

        $auth = ['auth_session_id' => $actor['session_id']];
        $leadResponse = $this->withSession($auth)
            ->postJson('/api/v1/sales/leads', [
                'first_name' => 'Anna',
                'last_name' => 'Strefa',
                'phone' => '500123456',
                'next_follow_up_at' => '2030-03-31T09:30',
            ], ['Idempotency-Key' => (string) Str::uuid7()])
            ->assertCreated();

        $leadId = (string) $leadResponse->json('id');
        $this->assertSame(
            '2030-03-31 07:30:00',
            CarbonImmutable::parse(DB::table('sales_leads')->where('id', $leadId)->value('next_follow_up_at'))->utc()->format('Y-m-d H:i:s'),
        );

        $this->withSession($auth)
            ->postJson('/api/v1/sales/leads/'.$leadId.'/tasks', [
                'title' => 'Telefon',
                'due_at' => '2030-03-31T10:15',
                'assigned_membership_id' => $actor['membership_id'],
            ], ['Idempotency-Key' => (string) Str::uuid7()])
            ->assertCreated();

        $this->assertSame(
            '2030-03-31 08:15:00',
            CarbonImmutable::parse(DB::table('sales_lead_tasks')->where('sales_lead_id', $leadId)->value('due_at'))->utc()->format('Y-m-d H:i:s'),
        );

        $this->withSession($auth)
            ->postJson('/api/v1/sales/leads', [
                'first_name' => 'Jan',
                'last_name' => 'DST',
                'phone' => '500123457',
                'next_follow_up_at' => '2030-03-31T02:30',
            ], ['Idempotency-Key' => (string) Str::uuid7()])
            ->assertStatus(422);
    }

    public function test_lead_created_date_filters_use_osk_calendar_day_boundaries_across_dst(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        DB::table('organizations')->where('id', $actor['organization_id'])->update(['timezone' => 'Europe/Warsaw']);
        foreach (['sales_leads.view', 'sales_leads.create'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }

        $service = app(SalesLeadService::class);
        $inside = $service->create($actor['session_id'], [
            'first_name' => 'Wewnątrz', 'last_name' => 'Dnia', 'phone' => '500123460',
        ], (string) Str::uuid7());
        $before = $service->create($actor['session_id'], [
            'first_name' => 'Przed', 'last_name' => 'Dniem', 'phone' => '500123461',
        ], (string) Str::uuid7());
        $after = $service->create($actor['session_id'], [
            'first_name' => 'Po', 'last_name' => 'Dniu', 'phone' => '500123462',
        ], (string) Str::uuid7());

        DB::table('sales_leads')->where('id', $inside['id'])->update(['created_at' => '2030-03-30 23:30:00+00']);
        DB::table('sales_leads')->where('id', $before['id'])->update(['created_at' => '2030-03-30 22:30:00+00']);
        DB::table('sales_leads')->where('id', $after['id'])->update(['created_at' => '2030-03-31 22:15:00+00']);

        $response = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/sales/leads?created_from=2030-03-31&created_to=2030-03-31')
            ->assertOk()
            ->assertJsonPath('meta.timezone', 'Europe/Warsaw')
            ->assertJsonPath('meta.total', 1);

        $this->assertSame($inside['id'], $response->json('data.0.id'));
    }

    public function test_contact_queue_merges_same_instant_only_and_applies_scope_before_pagination(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        $other = FoundationSchema::actorWithSalesCrm();
        $colleague = FoundationSchema::member($actor['organization_id']);
        foreach ([$actor, $other] as $user) {
            foreach (['sales_leads.view', 'sales_leads.create', 'sales_leads.assign', 'sales_leads.transition', 'sales_lead_tasks.view', 'sales_lead_tasks.manage'] as $permission) {
                FoundationSchema::grant($user['membership_id'], $permission, ['organization']);
            }
        }
        DB::table('organizations')->where('id', $actor['organization_id'])->update(['timezone' => 'Europe/Warsaw']);
        $service = app(SalesLeadService::class);
        $session = ['auth_session_id' => $actor['session_id']];
        $base = '/api/v1/sales/leads?contact_queue=';
        $lead = $service->create($actor['session_id'], [
            'first_name' => 'Ewa', 'last_name' => 'Plan', 'phone' => '500111222',
            'assigned_membership_id' => $actor['membership_id'],
            'next_follow_up_at' => '2030-03-31T00:00:00+01:00',
        ], (string) Str::uuid7());
        $unplanned = $service->create($actor['session_id'], [
            'first_name' => 'Jan', 'last_name' => 'Bez planu', 'phone' => '500111223',
        ], (string) Str::uuid7());
        $task = $service->createTask($actor['session_id'], $lead['id'], [
            'title' => 'Kontakt', 'assigned_membership_id' => $colleague, 'due_at' => '2030-03-30T23:00:00Z',
        ], (string) Str::uuid7());
        $later = $service->createTask($actor['session_id'], $lead['id'], [
            'title' => 'Oferta', 'assigned_membership_id' => $actor['membership_id'], 'due_at' => '2030-04-01T00:00:00+02:00',
        ], (string) Str::uuid7());

        $this->withSession($session)->getJson($base.'all&per_page=1')->assertOk()
            ->assertJsonPath('meta.total', 3)->assertJsonPath('meta.last_page', 3)
            ->assertJsonPath('data.0.task_id', $task['id'])->assertJsonMissingPath('data.0.phone');
        $this->withSession($session)->getJson($base.'all&per_page=1&page=2')->assertOk()->assertJsonPath('data.0.task_id', $later['id']);
        $this->withSession($session)->getJson($base.'all&queue_scope=mine')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.task_id', $later['id']);
        $this->withSession($session)->getJson($base.'day&queue_date=2030-03-31')->assertOk()
            ->assertJsonPath('meta.timezone', 'Europe/Warsaw')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.task_id', $task['id']);
        $this->withSession($session)->getJson($base.'unplanned&queue_scope=unassigned')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.lead_id', $unplanned['id']);
        $this->withSession($session)->getJson($base.'all&assigned_membership_id='.$colleague)->assertOk()->assertJsonPath('meta.total', 1);
        $this->withSession($session)->getJson($base.'day')->assertUnprocessable();
        $this->withSession($session)->getJson($base.'day&queue_date=2030-02-31')->assertUnprocessable();
        $this->withSession(['auth_session_id' => $other['session_id']])->getJson($base.'all')->assertOk()->assertJsonPath('meta.total', 0);

        $service->changeTaskStatus($actor['session_id'], $lead['id'], $task['id'], 'completed', (string) Str::uuid7(), '"v1"');
        $this->withSession($session)->getJson($base.'day&queue_date=2030-03-31')->assertOk()
            ->assertJsonPath('data.0.task_id', null)->assertJsonPath('data.0.mine', true);
        $service->transition($actor['session_id'], $lead['id'], 'withdrawn', 'requested_no_contact', (string) Str::uuid7(), '"v1"');
        $this->withSession($session)->getJson($base.'all')->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.lead_id', $unplanned['id']);
        foreach (['sales_lead_tasks.view', 'sales_leads.view'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, []);
            $this->withSession($session)->getJson($base.'all')->assertForbidden();
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
    }

    public function test_contact_queue_today_and_overdue_use_the_school_clock(): void
    {
        $this->travelTo(new \DateTimeImmutable('2030-10-27T00:30:00Z'), function (): void {
            $actor = FoundationSchema::actorWithSalesCrm();
            foreach (['sales_leads.view', 'sales_leads.create', 'sales_lead_tasks.view'] as $permission) {
                FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
            }
            DB::table('organizations')->where('id', $actor['organization_id'])->update(['timezone' => 'Europe/Warsaw']);
            $session = ['auth_session_id' => $actor['session_id']];
            $base = '/api/v1/sales/leads?contact_queue=';
            foreach (['2030-10-26T23:30:00Z', '2030-10-27T22:59:59Z', '2030-10-27T23:00:00Z'] as $i => $due) {
                app(SalesLeadService::class)->create($actor['session_id'], [
                    'first_name' => 'Jan', 'last_name' => 'Testowy', 'phone' => '50011122'.$i,
                    'next_follow_up_at' => $due,
                ], (string) Str::uuid7());
            }
            $this->withSession($session)->getJson($base.'today')->assertOk()->assertJsonPath('meta.total', 2);
            $this->withSession($session)->getJson($base.'overdue')->assertOk()->assertJsonPath('meta.total', 1)
                ->assertJsonPath('data.0.overdue', true);
            $this->withSession($session)->getJson($base.'upcoming&queue_date=2030-10-27')->assertOk()->assertJsonPath('meta.total', 1);
        });
    }

    public function test_contact_queue_and_sales_report_respect_23_and_25_hour_osk_days(): void
    {
        $cases = [
            [
                'date' => '2030-03-31',
                'now' => '2030-03-31T00:30:00Z',
                'future_follow_up' => '2030-03-31T00:59:59Z',
                'due' => [
                    '2030-03-30T22:59:59Z',
                    '2030-03-30T23:00:00Z',
                    '2030-03-31T00:59:59Z',
                    '2030-03-31T01:00:00Z',
                    '2030-03-31T21:59:59Z',
                    '2030-03-31T22:00:00Z',
                ],
                'day_indexes' => [1, 2, 3, 4],
                'overdue_indexes' => [0, 1],
                'upcoming_indexes' => [2, 3, 4],
            ],
            [
                'date' => '2030-10-27',
                'now' => '2030-10-27T00:45:00Z',
                'future_follow_up' => '2030-10-27T01:30:00Z',
                'due' => [
                    '2030-10-26T21:59:59Z',
                    '2030-10-26T22:00:00Z',
                    '2030-10-27T00:30:00Z',
                    '2030-10-27T01:30:00Z',
                    '2030-10-27T22:59:59Z',
                    '2030-10-27T23:00:00Z',
                ],
                'day_indexes' => [1, 2, 3, 4],
                'overdue_indexes' => [0, 1, 2],
                'upcoming_indexes' => [3, 4],
            ],
        ];

        foreach ($cases as $case) {
            $this->travelTo(new \DateTimeImmutable($case['now']), function () use ($case): void {
                $actor = FoundationSchema::actorWithSalesCrm();
                foreach (['sales_leads.view', 'sales_leads.create', 'sales_lead_tasks.view', 'sales_lead_tasks.manage'] as $permission) {
                    FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
                }
                DB::table('organizations')->where('id', $actor['organization_id'])->update(['timezone' => 'Europe/Warsaw']);

                $service = app(SalesLeadService::class);
                $lead = $service->create($actor['session_id'], [
                    'first_name' => 'Granica',
                    'last_name' => 'DST',
                    'phone' => '500222333',
                    'next_follow_up_at' => $case['future_follow_up'],
                ], (string) Str::uuid7());

                $taskIds = [];
                foreach ($case['due'] as $index => $dueAt) {
                    $task = $service->createTask($actor['session_id'], $lead['id'], [
                        'title' => 'Termin '.($index + 1),
                        'due_at' => $dueAt,
                        'assigned_membership_id' => $actor['membership_id'],
                    ], (string) Str::uuid7());
                    $taskIds[] = $task['id'];
                }

                $session = ['auth_session_id' => $actor['session_id']];
                $base = '/api/v1/sales/leads?contact_queue=';
                $expectedDay = array_map(static fn (int $index): string => $taskIds[$index], $case['day_indexes']);
                $expectedOverdue = array_map(static fn (int $index): string => $taskIds[$index], $case['overdue_indexes']);
                $expectedUpcoming = array_map(static fn (int $index): string => $taskIds[$index], $case['upcoming_indexes']);

                $day = $this->withSession($session)->getJson($base.'day&queue_date='.$case['date'])
                    ->assertOk()->assertJsonPath('meta.timezone', 'Europe/Warsaw');
                $this->assertSame($expectedDay, array_column($day->json('data'), 'task_id'));

                $today = $this->withSession($session)->getJson($base.'today')
                    ->assertOk()->assertJsonPath('meta.timezone', 'Europe/Warsaw');
                $this->assertSame($expectedDay, array_column($today->json('data'), 'task_id'));

                $overdue = $this->withSession($session)->getJson($base.'overdue')->assertOk();
                $this->assertSame($expectedOverdue, array_column($overdue->json('data'), 'task_id'));

                $upcoming = $this->withSession($session)->getJson($base.'upcoming&queue_date='.$case['date'])->assertOk();
                $this->assertSame($expectedUpcoming, array_column($upcoming->json('data'), 'task_id'));

                $overdueLeads = $service->list($actor['session_id'], 1, 25, null, [], null, true, 'created_at', 'asc');
                $this->assertSame(0, $overdueLeads['meta']['total']);
                $upcomingLeads = $service->list($actor['session_id'], 1, 25, null, [], null, false, 'created_at', 'asc');
                $this->assertSame([$lead['id']], array_column($upcomingLeads['data'], 'id'));

                $report = app(SalesReportService::class)->summary($actor['session_id']);
                $this->assertSame('Europe/Warsaw', $report['timezone']);
                $expectedAsOf = CarbonImmutable::parse($case['now'])->setTimezone('Europe/Warsaw')->toIso8601String();
                $this->assertSame($expectedAsOf, $overdue->json('meta.as_of'));
                $this->assertSame($overdue->json('meta.as_of'), $report['as_of']);
                $this->assertSame(count($expectedOverdue), $report['overdue_tasks']);
            });
        }
    }

    public function test_lead_assignment_and_follow_up_tasks_are_permission_gated_tenant_scoped_and_audited(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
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
        $this->assertSame(4, DB::table('sales_lead_lifecycle_events')->where('organization_id', $actor['organization_id'])->where('sales_lead_id', $lead['id'])->count());
        $this->assertSame(3, DB::table('outbox_messages')->where('organization_id', $actor['organization_id'])->whereIn('event_type', [
            'sales_lead.assigned', 'sales_lead_task.created', 'sales_lead_task.completed',
        ])->count());
    }

    public function test_bulk_follow_up_task_completion_is_atomic_versioned_and_preserves_unselected_tasks(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach (['sales_leads.view', 'sales_leads.create', 'sales_lead_tasks.view', 'sales_lead_tasks.manage'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $service = app(SalesLeadService::class);
        $tasks = [];
        foreach ([['Pierwszy', '+48 500 111 201'], ['Drugi', '+48 500 111 202'], ['Trzeci', '+48 500 111 203']] as [$name, $phone]) {
            $lead = $service->create($actor['session_id'], [
                'first_name' => $name,
                'last_name' => 'Kontakt',
                'phone' => $phone,
            ], (string) Str::uuid7());
            $tasks[] = $service->createTask($actor['session_id'], $lead['id'], [
                'title' => 'Kontakt '.$name,
                'due_at' => now()->addDay()->toISOString(),
                'assigned_membership_id' => $actor['membership_id'],
            ], (string) Str::uuid7());
        }

        $result = $service->bulkCompleteTasks($actor['session_id'], [
            ['id' => $tasks[0]['id'], 'expected_version' => 1],
            ['id' => $tasks[1]['id'], 'expected_version' => 1],
        ], (string) Str::uuid7());

        $this->assertSame(2, $result['completed_count']);
        foreach ([$tasks[0], $tasks[1]] as $task) {
            $this->assertDatabaseHas('sales_lead_tasks', [
                'id' => $task['id'],
                'status' => 'completed',
                'version' => 2,
            ]);
            $this->assertNotNull(DB::table('sales_lead_tasks')->where('id', $task['id'])->value('completed_at'));
        }
        $this->assertDatabaseHas('sales_lead_tasks', [
            'id' => $tasks[2]['id'],
            'status' => 'open',
            'version' => 1,
        ]);
        $this->assertSame(2, DB::table('audit_logs')->where('organization_id', $actor['organization_id'])
            ->where('action', 'sales_lead_task.completed')->count());
        $this->assertSame(2, DB::table('sales_lead_lifecycle_events')->where('event_type', 'task_completed')->count());

        try {
            $service->bulkCompleteTasks($actor['session_id'], [
                ['id' => $tasks[0]['id'], 'expected_version' => 2],
                ['id' => $tasks[2]['id'], 'expected_version' => 1],
            ], (string) Str::uuid7());
            $this->fail('A closed task must reject the entire batch.');
        } catch (ResourceDomainException $exception) {
            $this->assertSame(409, $exception->httpStatus);
        }

        $this->assertDatabaseHas('sales_lead_tasks', [
            'id' => $tasks[2]['id'],
            'status' => 'open',
            'version' => 1,
        ]);
        $this->assertSame(2, DB::table('audit_logs')->where('organization_id', $actor['organization_id'])
            ->where('action', 'sales_lead_task.completed')->count());
        $this->assertSame(2, DB::table('sales_lead_lifecycle_events')->where('event_type', 'task_completed')->count());
    }

    public function test_bulk_follow_up_task_completion_rolls_back_all_rows_when_outbox_write_fails(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach (['sales_leads.view', 'sales_leads.create', 'sales_lead_tasks.view', 'sales_lead_tasks.manage'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $service = app(SalesLeadService::class);
        $tasks = [];
        foreach (['RollbackA', 'RollbackB'] as $name) {
            $lead = $service->create($actor['session_id'], [
                'first_name' => $name,
                'last_name' => 'Kontakt',
                'phone' => $name === 'RollbackA' ? '+48 500 111 301' : '+48 500 111 302',
            ], (string) Str::uuid7());
            $tasks[] = $service->createTask($actor['session_id'], $lead['id'], [
                'title' => 'Kontakt '.$name,
                'due_at' => now()->addDay()->toISOString(),
                'assigned_membership_id' => $actor['membership_id'],
            ], (string) Str::uuid7());
        }

        $tables = ['sales_lead_tasks', 'sales_lead_lifecycle_events', 'audit_logs', 'domain_events', 'outbox_messages'];
        $counts = static fn (): array => array_map(static fn (string $table): int => DB::table($table)->count(), $tables);
        $before = $counts();
        $failAt = 'outbox_messages';
        DB::listen(static function (QueryExecuted $query) use (&$failAt): void {
            if ($failAt !== null && str_starts_with($query->sql, 'insert into "'.$failAt.'"')) {
                throw new RuntimeException('Simulated bulk task outbox failure.');
            }
        });

        try {
            $service->bulkCompleteTasks($actor['session_id'], [
                ['id' => $tasks[0]['id'], 'expected_version' => 1],
                ['id' => $tasks[1]['id'], 'expected_version' => 1],
            ], (string) Str::uuid7());
            $this->fail('The batch must roll back when one outbox write fails.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated bulk task outbox failure.', $exception->getMessage());
        } finally {
            $failAt = null;
        }

        $this->assertSame($before, $counts());
        foreach ($tasks as $task) {
            $this->assertDatabaseHas('sales_lead_tasks', [
                'id' => $task['id'],
                'status' => 'open',
                'version' => 1,
                'completed_at' => null,
            ]);
        }
    }

    public function test_bulk_follow_up_task_completion_endpoint_replays_same_idempotency_key_without_duplicate_effects(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach (['sales_leads.view', 'sales_leads.create', 'sales_lead_tasks.view', 'sales_lead_tasks.manage'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $service = app(SalesLeadService::class);
        $selection = [];
        foreach (['ReplayA', 'ReplayB'] as $name) {
            $lead = $service->create($actor['session_id'], [
                'first_name' => $name,
                'last_name' => 'Kontakt',
                'phone' => $name === 'ReplayA' ? '+48 500 111 401' : '+48 500 111 402',
            ], (string) Str::uuid7());
            $task = $service->createTask($actor['session_id'], $lead['id'], [
                'title' => 'Kontakt '.$name,
                'due_at' => now()->addDay()->toISOString(),
                'assigned_membership_id' => $actor['membership_id'],
            ], (string) Str::uuid7());
            $selection[] = ['id' => $task['id'], 'expected_version' => 1];
        }

        $key = (string) Str::uuid7();
        $session = ['auth_session_id' => $actor['session_id']];
        $first = $this->withSession($session)->postJson('/api/v1/sales/lead-tasks/bulk-complete', [
            'tasks' => $selection,
        ], ['Idempotency-Key' => $key])->assertOk()->assertJsonPath('completed_count', 2)->json();
        $second = $this->withSession($session)->postJson('/api/v1/sales/lead-tasks/bulk-complete', [
            'tasks' => $selection,
        ], ['Idempotency-Key' => $key])->assertOk()->assertExactJson($first);

        $this->assertSame(2, DB::table('audit_logs')->where('organization_id', $actor['organization_id'])
            ->where('action', 'sales_lead_task.completed')->count());
        $this->assertSame(2, DB::table('sales_lead_lifecycle_events')->where('event_type', 'task_completed')->count());

        $changed = $selection;
        $changed[0]['expected_version'] = 2;
        $this->withSession($session)->postJson('/api/v1/sales/lead-tasks/bulk-complete', [
            'tasks' => $changed,
        ], ['Idempotency-Key' => $key])->assertStatus(409);
    }

    public function test_task_projection_requires_its_own_permission_and_task_mutations_reject_stale_versions(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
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

    public function test_closing_lead_rolls_back_status_and_existing_tasks_when_cancellation_evidence_fails(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach (['sales_leads.view', 'sales_leads.create', 'sales_leads.transition', 'sales_lead_tasks.manage'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $service = app(SalesLeadService::class);
        $lead = $service->create($actor['session_id'], [
            'first_name' => 'Rollback',
            'last_name' => 'Kontaktów',
            'phone' => '+48 500 111 333',
            'next_follow_up_at' => now()->addDay()->toISOString(),
        ], (string) Str::uuid7());
        $task = $service->createTask($actor['session_id'], $lead['id'], [
            'title' => 'Otwarty kontakt',
            'due_at' => now()->addDay()->toISOString(),
            'assigned_membership_id' => $actor['membership_id'],
        ], (string) Str::uuid7());

        $tables = ['sales_leads', 'sales_lead_tasks', 'sales_lead_lifecycle_events', 'audit_logs', 'domain_events', 'outbox_messages'];
        $counts = static fn (): array => array_map(
            static fn (string $table): int => DB::table($table)->count(),
            $tables,
        );
        $failAt = null;
        DB::listen(static function (QueryExecuted $query) use (&$failAt): void {
            if (
                $failAt !== null
                && str_starts_with($query->sql, 'insert into "'.$failAt.'"')
                && in_array('sales_lead_task.cancelled', $query->bindings, true)
            ) {
                throw new RuntimeException('Simulated task cancellation evidence failure at '.$failAt);
            }
        });

        foreach (['audit_logs', 'outbox_messages'] as $table) {
            $before = $counts();
            $failAt = $table;
            try {
                $service->transition(
                    $actor['session_id'],
                    $lead['id'],
                    'withdrawn',
                    'requested_no_contact',
                    (string) Str::uuid7(),
                    '"v1"',
                );
                $this->fail('Closing a lead must roll back when task cancellation evidence cannot be persisted.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Simulated task cancellation evidence failure at '.$table, $exception->getMessage());
            } finally {
                $failAt = null;
            }

            $this->assertSame($before, $counts());
            $this->assertDatabaseHas('sales_leads', [
                'id' => $lead['id'], 'status' => 'new', 'version' => 1,
            ]);
            $this->assertNotNull(DB::table('sales_leads')->where('id', $lead['id'])->value('next_follow_up_at'));
            $this->assertDatabaseHas('sales_lead_tasks', [
                'id' => $task['id'], 'status' => 'open', 'version' => 1,
            ]);
        }
    }

    public function test_lead_and_task_assignment_reject_revoked_memberships_without_writes(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        $revoked = FoundationSchema::member($actor['organization_id']);
        foreach (['sales_leads.view', 'sales_leads.create', 'sales_leads.assign', 'sales_lead_tasks.manage'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $service = app(SalesLeadService::class);
        $lead = $service->create($actor['session_id'], [
            'first_name' => 'Ola',
            'last_name' => 'Nieaktywny opiekun',
            'phone' => '+48 500 111 222',
        ], (string) Str::uuid7());

        DB::table('organization_memberships')->where('id', $revoked)->update(['status' => 'suspended']);

        try {
            $service->assign($actor['session_id'], $lead['id'], $revoked, (string) Str::uuid7(), '"v1"');
            $this->fail('A lead cannot be assigned to a revoked membership.');
        } catch (ResourceDomainException $exception) {
            $this->assertSame(422, $exception->httpStatus);
        }
        try {
            $service->createTask($actor['session_id'], $lead['id'], [
                'title' => 'Kontakt przez nieaktywnego opiekuna',
                'due_at' => now()->addDay()->toISOString(),
                'assigned_membership_id' => $revoked,
            ], (string) Str::uuid7());
            $this->fail('A task cannot be assigned to a revoked membership.');
        } catch (ResourceDomainException $exception) {
            $this->assertSame(422, $exception->httpStatus);
        }

        $this->assertDatabaseHas('sales_leads', [
            'id' => $lead['id'], 'assigned_membership_id' => null, 'version' => 1,
        ]);
        $this->assertSame(0, DB::table('sales_lead_tasks')->where('sales_lead_id', $lead['id'])->count());
        $this->assertSame(0, DB::table('audit_logs')->where('organization_id', $actor['organization_id'])
            ->whereIn('action', ['sales_lead.assigned', 'sales_lead_task.created'])->count());
        $this->assertSame(0, DB::table('outbox_messages')->where('organization_id', $actor['organization_id'])
            ->whereIn('event_type', ['sales_lead.assigned', 'sales_lead_task.created'])->count());
    }

    public function test_complete_lead_transition_matrix_preserves_evidence_on_every_rejection(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach (['sales_leads.view', 'sales_leads.create', 'sales_leads.transition', 'sales_leads.convert', 'students.create'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $session = $actor['session_id'];
        $service = app(SalesLeadService::class);
        // Independent acceptance cases from docs/sales-crm-leads-design.md, grouped by destination.
        $open = ['new', 'contacted', 'qualified', 'offer_sent'];
        $sources = [
            'new' => ['lost', 'withdrawn'],
            'contacted' => ['new', 'qualified'],
            'qualified' => ['new', 'contacted', 'offer_sent'],
            'offer_sent' => ['contacted', 'qualified'],
            'lost' => $open,
            'withdrawn' => $open,
            'enrolled' => [],
        ];
        $reasons = [
            'new' => ['new_information', 'operator_reopened', 'other'],
            'lost' => ['competitor', 'not_interested', 'price', 'schedule', 'unreachable', 'other'],
            'withdrawn' => ['duplicate_enquiry', 'requested_no_contact', 'other'],
        ];
        $inputs = [null, 'unknown', ...array_unique(array_merge(...array_values($reasons)))];
        $paths = [
            'new' => [],
            'contacted' => ['contacted'],
            'qualified' => ['qualified'],
            'offer_sent' => ['contacted', 'offer_sent'],
            'lost' => ['lost'],
            'withdrawn' => ['withdrawn'],
            'enrolled' => [],
        ];
        foreach ($paths as $from => $path) {
            $lead = $service->create($session, [
                'first_name' => 'Anna',
                'last_name' => 'Testowa',
                'email' => $from.'@example.test',
            ], (string) Str::uuid7());
            foreach ($path as $step) {
                $lead = $service->transition($session, $lead['id'], $step, $reasons[$step][0] ?? null, (string) Str::uuid7(), $service->etag($lead));
            }
            if ($from === 'enrolled') {
                $lead = $service->convert($session, $lead['id'], 'create_student', null, false, (string) Str::uuid7(), $service->etag($lead));
                $this->assertNotNull($lead['converted_student_id']);
            }
            $this->assertSame($from, $lead['status']);
            $before = $this->lifecycleSnapshot();
            foreach ($sources as $to => $allowedFrom) {
                $allowed = in_array($from, $allowedFrom, true);
                $valid = $reasons[$to] ?? [null];
                foreach ($allowed ? $inputs : [$valid[0]] as $reason) {
                    $case = $from.' -> '.$to.' ('.($reason ?? 'no reason').')';
                    $transition = fn () => $service->transition($session, $lead['id'], $to, $reason, (string) Str::uuid7(), $service->etag($lead));
                    if (! $allowed || ! in_array($reason, $valid, true)) {
                        try {
                            $transition();
                            $this->fail('Unexpected acceptance: '.$case);
                        } catch (ResourceDomainException $exception) {
                            $this->assertSame($allowed || $to === 'enrolled' ? 422 : 409, $exception->httpStatus, $case);
                        }
                        $this->assertSame($before, $this->lifecycleSnapshot(), $case);

                        continue;
                    }

                    // Roll back successful probes only. Rejections above must be atomic on their own.
                    DB::beginTransaction();
                    try {
                        $result = $transition();
                        $this->assertSame($to, $result['status'], $case);
                        $this->assertSame($lead['version'] + 1, $result['version'], $case);
                        $this->assertSame($to === 'lost' ? $reason : null, $result['lost_reason_code'], $case);
                        $after = $this->lifecycleSnapshot();
                        foreach (['sales_lead_lifecycle_events', 'audit_logs', 'domain_events', 'outbox_messages'] as $table) {
                            $this->assertCount(count($before[$table]) + 1, $after[$table], $case.' '.$table);
                        }
                        $event = array_values(array_diff($after['sales_lead_lifecycle_events'], $before['sales_lead_lifecycle_events']));
                        $this->assertCount(1, $event);
                        $row = json_decode($event[0], true, flags: JSON_THROW_ON_ERROR);
                        $this->assertSame([$lead['id'], $from, $to, $reason, $actor['membership_id']], [
                            $row['sales_lead_id'], $row['from_status'], $row['to_status'], $row['reason_code'], $row['actor_membership_id'],
                        ], $case);
                    } finally {
                        DB::rollBack();
                    }
                }
            }
        }
    }

    /** @return array<string, list<string>> */
    private function lifecycleSnapshot(): array
    {
        $state = [];
        foreach (['sales_leads', 'students', 'sales_lead_lifecycle_events', 'audit_logs', 'domain_events', 'outbox_messages'] as $table) {
            $state[$table] = [];
            foreach (DB::table($table)->orderBy('id')->get() as $row) {
                $state[$table][] = json_encode($row, JSON_THROW_ON_ERROR);
            }
        }

        return $state;
    }

    public function test_lead_creation_and_edits_are_visible_in_paged_immutable_history_without_contact_values_in_audit(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach (['sales_leads.create', 'sales_leads.view', 'sales_leads.edit'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }

        $service = app(SalesLeadService::class);
        $lead = $service->create($actor['session_id'], [
            'first_name' => 'Historia',
            'last_name' => 'Bezpieczna',
            'phone' => '+48 501 222 333',
            'email' => 'private-contact@example.test',
        ], (string) Str::uuid7());
        $updated = $service->update($actor['session_id'], $lead['id'], [
            'phone' => '+48 501 222 444',
            'email' => 'updated-private-contact@example.test',
        ], (string) Str::uuid7(), '"v1"');

        $events = DB::table('sales_lead_lifecycle_events')->where('organization_id', $actor['organization_id'])
            ->where('sales_lead_id', $lead['id'])->orderBy('event_type')->get();
        $this->assertSame(['created', 'updated'], $events->pluck('event_type')->all());

        $audit = DB::table('audit_logs')->where('organization_id', $actor['organization_id'])
            ->whereIn('action', ['sales_lead.created', 'sales_lead.updated'])->get();
        $this->assertCount(2, $audit);
        foreach ($audit as $entry) {
            $payload = (string) ($entry->before_redacted_json ?? '').' '.(string) ($entry->after_redacted_json ?? '');
            $this->assertStringNotContainsString('private-contact@example.test', $payload);
            $this->assertStringNotContainsString('updated-private-contact@example.test', $payload);
            $this->assertStringNotContainsString('+48 501 222 333', $payload);
            $this->assertStringNotContainsString('+48 501 222 444', $payload);
            $this->assertStringContainsString('"fields"', $payload);
        }
        $outbox = DB::table('outbox_messages')->where('organization_id', $actor['organization_id'])
            ->whereIn('event_type', ['sales_lead.created', 'sales_lead.updated'])->get();
        foreach ($outbox as $message) {
            $this->assertStringNotContainsString('private-contact@example.test', (string) $message->payload);
            $this->assertStringNotContainsString('updated-private-contact@example.test', (string) $message->payload);
            $this->assertStringNotContainsString('+48 501 222 333', (string) $message->payload);
            $this->assertStringNotContainsString('+48 501 222 444', (string) $message->payload);
        }

        for ($index = 0; $index < 105; $index++) {
            DB::table('sales_lead_lifecycle_events')->insert([
                'id' => (string) Str::uuid7(),
                'organization_id' => $actor['organization_id'],
                'sales_lead_id' => $lead['id'],
                'event_type' => 'historical_marker',
                'actor_membership_id' => $actor['membership_id'],
                'request_id' => (string) Str::uuid7(),
                'occurred_at' => now()->subDays($index + 1),
            ]);
        }

        $firstPage = $service->get($actor['session_id'], $lead['id'], 1, 50);
        $secondPage = $service->get($actor['session_id'], $lead['id'], 2, 50);
        $thirdPage = $service->get($actor['session_id'], $lead['id'], 3, 50);
        $this->assertSame(['page' => 1, 'per_page' => 50, 'total' => 107, 'last_page' => 3], $firstPage['activity_meta']);
        $this->assertCount(50, $firstPage['activity']);
        $this->assertCount(50, $secondPage['activity']);
        $this->assertCount(7, $thirdPage['activity']);
        $this->assertContains('created', array_column($firstPage['activity'], 'event_type'));
        $this->assertContains('updated', array_column($firstPage['activity'], 'event_type'));
        $this->assertSame(2, $secondPage['activity_meta']['page']);
        $this->assertSame(2, $updated['version']);
        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/sales/leads/'.$lead['id'].'?activity_page=3&activity_per_page=50')
            ->assertOk()->assertJsonPath('activity_meta.page', 3)->assertJsonPath('activity_meta.total', 107);

        $this->expectException(QueryException::class);
        DB::table('sales_lead_lifecycle_events')->where('id', $events->first()->id)->update(['event_type' => 'tampered']);
    }

    public function test_lead_lifecycle_transitions_require_valid_reasons_and_record_immutable_evidence(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach (['sales_leads.view', 'sales_leads.create', 'sales_leads.transition'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $service = app(SalesLeadService::class);
        $lead = $service->create($actor['session_id'], [
            'first_name' => 'Ola',
            'last_name' => 'Zainteresowana',
            'phone' => '+48 500 222 333',
        ], (string) Str::uuid7());

        $contacted = $service->transition($actor['session_id'], $lead['id'], 'contacted', null, (string) Str::uuid7(), '"v1"');
        $this->assertSame('contacted', $contacted['status']);
        $this->assertSame(2, $contacted['version']);

        try {
            $service->transition($actor['session_id'], $lead['id'], 'lost', null, (string) Str::uuid7(), '"v2"');
            $this->fail('A lost lead must include a controlled reason code.');
        } catch (ResourceDomainException $exception) {
            $this->assertSame(422, $exception->httpStatus);
        }

        $lost = $service->transition($actor['session_id'], $lead['id'], 'lost', 'price', (string) Str::uuid7(), '"v2"');
        $this->assertSame('lost', $lost['status']);
        $this->assertSame('price', $lost['lost_reason_code']);
        $this->assertSame(3, $lost['version']);

        $reopened = $service->transition($actor['session_id'], $lead['id'], 'new', 'new_information', (string) Str::uuid7(), '"v3"');
        $this->assertSame('new', $reopened['status']);
        $this->assertNull($reopened['lost_reason_code']);
        $this->assertSame(4, $reopened['version']);

        $events = DB::table('sales_lead_lifecycle_events')->where('organization_id', $actor['organization_id'])
            ->where('sales_lead_id', $lead['id'])->orderBy('occurred_at')->get();
        $this->assertCount(4, $events);
        $this->assertSame('created', $events[0]->event_type);
        $this->assertSame(['new', 'contacted', 'lost'], [$events[1]->from_status, $events[1]->to_status, $events[2]->to_status]);
        $this->assertSame('price', $events[2]->reason_code);
        $this->assertSame('new_information', $events[3]->reason_code);
        $activityProjection = $service->get($actor['session_id'], $lead['id'])['activity'];
        $this->assertCount(4, $activityProjection);
        $this->assertContains('price', array_column($activityProjection, 'reason_code'));
        $this->assertContains('new_information', array_column($activityProjection, 'reason_code'));
        $this->assertSame(['status_transitioned', 'status_transitioned', 'status_transitioned', 'created'], array_column($activityProjection, 'event_type'));
        $this->assertSame(3, DB::table('audit_logs')->where('organization_id', $actor['organization_id'])->where('action', 'sales_lead.status_changed')->count());
        $this->assertSame(3, DB::table('outbox_messages')->where('organization_id', $actor['organization_id'])->where('event_type', 'sales_lead.status_changed')->count());
    }

    public function test_lead_lifecycle_transitions_enforce_permissions_tenant_scope_and_state_graph(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        $other = FoundationSchema::actorWithSalesCrm();
        FoundationSchema::grant($actor['membership_id'], 'sales_leads.view', ['organization']);
        FoundationSchema::grant($actor['membership_id'], 'sales_leads.create', ['organization']);
        FoundationSchema::grant($other['membership_id'], 'sales_leads.transition', ['organization']);
        $service = app(SalesLeadService::class);
        $lead = $service->create($actor['session_id'], [
            'first_name' => 'Piotr',
            'last_name' => 'Kandydat',
            'email' => 'piotr.candidate@example.test',
        ], (string) Str::uuid7());

        try {
            $service->transition($actor['session_id'], $lead['id'], 'contacted', null, (string) Str::uuid7(), '"v1"');
            $this->fail('Lead transition must require sales_leads.transition.');
        } catch (AuthorizationException) {
            $this->assertSame('new', DB::table('sales_leads')->where('id', $lead['id'])->value('status'));
        }

        FoundationSchema::grant($actor['membership_id'], 'sales_leads.transition', ['organization']);
        try {
            $service->transition($actor['session_id'], $lead['id'], 'offer_sent', null, (string) Str::uuid7(), '"v1"');
            $this->fail('A new lead cannot skip directly to offer_sent.');
        } catch (ResourceDomainException $exception) {
            $this->assertSame(409, $exception->httpStatus);
        }

        try {
            $service->transition($other['session_id'], $lead['id'], 'contacted', null, (string) Str::uuid7(), '"v1"');
            $this->fail('A foreign tenant must not transition this lead.');
        } catch (ResourceDomainException $exception) {
            $this->assertSame(404, $exception->httpStatus);
        }

        try {
            $service->transition($actor['session_id'], $lead['id'], 'contacted', null, (string) Str::uuid7(), '"v9"');
            $this->fail('A stale lead version must be rejected.');
        } catch (ResourceDomainException $exception) {
            $this->assertSame(409, $exception->httpStatus);
        }
    }

    public function test_withdrawn_lead_requires_reason_and_blocks_new_follow_up_tasks(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        $assigneeId = FoundationSchema::member($actor['organization_id']);
        foreach (['sales_leads.view', 'sales_leads.create', 'sales_leads.edit', 'sales_leads.transition', 'sales_lead_tasks.view', 'sales_lead_tasks.manage'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $service = app(SalesLeadService::class);
        $lead = $service->create($actor['session_id'], [
            'first_name' => 'Maja',
            'last_name' => 'Testowa',
            'phone' => '+48 500 444 555',
            'next_follow_up_at' => now()->addDay()->toISOString(),
        ], (string) Str::uuid7());

        $existingTask = $service->createTask($actor['session_id'], $lead['id'], [
            'title' => 'Oddzwonić przed wycofaniem',
            'due_at' => now()->addDay()->toISOString(),
            'assigned_membership_id' => $assigneeId,
        ], (string) Str::uuid7());

        $withdrawn = $service->transition($actor['session_id'], $lead['id'], 'withdrawn', 'requested_no_contact', (string) Str::uuid7(), '"v1"');
        $this->assertSame('withdrawn', $withdrawn['status']);
        $this->assertNull($withdrawn['next_follow_up_at']);
        $this->assertDatabaseHas('sales_lead_tasks', [
            'id' => $existingTask['id'], 'status' => 'cancelled', 'version' => 2,
        ]);
        $this->assertSame('cancelled', $service->listTasks($actor['session_id'], $lead['id'])[0]['status']);
        $this->assertDatabaseHas('audit_logs', [
            'organization_id' => $actor['organization_id'], 'action' => 'sales_lead_task.cancelled',
        ]);
        $this->assertDatabaseHas('sales_lead_lifecycle_events', [
            'organization_id' => $actor['organization_id'], 'sales_lead_id' => $lead['id'], 'event_type' => 'task_cancelled',
        ]);
        $upcoming = $service->list($actor['session_id'], 1, 25, null, [], null, false, 'created_at', 'desc');
        $this->assertSame([], $upcoming['data']);
        $past = $service->create($actor['session_id'], [
            'first_name' => 'Ewa',
            'last_name' => 'Testowa',
            'email' => 'past@example.test',
            'next_follow_up_at' => now()->subDay()->toISOString(),
        ], (string) Str::uuid7());
        $service->transition($actor['session_id'], $past['id'], 'withdrawn', 'requested_no_contact', (string) Str::uuid7(), '"v1"');
        $overdue = $service->list($actor['session_id'], 1, 25, null, [], null, true, 'created_at', 'desc');
        $this->assertSame([], $overdue['data']);
        $this->assertSame(0, DB::table('sales_lead_contact_consents')->where('sales_lead_id', $lead['id'])->count());

        try {
            $service->update($actor['session_id'], $lead['id'], [
                'next_follow_up_at' => now()->addDays(2)->toISOString(),
            ], (string) Str::uuid7(), '"v2"');
            $this->fail('A withdrawn lead must not receive another scheduled contact.');
        } catch (ResourceDomainException $exception) {
            $this->assertSame(422, $exception->httpStatus);
        }
        $this->assertDatabaseHas('sales_leads', ['id' => $lead['id'], 'version' => 2]);

        try {
            $service->createTask($actor['session_id'], $lead['id'], [
                'title' => 'Oddzwonić',
                'due_at' => now()->addDay()->toISOString(),
                'assigned_membership_id' => $assigneeId,
            ], (string) Str::uuid7());
            $this->fail('A withdrawn lead must not receive new non-essential follow-up tasks.');
        } catch (ResourceDomainException $exception) {
            $this->assertSame(422, $exception->httpStatus);
        }

        $reopened = $service->transition($actor['session_id'], $lead['id'], 'new', 'operator_reopened', (string) Str::uuid7(), '"v2"');
        $this->assertSame('new', $reopened['status']);
        $this->assertNull($reopened['next_follow_up_at']);
        $this->assertDatabaseHas('sales_lead_tasks', ['id' => $existingTask['id'], 'status' => 'cancelled', 'version' => 2]);
        $newTask = $service->createTask($actor['session_id'], $lead['id'], [
            'title' => 'Nowy kontakt po wznowieniu',
            'due_at' => now()->addDays(2)->toISOString(),
            'assigned_membership_id' => $assigneeId,
        ], (string) Str::uuid7());
        $this->assertSame('open', $newTask['status']);
    }

    public function test_office_access_matrix_in_existing_school_does_not_infer_crm_access_from_other_duties(): void
    {
        $owner = FoundationSchema::actorWithSalesCrm();
        $sales = '/api/v1/sales/leads?q=Kowalska';
        $report = '/api/v1/sales/report';
        $this->withSession(['auth_session_id' => $owner['session_id']])->getJson($sales)->assertForbidden();
        FoundationSchema::grant($owner['membership_id'], 'sales_leads.create', ['organization']);
        app(SalesLeadService::class)->create($owner['session_id'], [
            'first_name' => 'Ewa', 'last_name' => 'Kowalska', 'phone' => '500333222',
        ], (string) Str::uuid7());
        $org = $owner['organization_id'];
        // Explicit synthetic grants describe test cases, not production role defaults.
        foreach ([
            'office' => ['sales_leads.view', 'sales_lead_tasks.view'],
            'instructor' => ['students.view', 'courses.view'],
            'accounting' => ['student_finance.view'],
        ] as $role => $permissions) {
            $member = FoundationSchema::member($org);
            $id = (string) Str::uuid7();
            DB::table('auth_sessions')->insert([
                'id' => $id, 'organization_membership_id' => $member,
                'user_id' => DB::table('organization_memberships')->where('id', $member)->value('user_id'),
                'token_or_framework_session_hash' => hash('sha256', $id), 'created_at' => now(),
            ]);
            $session = ['auth_session_id' => $id];
            $this->withSession($session)->getJson($sales)->assertForbidden();
            foreach ($permissions as $permission) {
                FoundationSchema::grant($member, $permission, [$role === 'instructor' ? 'assigned_students' : 'organization']);
            }
            if ($role === 'office') {
                $this->withSession($session)->getJson($sales)->assertOk()->assertJsonPath('meta.total', 1);
                $this->withSession($session)->getJson($report)->assertOk()->assertJsonPath('total', 1);
                FoundationSchema::grant($member, 'sales_leads.view', []);
            }
            $this->withSession($session)->getJson($sales)->assertForbidden()->assertJsonMissingPath('data');
            $this->withSession($session)->getJson($report)->assertForbidden()->assertJsonMissingPath('total');
            $this->withSession($session)->getJson('/api/v1/notifications')->assertOk()->assertJsonPath('meta.total', 0);
        }
    }

    public function test_new_sales_permissions_are_default_deny(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm(false);

        try {
            app(SalesLeadService::class)->list($actor['session_id'], 1, 25, null, [], null, null, null, 'desc');
            $this->fail('Sales lead access must be denied without an explicit permission grant.');
        } catch (AuthorizationException) {
            $this->assertSame(0, DB::table('sales_leads')->where('organization_id', $actor['organization_id'])->count());
        }
    }

    public function test_conversion_rolls_back_student_and_events_on_audit_or_outbox_failure(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach (['sales_leads.create', 'sales_leads.view', 'sales_leads.convert', 'students.create', 'students.view'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $service = app(SalesLeadService::class);
        $lead = $service->create($actor['session_id'], [
            'first_name' => 'Ewa',
            'last_name' => 'Testowa',
            'phone' => '+48 500 111 222',
            'email' => 'rollback@example.test',
        ], (string) Str::uuid7());

        $tables = ['students', 'sales_lead_lifecycle_events', 'audit_logs', 'domain_events', 'outbox_messages'];
        $counts = static fn (): array => array_map(static fn (string $table): int => DB::table($table)->count(), $tables);
        $before = $counts();
        $failAt = null;
        DB::listen(static function (QueryExecuted $query) use (&$failAt): void {
            if ($failAt !== null && str_starts_with($query->sql, 'insert into "'.$failAt.'"') && in_array('sales_lead.converted', $query->bindings, true)) {
                throw new RuntimeException('Simulated failure after '.$failAt);
            }
        });

        foreach (['audit_logs', 'outbox_messages'] as $table) {
            $failAt = $table;
            try {
                $service->convert($actor['session_id'], $lead['id'], 'create_student', null, false, (string) Str::uuid7(), '"v1"');
                $this->fail('The conversion must stop on failure of '.$table);
            } catch (RuntimeException $exception) {
                $this->assertSame('Simulated failure after '.$table, $exception->getMessage());
            } finally {
                $failAt = null;
            }
            $this->assertSame($before, $counts());
            $this->assertDatabaseHas('sales_leads', [
                'id' => $lead['id'],
                'status' => 'new',
                'version' => 1,
                'converted_student_id' => null,
            ]);
        }

        $converted = $service->convert($actor['session_id'], $lead['id'], 'create_student', null, false, (string) Str::uuid7(), '"v1"');
        $this->assertSame('enrolled', $converted['status']);
        $this->assertSame($before[0] + 1, DB::table('students')->count());
    }

    public function test_duplicate_lookup_scopes_contacts_and_rechecks_candidates_before_linking(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        $other = FoundationSchema::actorWithSalesCrm();
        $session = $actor['session_id'];
        foreach (['sales_leads.create', 'sales_leads.view', 'sales_leads.convert', 'students.create', 'students.view'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        FoundationSchema::grant($other['membership_id'], 'students.create', ['organization']);
        $service = app(SalesLeadService::class);
        $students = app(StudentService::class);
        $family = ['first_name' => 'Anna', 'last_name' => 'Testowa', 'phone' => '+48 (500) 123-456'];
        $parent = $students->create($session, $family, (string) Str::uuid7());
        $mail = ['first_name' => 'Jan', 'last_name' => 'Testowy', 'contact_email' => 'Jan@Example.test'];
        $archived = $students->create($session, $mail, (string) Str::uuid7());
        DB::table('students')->where('id', $archived['id'])->update([
            'archived_at' => now(),
            'archived_by_user_id' => $actor['user_id'],
        ]);
        $foreign = $students->create($other['session_id'], $family + $mail, (string) Str::uuid7());
        $lead = $service->create($session, [
            'first_name' => 'Ewa',
            'last_name' => 'Testowa',
            'phone' => '+48500123456',
            'email' => 'JAN@example.test',
        ], (string) Str::uuid7());

        DB::insert(<<<'SQL'
            INSERT INTO students (id, organization_id, first_name, last_name, phone, no_pesel_declared, version, created_at, updated_at)
            SELECT gen_random_uuid(), ?, 'Test', 'Synthetic', '600' || lpad(n::text, 6, '0'), false, 1, now(), now()
            FROM generate_series(1, 10000) AS n
            SQL, [$actor['organization_id']]);
        DB::enableQueryLog();
        try {
            $start = hrtime(true);
            $matches = $service->duplicateCandidates($session, $lead['id']);
            $elapsed = (hrtime(true) - $start) / 1000000;
            $queries = collect(DB::getQueryLog())->filter(static fn ($entry): bool => str_contains($entry['query'], 'from "students"'));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        fwrite(STDERR, sprintf("A08 lookup: 10002 local students, %d candidates, %.2f ms\n", count($matches), $elapsed));
        $this->assertCount(1, $queries);
        $this->assertStringContainsString('regexp_replace', $queries->first()['query']);
        $this->assertEqualsCanonicalizing([
            ['id' => $parent['id'], 'first_name' => 'Anna', 'last_name' => 'Testowa', 'archived' => false],
            ['id' => $archived['id'], 'first_name' => 'Jan', 'last_name' => 'Testowy', 'archived' => true],
        ], $matches);

        $attach = fn (string $id) => $service->convert($session, $lead['id'], 'attach_existing_student', $id, false, (string) Str::uuid7(), '"v1"');
        try {
            $attach($parent['id']);
            $this->fail('Read access alone must not permit linking.');
        } catch (AuthorizationException) {
            $this->assertNull(DB::table('sales_leads')->where('id', $lead['id'])->value('converted_student_id'));
        }
        FoundationSchema::grant($actor['membership_id'], 'students.edit', ['organization']);
        FoundationSchema::grant($actor['membership_id'], 'students.view', ['assigned_students']);
        $this->assertSame([], $service->duplicateCandidates($session, $lead['id']));
        try {
            $attach($parent['id']);
            $this->fail('Unassigned student must be hidden.');
        } catch (ResourceDomainException $exception) {
            $this->assertSame(404, $exception->httpStatus);
        }
        FoundationSchema::grant($actor['membership_id'], 'students.view', ['organization']);
        foreach ([$foreign['id'], $archived['id']] as $id) {
            try {
                $attach($id);
                $this->fail('Archived or foreign student must not be linked.');
            } catch (ResourceDomainException $exception) {
                $this->assertSame(404, $exception->httpStatus);
            }
        }
        DB::table('students')->where('id', $parent['id'])->update(['phone' => '700111111']);
        try {
            $attach($parent['id']);
            $this->fail('A stale candidate must be checked again.');
        } catch (ResourceDomainException $exception) {
            $this->assertSame(409, $exception->httpStatus);
        }
        $this->assertSame(1, DB::table('sales_leads')->where('id', $lead['id'])->value('version'));
        $this->assertSame(0, DB::table('sales_lead_lifecycle_events')->where('to_status', 'enrolled')->count());
        $child = $service->create($session, ['first_name' => 'Ewa', 'last_name' => 'Testowa', 'phone' => '700 111 111'], (string) Str::uuid7());
        try {
            $service->convert($session, $child['id'], 'create_student', null, false, (string) Str::uuid7(), '"v1"');
            $this->fail('Shared phone requires an explicit decision.');
        } catch (ResourceDomainException $exception) {
            $this->assertSame(409, $exception->httpStatus);
        }
        $created = $service->convert($session, $child['id'], 'create_student', null, true, (string) Str::uuid7(), '"v1"');
        $this->assertNotSame($parent['id'], $created['converted_student_id']);
        $this->assertSame('Ewa', DB::table('students')->where('id', $created['converted_student_id'])->value('first_name'));
        $this->assertSame('Anna', DB::table('students')->where('id', $parent['id'])->value('first_name'));
    }

    public function test_two_staff_converting_the_same_lead_concurrently_create_one_student(): void
    {
        $first = FoundationSchema::actorWithSalesCrm(false);
        $second = FoundationSchema::actorWithSalesCrm(false);
        $org = $first['organization_id'];
        DB::table('organization_memberships')->where('id', $second['membership_id'])->update(['organization_id' => $org]);
        foreach ([$first, $second] as $staff) {
            foreach (['sales_leads.view', 'sales_leads.convert', 'students.create'] as $permission) {
                FoundationSchema::grant($staff['membership_id'], $permission, ['organization']);
            }
        }
        FoundationSchema::grant($first['membership_id'], 'sales_leads.create', ['organization']);
        $lead = app(SalesLeadService::class)->create($first['session_id'], [
            'first_name' => 'Anna',
            'last_name' => 'Testowa',
            'email' => 'race@example.test',
        ], (string) Str::uuid7());

        $workers = [];
        $keys = [(string) Str::uuid7(), (string) Str::uuid7()];
        $this->assertNotSame($keys[0], $keys[1]);
        try {
            // Hold the common lock until both commands are demonstrably queued in PostgreSQL.
            DB::beginTransaction();
            DB::table('organizations')->where('id', $org)->lockForUpdate()->firstOrFail();
            foreach ([$first, $second] as $i => $staff) {
                $worker = new Process([PHP_BINARY, base_path('tests/Support/sales-conversion-worker.php')], base_path(), ['APP_ENV' => 'testing']);
                $worker->setInput(json_encode([
                    'connection' => DB::connection()->getConfig(),
                    'lead' => $lead['id'],
                    'session' => $staff['session_id'],
                    'key' => $keys[$i],
                ], JSON_THROW_ON_ERROR));
                $worker->start();
                $workers[] = $worker;
            }
            $deadline = microtime(true) + 20;
            do {
                foreach ($workers as $worker) {
                    if (! $worker->isRunning()) {
                        $this->fail('Worker exited before barrier: '.$worker->getErrorOutput().$worker->getOutput());
                    }
                }
                DB::selectOne('select pg_stat_clear_snapshot()');
                $waiting = DB::table('pg_stat_activity')->whereIn('application_name', $keys)
                    ->where('wait_event_type', 'Lock')->where('query', 'like', '%organizations%')
                    ->distinct()->count('pid');
                if ($waiting === 2) {
                    break;
                }
                usleep(20000);
            } while (microtime(true) < $deadline);
            $this->assertSame(2, $waiting, 'Both staff sessions must overlap before releasing the lock.');
            DB::commit();

            $results = [];
            foreach ($workers as $worker) {
                $this->assertSame(0, $worker->wait(), $worker->getErrorOutput().$worker->getOutput());
                $results[] = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            foreach ($workers as $worker) {
                $worker->stop(1);
            }
        }

        $this->assertEqualsCanonicalizing([200, 409], array_column($results, 'status'), json_encode($results, JSON_THROW_ON_ERROR));
        $responses = array_column($results, 'body', 'status');
        $this->assertSame('RESOURCE_VERSION_CONFLICT', $responses[409]['error']['code']);
        $student = DB::table('students')->sole();
        $row = DB::table('sales_leads')->where('id', $lead['id'])->sole();
        $this->assertSame($org, $student->organization_id);
        $this->assertSame($student->id, $responses[200]['converted_student_id']);
        $this->assertSame($student->id, $row->converted_student_id);
        $this->assertSame('enrolled', $row->status);
        $this->assertSame(2, (int) $row->version);
        $this->assertSame(1, DB::table('sales_lead_lifecycle_events')->where('sales_lead_id', $lead['id'])->where('to_status', 'enrolled')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('organization_id', $org)->where('action', 'sales_lead.converted')->count());
        foreach (['domain_events', 'outbox_messages'] as $table) {
            $this->assertSame(1, DB::table($table)->where('organization_id', $org)->where('event_type', 'sales_lead.converted')->count());
        }
        $this->assertSame(1, DB::table('idempotency_records')->whereIn('idempotency_key', $keys)->count());
    }

    public function test_sales_http_isolates_schools_even_after_session_membership_changes(): void
    {
        $first = FoundationSchema::actorWithSalesCrm();
        $second = FoundationSchema::actorWithSalesCrm();
        $alternate = (string) Str::uuid7();
        DB::table('organization_memberships')->insert([
            'id' => $alternate, 'organization_id' => $second['organization_id'], 'user_id' => $first['user_id'],
            'status' => 'active', 'is_owner' => false, 'version' => 1, 'authorization_version' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ([$first['membership_id'], $second['membership_id'], $alternate] as $member) {
            foreach (['sales_leads.view', 'sales_leads.create', 'sales_leads.edit', 'sales_leads.assign',
                'sales_leads.transition', 'sales_leads.convert', 'sales_lead_tasks.view', 'sales_lead_tasks.manage',
                'students.view', 'students.create', 'students.edit', 'locations.view'] as $permission) {
                FoundationSchema::grant($member, $permission, ['organization']);
            }
        }
        $session = ['auth_session_id' => $first['session_id']];
        $base = '/api/v1/sales/leads';
        $locations = [];
        $leads = [];
        $tasks = [];
        $students = [];
        $contact = ['first_name' => 'Anna', 'last_name' => 'Testowa', 'phone' => '500600700'];
        $crm = app(SalesLeadService::class);
        foreach ([$first, $second] as $i => $school) {
            $locations[$i] = (string) Str::uuid7();
            DB::table('locations')->insert([
                'id' => $locations[$i], 'organization_id' => $school['organization_id'], 'type_code' => 'branch',
                'name' => 'Oddział '.$i, 'street_and_number' => 'Testowa 1', 'postal_code' => '00-001',
                'city_name' => 'Warszawa', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $students[$i] = app(StudentService::class)->create($school['session_id'], $contact, (string) Str::uuid7())['id'];
            $leads[$i] = $crm->create($school['session_id'], $contact + [
                'source_code' => $i === 0 ? 'web' : 'phone',
                'preferred_location_id' => $locations[$i],
                'assigned_membership_id' => $school['membership_id'],
            ], (string) Str::uuid7())['id'];
            $tasks[$i] = $crm->createTask($school['session_id'], $leads[$i], [
                'title' => 'Kontakt '.$i, 'due_at' => now()->addDay()->toIso8601String(),
                'assigned_membership_id' => $school['membership_id'],
            ], (string) Str::uuid7())['id'];
        }

        $snapshot = fn (): array => [
            $this->lifecycleSnapshot(),
            DB::table('sales_lead_tasks')->orderBy('id')->get()->toJson(),
            DB::table('idempotency_records')->count(),
        ];
        $before = $snapshot();
        $local = $base.'/'.$leads[0];
        $task = ['title' => 'Kontakt', 'assigned_membership_id' => $first['membership_id'], 'due_at' => now()->addDay()->toIso8601String()];
        $missing = (string) Str::uuid7();
        $cases = [
            ['GET', $base.'/%s', [], $leads[1]],
            ['GET', $base.'/%s/duplicate-candidates', [], $leads[1]],
            ['GET', $base.'/%s/tasks', [], $leads[1]],
            ['PATCH', $base.'/%s', ['first_name' => 'Maria'], $leads[1]],
            ['POST', $base.'/%s/assign', ['assigned_membership_id' => $first['membership_id']], $leads[1]],
            ['POST', $base.'/%s/transitions', ['target_status' => 'contacted'], $leads[1]],
            ['POST', $base.'/%s/tasks', $task, $leads[1]],
            ['POST', $base.'/%s/convert', ['mode' => 'create_student'], $leads[1]],
            ['POST', $local.'/convert', ['mode' => 'attach_existing_student', 'student_id' => '%s'], $students[1]],
            ['POST', $local.'/tasks', ['task_id' => '%s', 'action' => 'complete', 'expected_version' => 1], $tasks[1]],
            ['POST', $local.'/tasks', ['task_id' => '%s', 'action' => 'cancel', 'expected_version' => 1], $tasks[1]],
            ['POST', $local.'/assign', ['assigned_membership_id' => '%s'], $second['membership_id'], 422],
            ['POST', $local.'/tasks', ['assigned_membership_id' => '%s'] + $task, $second['membership_id'], 422],
            ['POST', $base, $contact + ['preferred_location_id' => '%s'], $locations[1], 422],
            ['PATCH', $local, ['preferred_location_id' => '%s'], $locations[1], 422],
        ];
        foreach ($cases as $case) {
            [$method, $url, $payload, $foreign] = $case;
            $responses = [];
            foreach ([$missing, $foreign] as $id) {
                $body = array_map(static fn ($value) => $value === '%s' ? $id : $value, $payload);
                $response = $this->withSession($session)->json($method, str_replace('%s', $id, $url), $body, [
                    'Idempotency-Key' => (string) Str::uuid7(), 'If-Match' => '"v1"',
                ])->assertStatus($case[4] ?? 404);
                $json = $response->json();
                unset($json['error']['request_id']);
                $responses[] = $json;
            }
            $this->assertSame($responses[0], $responses[1], $method.' '.$url);
            $this->assertSame($before, $snapshot());
        }

        $authorizer = app(TenantAuthorizer::class);
        $tab = ['X-Office-Context' => TenantAuthorizer::officeContext($authorizer->activeMembershipForSession($first['session_id']))];
        $this->withSession($session)->getJson($base, $tab)->assertOk();
        // Simulate the active membership changing underneath the same authenticated session.
        foreach ([0, 1, 0] as $i) {
            DB::table('auth_sessions')->where('id', $first['session_id'])->update([
                'organization_membership_id' => $i === 0 ? $first['membership_id'] : $alternate,
            ]);
            $get = fn (string $url) => $this->withSession($session)->getJson($url)->assertOk()->json();
            $path = $base.'/'.$leads[$i];
            if ($i === 1) {
                foreach ([$base, '/api/v1/sales/report', '/api/v1/students', '/api/v1/private-views/leads', '/api/v1/locations'] as $url) {
                    $this->withSession($session)->getJson($url, $tab)->assertStatus(409)
                        ->assertJsonPath('error.code', 'OFFICE_CONTEXT_CHANGED')->assertJsonMissingPath('data');
                }
                $this->withSession($session)->postJson($base, $contact, $tab + ['Idempotency-Key' => (string) Str::uuid7()])
                    ->assertStatus(409)->assertJsonPath('error.code', 'OFFICE_CONTEXT_CHANGED');
                $this->assertSame($before, $snapshot());
            }
            $this->assertSame([$leads[$i]], array_column($get($base)['data'], 'id'));
            $this->assertSame($locations[$i], $get($path)['preferred_location_id']);
            $this->assertSame([$locations[$i]], array_column($get('/api/v1/locations'), 'id'));
            $this->assertSame([$tasks[$i]], array_column($get($path.'/tasks')['data'], 'id'));
            $this->assertSame([$students[$i]], array_column($get($path.'/duplicate-candidates')['data'], 'id'));
            $members = $i === 0 ? [$first['membership_id']] : [$second['membership_id'], $alternate];
            $this->assertEqualsCanonicalizing($members, array_column($get('/api/v1/sales/members')['data'], 'id'));
            $report = $get('/api/v1/sales/report');
            $this->assertSame(1, $report['total']);
            $this->assertSame([$members[0]], array_column($report['by_assignee'], 'assigned_membership_id'));
            $this->assertSame([$i === 0 ? 'web' : 'phone'], array_column($report['by_source'], 'source_code'));
            $this->withSession($session)->getJson($base.'/'.$leads[1 - $i])->assertNotFound();
        }
    }

    public function test_office_context_is_a_precondition_and_never_grants_access(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        $session = ['auth_session_id' => $actor['session_id']];
        $membership = DB::table('organization_memberships')->where('id', $actor['membership_id']);
        $headers = static fn (): array => ['X-Office-Context' => TenantAuthorizer::officeContext(
            app(TenantAuthorizer::class)->activeMembershipForSession($actor['session_id']),
        )];
        $url = '/api/v1/sales/leads';
        $this->withSession($session)->getJson($url, $headers())->assertForbidden();
        FoundationSchema::grant($actor['membership_id'], 'sales_leads.view', ['organization']);
        $old = $headers();
        $this->withSession($session)->getJson($url, $old)->assertOk();
        FoundationSchema::grant($actor['membership_id'], 'sales_leads.view', []);
        $membership->increment('authorization_version');
        $this->withSession($session)->getJson($url, $old)->assertStatus(409)->assertJsonPath('error.code', 'OFFICE_CONTEXT_CHANGED');
        $fresh = $headers();
        $this->withSession($session)->getJson($url, $fresh)->assertForbidden();
        $membership->update(['status' => 'suspended']);
        $this->withSession($session)->getJson($url, $fresh)->assertForbidden()->assertJsonPath('error.code', 'OFFICE_CONTEXT_CHANGED');
    }

    public function test_sales_http_operations_and_replays_require_current_grants_scopes_and_active_membership(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm(false);
        $member = $actor['membership_id'];
        $session = ['auth_session_id' => $actor['session_id']];
        $view = 'sales_leads.view';
        $tasks = 'sales_lead_tasks.view';
        $manage = 'sales_lead_tasks.manage';
        $assign = 'sales_leads.assign';
        $base = '/api/v1/sales/leads';
        $members = '/api/v1/sales/members';
        $this->withSession($session)->getJson($base)->assertForbidden();
        foreach ([$view, $tasks] as $permission) {
            FoundationSchema::grant($member, $permission, ['organization']);
        }
        $this->withSession($session)->getJson($base)->assertOk();
        $this->withSession($session)->getJson($members)->assertForbidden();
        FoundationSchema::grant($member, $manage, ['organization']);
        $this->withSession($session)->getJson($members)->assertOk();
        FoundationSchema::grant($member, $manage, []);
        foreach ([$assign, 'sales_leads.create', 'sales_leads.edit', 'sales_leads.transition', 'sales_leads.convert', 'students.create', 'students.view'] as $permission) {
            FoundationSchema::grant($member, $permission, ['organization']);
        }
        $this->withSession($session)->getJson($members)->assertOk();
        FoundationSchema::grant($member, $manage, ['organization']);
        $membership = DB::table('organization_memberships')->where('id', $member);
        $snapshot = fn (): array => [
            $this->lifecycleSnapshot(),
            DB::table('sales_lead_tasks')->orderBy('id')->get()->toJson(),
            DB::table('idempotency_records')->count(),
        ];
        $check = function (string $method, string $url, array $body, array $rights, int $status = 200, int $version = 1) use ($session, $membership, $member, $snapshot): array {
            $headers = ['Idempotency-Key' => (string) Str::uuid7(), 'If-Match' => '"v'.$version.'"'];
            $send = fn () => $this->withSession($session)->json($method, $url, $body, $headers);
            $before = $snapshot();
            foreach ($rights as $permission) {
                FoundationSchema::grant($member, $permission, []);
                $send()->assertForbidden();
                FoundationSchema::grant($member, $permission, ['organization']);
            }
            $this->assertSame($before, $snapshot(), $url);
            $response = $send()->assertStatus($status);
            $after = $snapshot();
            if ($method === 'POST') {
                $send()->assertStatus($status)->assertExactJson($response->json());
                if (preg_match('~/leads/[^/]+/(assign|transitions|tasks)$~', $url, $route)) {
                    $different = '/api/v1/sales/leads/'.Str::uuid7().'/'.$route[1];
                    $this->withSession($session)->postJson($different, $body, $headers)
                        ->assertStatus(409)->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSED_WITH_DIFFERENT_PAYLOAD');
                }
            }
            foreach ($rights as $permission) {
                $grant = DB::table('membership_permissions')->where('membership_id', $member)->where('permission_code', $permission);
                $grant->update(['granted' => false]);
                $send()->assertForbidden()->assertJsonMissingPath('id')->assertJsonMissingPath('data');
                $grant->update(['granted' => true]);
                FoundationSchema::grant($member, $permission, []);
                $send()->assertForbidden();
                FoundationSchema::grant($member, $permission, ['organization']);
            }
            $membership->update(['status' => 'suspended']);
            $send()->assertForbidden();
            $membership->update(['status' => 'active']);
            $this->assertSame($after, $snapshot(), $url);

            return $response->json();
        };

        $lead = $check('POST', $base, ['first_name' => 'Anna', 'last_name' => 'Testowa', 'phone' => '500600700'], [$view, 'sales_leads.create'], 201);
        $path = $base.'/'.$lead['id'];
        $check('GET', $base, [], [$view]);
        $check('GET', $path, [], [$view]);
        $check('GET', $members, [], [$view]);
        $check('GET', '/api/v1/sales/report', [], [$view, $tasks]);
        $check('GET', $path.'/duplicate-candidates', [], [$view, 'students.view']);
        $check('PATCH', $path, ['first_name' => 'Maria'], [$view, 'sales_leads.edit']);
        $check('POST', $path.'/assign', ['assigned_membership_id' => $member], [$view, $assign], 200, 2);
        $check('POST', $path.'/transitions', ['target_status' => 'contacted'], [$view, 'sales_leads.transition'], 200, 3);
        $check('GET', $path.'/tasks', [], [$tasks]);
        foreach (['complete', 'cancel'] as $action) {
            $task = $check('POST', $path.'/tasks', [
                'title' => 'Telefon '.$action,
                'assigned_membership_id' => $member,
                'due_at' => now()->addDay()->toIso8601String(),
            ], [$tasks, $manage], 201);
            $check('POST', $path.'/tasks', ['task_id' => $task['id'], 'action' => $action, 'expected_version' => 1], [$tasks, $manage]);
        }
        $check('POST', $path.'/convert', ['mode' => 'create_student'], [$view, 'sales_leads.convert', 'students.create'], 200, 4);
    }

    public function test_http_create_and_convert_retries_require_current_permissions_and_do_not_repeat_writes(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach (['sales_leads.create', 'sales_leads.assign', 'sales_leads.view', 'sales_leads.convert', 'students.create'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $session = ['auth_session_id' => $actor['session_id']];
        $counts = static fn (): array => array_map(
            static fn (string $table): int => DB::table($table)->count(),
            ['sales_leads', 'students', 'sales_lead_lifecycle_events', 'audit_logs', 'domain_events', 'outbox_messages', 'idempotency_records'],
        );
        $url = '/api/v1/sales/leads';
        $body = [
            'first_name' => 'Anna',
            'last_name' => 'Testowa',
            'email' => 'retry@example.test',
            'assigned_membership_id' => $actor['membership_id'],
        ];
        $headers = ['Idempotency-Key' => (string) Str::uuid7()];
        foreach ([201, 200] as $status) {
            $creating = $status === 201;
            $first = $this->withSession($session)->postJson($url, $body, $headers)->assertStatus($status);
            $after = $counts();

            // Simulate a lost response: retry the original request, including the original If-Match.
            $retry = $this->withSession($session)->postJson($url, $body, $headers)
                ->assertStatus($status)
                ->assertExactJson($first->json())
                ->assertHeader('ETag', $creating ? '"v1"' : '"v2"');
            $this->assertSame($after, $counts());
            $changed = $creating ? ['last_name' => 'Inna'] : ['confirm_duplicate' => true];
            $this->withSession($session)->postJson($url, $changed + $body, $headers)
                ->assertStatus(409)->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSED_WITH_DIFFERENT_PAYLOAD');
            $this->assertSame($after, $counts());

            $required = $creating
                ? ['sales_leads.assign', 'sales_leads.create']
                : ['sales_leads.convert', 'sales_leads.view', 'students.create'];
            foreach ($required as $permission) {
                $grant = DB::table('membership_permissions')
                    ->where('membership_id', $actor['membership_id'])
                    ->where('permission_code', $permission);
                $this->assertSame(1, $grant->update(['granted' => false]));
                $this->withSession($session)->postJson($url, $body, $headers)
                    ->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN')
                    ->assertJsonMissingPath('id')->assertJsonMissingPath('converted_student_id');
                $this->assertSame($after, $counts());
                $grant->update(['granted' => true]);
            }
            if ($creating) {
                $retry->assertJsonPath('assigned_membership_id', $actor['membership_id']);
                $url .= '/'.$retry->json('id').'/convert';
                $body = ['mode' => 'create_student'];
                $headers = ['Idempotency-Key' => (string) Str::uuid7(), 'If-Match' => '"v1"'];
            } else {
                $retry->assertJsonPath('status', 'enrolled');
                $this->assertSame(DB::table('students')->sole()->id, $retry->json('converted_student_id'));
            }
        }
        $this->assertSame(1, DB::table('sales_leads')->count());
    }

    public function test_conversion_is_explicit_atomic_and_tenant_scoped(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        $other = FoundationSchema::actorWithSalesCrm();
        foreach (['sales_leads.create', 'sales_leads.view', 'students.create', 'students.view', 'students.edit'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
            FoundationSchema::grant($other['membership_id'], $permission, ['organization']);
        }
        FoundationSchema::grant($other['membership_id'], 'sales_leads.convert', ['organization']);
        $locationId = (string) Str::uuid7();
        DB::table('locations')->insert([
            'id' => $locationId,
            'organization_id' => $actor['organization_id'],
            'type_code' => 'branch',
            'name' => 'Oddział CRM',
            'street_and_number' => 'Testowa 1',
            'postal_code' => '00-001',
            'city_reference' => null,
            'city_name' => 'Warszawa',
            'voivodeship_name' => null,
            'archived_at' => null,
            'archived_by_user_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $service = app(SalesLeadService::class);
        $requestedCategoryId = (string) DB::table('driving_categories')->where('code', 'B')->where('active', true)->value('id');
        $confirmedCategoryId = (string) DB::table('driving_categories')->where('code', 'A')->where('active', true)->value('id');
        $this->assertNotSame('', $requestedCategoryId);
        $this->assertNotSame('', $confirmedCategoryId);
        $lead = $service->create($actor['session_id'], [
            'first_name' => 'Anna',
            'last_name' => 'Testowa',
            'phone' => '+48 500 111 222',
            'email' => 'anna@example.test',
            'preferred_location_id' => $locationId,
            'requested_category_id' => $requestedCategoryId,
        ], (string) Str::uuid7());

        $before = $this->downstreamState();

        try {
            $service->convert($actor['session_id'], $lead['id'], 'create_student', null, false, (string) Str::uuid7(), '"v1"');
            $this->fail('Missing conversion permission must deny.');
        } catch (AuthorizationException) {
            $this->assertSame(0, DB::table('students')->where('organization_id', $actor['organization_id'])->count());
        }
        $this->assertSame($before, $this->downstreamState());
        FoundationSchema::grant($actor['membership_id'], 'sales_leads.convert', ['organization']);
        try {
            $service->convert($other['session_id'], $lead['id'], 'create_student', null, false, (string) Str::uuid7(), '"v1"');
            $this->fail('Foreign lead must not be accessible.');
        } catch (ResourceDomainException $exception) {
            $this->assertSame(404, $exception->httpStatus);
        }
        $this->assertSame($before, $this->downstreamState());
        try {
            $service->convert($actor['session_id'], $lead['id'], 'create_student', null, false, (string) Str::uuid7(), '"v1"');
            $this->fail('A requested category must be explicitly confirmed.');
        } catch (ResourceDomainException $exception) {
            $this->assertSame(422, $exception->httpStatus);
        }
        $this->assertSame($before, $this->downstreamState());
        try {
            $service->convert($actor['session_id'], $lead['id'], 'create_student', null, false, (string) Str::uuid7(), '"v1"', '00000000-0000-7000-8000-000000000000');
            $this->fail('An inactive or unknown category must be rejected.');
        } catch (ResourceDomainException $exception) {
            $this->assertSame(422, $exception->httpStatus);
        }
        $converted = $service->convert($actor['session_id'], $lead['id'], 'create_student', null, false, (string) Str::uuid7(), '"v1"', $confirmedCategoryId);
        $this->assertSame($requestedCategoryId, DB::table('sales_leads')->where('id', $lead['id'])->value('requested_category_id'));
        $this->assertSame('enrolled', $converted['status']);
        $this->assertNotNull($converted['converted_student_id']);
        $this->assertSame($before, $this->downstreamState());
        $this->assertSame($locationId, DB::table('students')
            ->where('organization_id', $actor['organization_id'])
            ->where('id', $converted['converted_student_id'])
            ->value('default_location_id'));
        try {
            $service->convert($actor['session_id'], $lead['id'], 'create_student', null, true, (string) Str::uuid7(), '"v2"');
            $this->fail('A converted lead must not be converted twice.');
        } catch (ResourceDomainException $exception) {
            $this->assertSame(409, $exception->httpStatus);
        }
        $this->assertSame($before, $this->downstreamState());

        $duplicate = $service->create($actor['session_id'], [
            'first_name' => 'Anna',
            'last_name' => 'Druga',
            'phone' => '+48-500-111-222',
            'email' => 'ANNA@example.test',
        ], (string) Str::uuid7());
        $this->assertCount(1, $service->duplicateCandidates($actor['session_id'], $duplicate['id']));
        try {
            $service->convert($actor['session_id'], $duplicate['id'], 'create_student', null, false, (string) Str::uuid7(), '"v1"');
            $this->fail('Duplicate requires explicit resolution.');
        } catch (ResourceDomainException $exception) {
            $this->assertSame(409, $exception->httpStatus);
        }
        $this->assertSame($before, $this->downstreamState());
        $linked = $service->convert($actor['session_id'], $duplicate['id'], 'attach_existing_student', $converted['converted_student_id'], false, (string) Str::uuid7(), '"v1"');
        $this->assertSame($converted['converted_student_id'], $linked['converted_student_id']);
        $this->assertSame($before, $this->downstreamState());
        try {
            $service->convert($actor['session_id'], $duplicate['id'], 'attach_existing_student', $converted['converted_student_id'], false, (string) Str::uuid7(), '"v2"');
            $this->fail('A linked lead must not be attached twice.');
        } catch (ResourceDomainException $exception) {
            $this->assertSame(409, $exception->httpStatus);
        }
        $this->assertSame($before, $this->downstreamState());
        $this->assertSame(1, DB::table('students')->where('organization_id', $actor['organization_id'])->count());
        $this->assertSame(2, DB::table('audit_logs')->where('organization_id', $actor['organization_id'])->where('action', 'sales_lead.converted')->count());
        $this->assertSame(2, DB::table('sales_lead_lifecycle_events')->where('organization_id', $actor['organization_id'])->where('to_status', 'enrolled')->count());
    }

    public function test_sales_report_counts_only_current_tenant_and_requires_both_read_permissions(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        $other = FoundationSchema::actorWithSalesCrm();
        $service = app(SalesLeadService::class);
        $report = app(SalesReportService::class);
        foreach ([$actor, $other] as $tenant) {
            foreach (['sales_leads.create', 'sales_leads.assign', 'sales_lead_tasks.manage', 'sales_leads.convert', 'students.create'] as $permission) {
                FoundationSchema::grant($tenant['membership_id'], $permission, ['organization']);
            }
        }
        foreach (['sales_leads.view', 'sales_lead_tasks.view'] as $permission) {
            FoundationSchema::grant($other['membership_id'], $permission, ['organization']);
        }
        $this->assertSame(0, $report->summary($other['session_id'])['total']);
        foreach (['sales_leads.view', 'sales_lead_tasks.view'] as $permission) {
            try {
                $report->summary($actor['session_id']);
                $this->fail('Sales report must require both permissions.');
            } catch (AuthorizationException) {
                FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
            }
        }

        $categoryB = (string) DB::table('driving_categories')->where('code', 'B')->where('active', true)->value('id');
        $this->assertNotSame('', $categoryB);
        $lead = $service->create($actor['session_id'], [
            'first_name' => 'Maria', 'last_name' => 'Testowa', 'email' => 'report@example.test', 'source_code' => 'web',
            'assigned_membership_id' => $actor['membership_id'], 'requested_category_id' => $categoryB,
            'preferred_contact_channel' => 'phone',
        ], (string) Str::uuid7());
        $service->create($actor['session_id'], [
            'first_name' => 'Jan', 'last_name' => 'Testowy', 'email' => 'second@example.test',
        ], (string) Str::uuid7());
        $service->create($other['session_id'], [
            'first_name' => 'Foreign', 'last_name' => 'Tenant', 'email' => 'foreign@example.test', 'source_code' => 'foreign',
            'requested_category_id' => $categoryB, 'preferred_contact_channel' => 'phone',
        ], (string) Str::uuid7());
        $task = $service->createTask($actor['session_id'], $lead['id'], [
            'title' => 'Kontakt', 'due_at' => now()->addDay()->toISOString(), 'assigned_membership_id' => $actor['membership_id'],
        ], (string) Str::uuid7());
        DB::table('sales_lead_tasks')->where('id', $task['id'])->update(['due_at' => now()->subDay()]);
        $service->convert($actor['session_id'], $lead['id'], 'create_student', null, false, (string) Str::uuid7(), '"v1"', $categoryB);
        $summary = $report->summary($actor['session_id']);
        $this->assertSame(2, $summary['total']);
        $this->assertSame(1, $summary['converted']);
        $this->assertSame(50.0, $summary['conversion_rate_percent']);
        $this->assertSame(1, $summary['overdue_tasks']);
        $this->assertSame(['enrolled' => 1, 'new' => 1], array_column($summary['by_status'], 'total', 'status'));
        $this->assertSame(1, array_column($summary['by_source'], 'total', 'source_code')['web']);
        $this->assertSame(1, array_column($summary['by_assignee'], 'total', 'assigned_membership_id')[$actor['membership_id']]);
        $contactChannelBreakdown = array_column($summary['by_contact_channel'], 'total', 'preferred_contact_channel');
        $this->assertSame(1, $contactChannelBreakdown['phone']);
        $unselectedChannel = array_values(array_filter(
            $summary['by_contact_channel'],
            static fn (array $row): bool => $row['preferred_contact_channel'] === null,
        ));
        $this->assertCount(1, $unselectedChannel);
        $this->assertSame(1, $unselectedChannel[0]['total']);
        $categoryBreakdown = array_column($summary['by_category'], 'total', 'code');
        $this->assertSame(1, $categoryBreakdown['B']);
        $unclassified = array_values(array_filter(
            $summary['by_category'],
            static fn (array $row): bool => $row['requested_category_id'] === null,
        ));
        $this->assertCount(1, $unclassified);
        $this->assertSame(1, $unclassified[0]['total']);
        $otherSummary = $report->summary($other['session_id']);
        $this->assertSame(1, $otherSummary['total']);
        $this->assertSame(1, $otherSummary['by_category'][0]['total']);
        $this->assertSame(1, $otherSummary['by_contact_channel'][0]['total']);
        $service->changeTaskStatus($actor['session_id'], $lead['id'], $task['id'], 'completed', (string) Str::uuid7(), '"v1"');
        $this->assertSame(0, $report->summary($actor['session_id'])['overdue_tasks']);
    }

    public function test_lead_transition_task_creation_and_archive_roll_back_when_audit_or_outbox_fails(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach ([
            'sales_leads.create',
            'sales_leads.view',
            'sales_leads.transition',
            'sales_leads.archive',
            'sales_lead_tasks.manage',
            'sales_lead_tasks.view',
        ] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }

        $service = app(SalesLeadService::class);
        $privacy = app(SalesLeadPrivacyService::class);
        $lead = $service->create($actor['session_id'], [
            'first_name' => 'Transakcja',
            'last_name' => 'Atomowa',
            'email' => 'atomic-lifecycle@example.test',
        ], (string) Str::uuid7());

        $tables = [
            'sales_leads',
            'sales_lead_tasks',
            'sales_lead_lifecycle_events',
            'audit_logs',
            'domain_events',
            'outbox_messages',
        ];
        $counts = static fn (): array => array_map(
            static fn (string $table): int => DB::table($table)->count(),
            $tables,
        );
        $failAt = null;
        $eventTypeToFail = null;

        DB::listen(static function (QueryExecuted $query) use (&$failAt, &$eventTypeToFail): void {
            if (
                $failAt !== null
                && str_starts_with($query->sql, 'insert into "'.$failAt.'"')
                && is_string($eventTypeToFail)
                && in_array($eventTypeToFail, $query->bindings, true)
            ) {
                throw new RuntimeException('Simulated failure after '.$failAt.' for '.$eventTypeToFail);
            }
        });

        $operations = [
            'sales_lead.status_changed' => static fn () => $service->transition(
                $actor['session_id'],
                $lead['id'],
                'contacted',
                null,
                (string) Str::uuid7(),
                '"v1"',
            ),
            'sales_lead_task.created' => static fn () => $service->createTask(
                $actor['session_id'],
                $lead['id'],
                [
                    'title' => 'Pierwszy kontakt',
                    'due_at' => now()->addDay()->toISOString(),
                    'assigned_membership_id' => $actor['membership_id'],
                ],
                (string) Str::uuid7(),
            ),
            'sales_lead.archived' => static fn () => $privacy->archive(
                $actor['session_id'],
                $lead['id'],
                'enquiry_closed',
                (string) Str::uuid7(),
                '"v1"',
            ),
        ];

        foreach ($operations as $eventType => $operation) {
            foreach (['audit_logs', 'outbox_messages'] as $table) {
                $before = $counts();
                $failAt = $table;
                $eventTypeToFail = $eventType;

                try {
                    $operation();
                    $this->fail('The operation must stop when '.$table.' fails for '.$eventType);
                } catch (RuntimeException $exception) {
                    $this->assertSame(
                        'Simulated failure after '.$table.' for '.$eventType,
                        $exception->getMessage(),
                    );
                } finally {
                    $failAt = null;
                    $eventTypeToFail = null;
                }

                $this->assertSame($before, $counts(), 'A failed '.$eventType.' must leave no partial writes.');
                $currentLead = DB::table('sales_leads')->where('id', $lead['id'])->first();
                $this->assertNotNull($currentLead);
                $this->assertSame('new', $currentLead->status);
                $this->assertSame(1, (int) $currentLead->version);
                $this->assertNull($currentLead->archived_at);
                $this->assertSame(0, DB::table('sales_lead_tasks')->where('sales_lead_id', $lead['id'])->count());
            }
        }
    }

    public function test_conversion_rolls_back_student_and_idempotency_record_when_audit_or_outbox_fails(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach (['sales_leads.create', 'sales_leads.view', 'sales_leads.convert', 'students.create'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }

        $session = ['auth_session_id' => $actor['session_id']];
        $service = app(SalesLeadService::class);
        $tables = [
            'sales_leads',
            'students',
            'sales_lead_lifecycle_events',
            'audit_logs',
            'domain_events',
            'outbox_messages',
            'idempotency_records',
            'student_learning_accounts',
            'course_enrollments',
            'license_assignments',
            'internal_exam_attempts',
            'student_charges',
            'student_payments',
            'pkk_profiles',
        ];
        $counts = static fn (): array => array_map(
            static fn (string $table): int => DB::table($table)->count(),
            $tables,
        );
        $failAt = null;

        DB::listen(static function (QueryExecuted $query) use (&$failAt): void {
            if (
                $failAt !== null
                && str_starts_with($query->sql, 'insert into "'.$failAt.'"')
                && in_array('sales_lead.converted', $query->bindings, true)
            ) {
                throw new RuntimeException('Simulated conversion evidence failure at '.$failAt);
            }
        });

        foreach (['audit_logs', 'outbox_messages'] as $table) {
            $lead = $service->create($actor['session_id'], [
                'first_name' => 'Konwersja',
                'last_name' => 'Atomowa '.$table,
                'email' => 'atomic-'.$table.'@example.test',
            ], (string) Str::uuid7());
            $key = (string) Str::uuid7();
            $url = '/api/v1/sales/leads/'.$lead['id'].'/convert';
            $headers = ['Idempotency-Key' => $key, 'If-Match' => '"v1"'];
            $before = $counts();

            $failAt = $table;
            try {
                $this->withSession($session)->postJson($url, ['mode' => 'create_student'], $headers)->assertStatus(500);
            } finally {
                $failAt = null;
            }

            $this->assertSame($before, $counts(), 'Conversion failure must roll back the student, lead, evidence and idempotency record.');
            $current = DB::table('sales_leads')->where('id', $lead['id'])->first();
            $this->assertNotNull($current);
            $this->assertSame('new', $current->status);
            $this->assertSame(1, (int) $current->version);
            $this->assertNull($current->converted_student_id);
            $this->assertSame(0, DB::table('idempotency_records')
                ->where('organization_id', $actor['organization_id'])
                ->where('operation_key', 'sales_leads.convert')
                ->where('idempotency_key', $key)
                ->count());

            $converted = $this->withSession($session)->postJson($url, ['mode' => 'create_student'], $headers)
                ->assertOk()
                ->assertJsonPath('status', 'enrolled')
                ->assertJsonPath('version', 2)
                ->json();
            $this->assertNotNull($converted['converted_student_id']);
            $this->assertSame(1, DB::table('idempotency_records')
                ->where('organization_id', $actor['organization_id'])
                ->where('operation_key', 'sales_leads.convert')
                ->where('idempotency_key', $key)
                ->where('status', 'completed')
                ->count());

            $after = $counts();
            $this->withSession($session)->postJson($url, ['mode' => 'create_student'], $headers)
                ->assertOk()->assertExactJson($converted);
            $this->assertSame($after, $counts(), 'A replay after recovery must not create another student or evidence.');
        }
    }

    public function test_sales_report_excludes_archived_leads_and_uses_exclusive_overdue_boundary_across_warsaw_dst(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach ([
            'sales_leads.create',
            'sales_leads.view',
            'sales_leads.archive',
            'sales_lead_tasks.manage',
            'sales_lead_tasks.view',
        ] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }

        $leads = app(SalesLeadService::class);
        $privacy = app(SalesLeadPrivacyService::class);
        $report = app(SalesReportService::class);
        $fixedNow = CarbonImmutable::parse('2026-03-29T00:59:59Z');
        CarbonImmutable::setTestNow($fixedNow);

        try {
            $lead = $leads->create($actor['session_id'], [
                'first_name' => 'Granica',
                'last_name' => 'Raportu',
                'email' => 'report-boundary@example.test',
            ], (string) Str::uuid7());

            $leads->createTask($actor['session_id'], $lead['id'], [
                'title' => 'Termin przed granicą',
                'due_at' => $fixedNow->subSecond()->toISOString(),
                'assigned_membership_id' => $actor['membership_id'],
            ], (string) Str::uuid7());
            $leads->createTask($actor['session_id'], $lead['id'], [
                'title' => 'Termin dokładnie na granicy',
                'due_at' => $fixedNow->toISOString(),
                'assigned_membership_id' => $actor['membership_id'],
            ], (string) Str::uuid7());

            $atBoundary = $report->summary($actor['session_id']);
            $this->assertSame(1, $atBoundary['total']);
            $this->assertSame(1, $atBoundary['overdue_tasks']);

            CarbonImmutable::setTestNow($fixedNow->addSecond());
            $afterBoundary = $report->summary($actor['session_id']);
            $this->assertSame(2, $afterBoundary['overdue_tasks']);
            $this->assertSame(0.0, $afterBoundary['conversion_rate_percent']);

            $privacy->archive($actor['session_id'], $lead['id'], 'enquiry_closed', (string) Str::uuid7(), '"v1"');
            $afterArchive = $report->summary($actor['session_id']);
            $this->assertSame(0, $afterArchive['total']);
            $this->assertSame(0, $afterArchive['converted']);
            $this->assertSame(0.0, $afterArchive['conversion_rate_percent']);
            $this->assertSame(0, $afterArchive['overdue_tasks']);
            $this->assertSame([], $afterArchive['by_status']);
            $this->assertSame([], $afterArchive['by_source']);
            $this->assertSame([], $afterArchive['by_contact_channel']);
            $this->assertSame([], $afterArchive['by_category']);
            $this->assertSame([], $afterArchive['by_assignee']);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_office_tasks_support_priority_snooze_complete_and_append_only_history_with_version_checks(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach (['sales_leads.create', 'sales_leads.view', 'sales_lead_tasks.view', 'sales_lead_tasks.manage', 'students.view'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $service = app(SalesLeadService::class);
        $lead = $service->create($actor['session_id'], [
            'first_name' => 'Biuro', 'last_name' => 'Follow-up', 'email' => 'office-follow-up@example.test',
        ], (string) Str::uuid7());
        $task = $service->createOfficeTask($actor['session_id'], [
            'sales_lead_id' => $lead['id'],
            'title' => 'Oddzwonić po ofercie',
            'due_at' => CarbonImmutable::now('UTC')->addHour()->toISOString(),
            'priority' => 3,
            'assigned_membership_id' => $actor['membership_id'],
        ], (string) Str::uuid7());
        $this->assertSame(3, $task['priority']);
        $this->assertSame(1, $task['version']);
        $this->assertSame($task['id'], $service->officeTasks($actor['session_id'], 'all', 'mine', 1, 20)['data'][0]['id']);

        $snoozedDue = CarbonImmutable::now('UTC')->addDays(2)->toISOString();
        $snoozed = $service->mutateOfficeTask($actor['session_id'], $task['id'], [
            'action' => 'snooze', 'expected_version' => 1, 'due_at' => $snoozedDue, 'reason' => 'Oczekiwanie na odpowiedź',
        ], (string) Str::uuid7());
        $this->assertSame('snoozed', $snoozed['status']);
        $this->assertSame(2, $snoozed['version']);
        $this->assertSame($snoozedDue, CarbonImmutable::parse($snoozed['due_at'])->toISOString());
        try {
            $service->mutateOfficeTask($actor['session_id'], $task['id'], [
                'action' => 'complete', 'expected_version' => 1,
            ], (string) Str::uuid7());
            $this->fail('A stale task version must be rejected.');
        } catch (ResourceDomainException $exception) {
            $this->assertSame(409, $exception->httpStatus);
        }
        $completed = $service->mutateOfficeTask($actor['session_id'], $task['id'], [
            'action' => 'complete', 'expected_version' => 2,
        ], (string) Str::uuid7());
        $this->assertSame('completed', $completed['status']);
        $this->assertSame(3, $completed['version']);
        $history = $service->officeTaskHistory($actor['session_id'], $task['id']);
        $this->assertSame(['created', 'snoozed', 'completed'], array_column($history, 'event_type'));
        $this->assertSame(3, count($history));
        $this->assertDatabaseHas('audit_logs', ['action' => 'sales_lead_task.snoozed', 'entity_id' => $task['id']]);
        $this->assertSame('Oczekiwanie na odpowiedź', $history[1]['reason']);
        $this->assertNotSame($history[1]['previous_due_at'], $history[1]['due_at']);
        $this->assertDatabaseHas('sales_lead_task_history', [
            'task_id' => $task['id'], 'event_type' => 'snoozed', 'task_version' => 2,
        ]);
        try {
            DB::table('sales_lead_task_history')->where('task_id', $task['id'])->update(['reason' => 'tampering']);
            $this->fail('Lifecycle history must reject UPDATE.');
        } catch (QueryException) {
            $this->assertDatabaseMissing('sales_lead_task_history', [
                'task_id' => $task['id'], 'reason' => 'tampering',
            ]);
        }

        $cancelTask = $service->createOfficeTask($actor['session_id'], [
            'sales_lead_id' => $lead['id'], 'title' => 'Osobne anulowanie',
            'due_at' => CarbonImmutable::now('UTC')->addHour()->toISOString(),
            'assigned_membership_id' => null, 'priority' => 1,
        ], (string) Str::uuid7());
        $cancelled = $service->mutateOfficeTask($actor['session_id'], $cancelTask['id'], [
            'action' => 'cancel', 'expected_version' => 1,
        ], (string) Str::uuid7());
        $this->assertSame('cancelled', $cancelled['status']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'sales_lead_task.cancelled', 'entity_id' => $cancelTask['id']]);
        $this->assertSame(['created', 'cancelled'], array_column(
            $service->officeTaskHistory($actor['session_id'], $cancelTask['id']),
            'event_type',
        ));

        $studentId = (string) Str::uuid7();
        DB::table('students')->insert([
            'id' => $studentId, 'organization_id' => $actor['organization_id'],
            'first_name' => 'Kursant', 'last_name' => 'Chroniony',
            'no_pesel_declared' => true, 'birth_date' => '1990-01-01',
            'version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $studentTask = $service->createOfficeTask($actor['session_id'], [
            'student_id' => $studentId, 'title' => 'Poufne zadanie kursanta',
            'due_at' => CarbonImmutable::now('UTC')->addHour()->toISOString(),
            'assigned_membership_id' => $actor['membership_id'],
        ], (string) Str::uuid7());
        DB::table('membership_permissions')->where('membership_id', $actor['membership_id'])
            ->where('permission_code', 'students.view')->delete();
        DB::table('membership_permission_scopes')->where('membership_id', $actor['membership_id'])
            ->where('permission_code', 'students.view')->delete();
        $visibleTaskIds = array_column($service->officeTasks($actor['session_id'], 'all', 'team', 1, 20)['data'], 'id');
        $this->assertNotContains($studentTask['id'], $visibleTaskIds);
        try {
            $service->officeTaskHistory($actor['session_id'], $studentTask['id']);
            $this->fail('Student task history must require students.view.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }
        try {
            $service->mutateOfficeTask($actor['session_id'], $studentTask['id'], [
                'action' => 'complete', 'expected_version' => 1,
            ], (string) Str::uuid7());
            $this->fail('Student task actions must require students.view.');
        } catch (AuthorizationException) {
            $this->assertDatabaseHas('sales_lead_tasks', [
                'id' => $studentTask['id'], 'status' => 'open', 'version' => 1,
            ]);
        }
    }

    /** @return array<string, list<string>> */
    private function downstreamState(): array
    {
        // Compare complete rows across both schools, including in-place changes and replacements.
        $state = [];
        foreach ([
            'course_enrollments', 'course_enrollment_lifecycle_events', 'training_hour_ledger_entries',
            'student_learning_accounts', 'student_access_handoffs',
            'license_assignments', 'license_activations', 'license_inventory_entries',
            'internal_exam_accesses', 'internal_exam_reservations', 'internal_exam_attempts',
            'internal_exam_results', 'internal_exam_inventory_ledger_entries',
            'student_charges', 'course_cost_charge_origins', 'student_payments', 'payments',
            'pkk_profiles',
        ] as $table) {
            $rows = [];
            foreach (DB::table($table)->get() as $row) {
                $rows[] = json_encode($row, JSON_THROW_ON_ERROR);
            }
            sort($rows, SORT_STRING);
            $state[$table] = $rows;
        }

        return $state;
    }
}
