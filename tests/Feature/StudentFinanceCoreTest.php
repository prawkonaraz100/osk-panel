<?php

namespace Tests\Feature;

use App\Modules\AuditNotification\ActivityNotificationService;
use App\Modules\OrganizationSettings\OrganizationSettingsService;
use App\Modules\ResourcesCore\ResourceDomainException;
use App\Modules\ResourcesCore\StaffService;
use App\Modules\StudentFinance\FinanceReminderService;
use App\Modules\StudentFinance\StudentFinanceService;
use App\Modules\StudentsCourses\CourseEnrollmentService;
use App\Modules\StudentsCourses\StudentService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class StudentFinanceCoreTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FoundationSchema::reset();
    }

    public function test_finance_reminders_are_opt_in_and_deduplicated(): void
    {
        $this->travelTo(now('Europe/Warsaw')->setDate(2026, 12, 10)->setTime(12, 0));
        $actor = $this->financeActor();
        $student = $this->student($actor);
        $finance = app(StudentFinanceService::class);
        $reminders = app(FinanceReminderService::class);
        $charge = fn (?string $due): array => $finance->createCharge($actor['session_id'], $student['id'], [
            'title' => 'Rata',
            'amount' => ['amount_minor' => 10000, 'currency' => 'PLN'],
            'due_at' => $due,
        ], (string) Str::uuid7());
        $overdue = $charge('2026-12-09');
        $charge('2026-12-13');
        $charge('2026-12-14');
        $charge(null);
        $cancelled = $charge('2026-12-08');
        $finance->cancelCharge($actor['session_id'], $student['id'], $cancelled['id'], 'Korekta', (string) Str::uuid7());
        $paid = $charge('2026-12-08');
        foreach ([[$paid, 10000], [$overdue, 3000]] as [$item, $amount]) {
            $finance->recordPayment($actor['session_id'], $student['id'], [
                'charge_id' => $item['id'],
                'amount' => ['amount_minor' => $amount, 'currency' => 'PLN'],
                'paid_at' => now()->toIso8601String(),
            ], (string) Str::uuid7());
        }
        $this->assertSame(0, $reminders->run());
        app(OrganizationSettingsService::class)->updateFinanceReminders(
            $actor['session_id'], 1, true, (string) Str::uuid7(),
        );
        $this->assertSame(2, $reminders->run());
        $this->assertSame(0, $reminders->run());
        $this->assertSame(1, DB::table('notifications')->where('organization_id', $actor['organization_id'])
            ->where('type', 'finance.payment_overdue')->where('organization_membership_id', $actor['membership_id'])->count());
        $this->assertSame(1, DB::table('notifications')->where('organization_id', $actor['organization_id'])
            ->where('type', 'finance.payment_due')->where('organization_membership_id', $actor['membership_id'])->count());
        app(OrganizationSettingsService::class)->updateFinanceReminders(
            $actor['session_id'], 2, false, (string) Str::uuid7(),
        );
        $charge('2026-12-07');
        $this->assertSame(0, $reminders->run());
    }

    public function test_finance_reminders_use_each_organizations_local_calendar_date(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 12, 11)->setTime(1, 0));
        $actor = $this->financeActor();
        DB::table('organizations')->where('id', $actor['organization_id'])
            ->update(['timezone' => 'America/Los_Angeles']);
        $student = $this->student($actor);
        $finance = app(StudentFinanceService::class);

        foreach (['2026-12-09', '2026-12-10', '2026-12-13', '2026-12-14'] as $dueAt) {
            $finance->createCharge($actor['session_id'], $student['id'], [
                'title' => 'Timezone reminder '.$dueAt,
                'amount' => ['amount_minor' => 10000, 'currency' => 'PLN'],
                'due_at' => $dueAt,
            ], (string) Str::uuid7());
        }

        app(OrganizationSettingsService::class)->updateFinanceReminders(
            $actor['session_id'], 1, true, (string) Str::uuid7(),
        );

        $this->assertSame(3, app(FinanceReminderService::class)->run());
        $notifications = DB::table('notifications')
            ->where('organization_id', $actor['organization_id'])
            ->get(['type']);
        $this->assertSame(1, $notifications->where('type', 'finance.payment_overdue')->count());
        $this->assertSame(2, $notifications->where('type', 'finance.payment_due')->count());
    }

    public function test_finance_reminder_command_and_read_authorization(): void
    {
        $actor = $this->financeActor();
        $student = $this->student($actor);
        app(StudentFinanceService::class)->createCharge($actor['session_id'], $student['id'], [
            'title' => 'Rata',
            'amount' => ['amount_minor' => 10000, 'currency' => 'PLN'],
            'due_at' => now('Europe/Warsaw')->subDay()->toDateString(),
        ], (string) Str::uuid7());
        $this->artisan('finance:reminders')->expectsOutput('FINANCE_REMINDERS_CREATED=0')->assertSuccessful();
        app(OrganizationSettingsService::class)->updateFinanceReminders($actor['session_id'], 1, true, (string) Str::uuid7());
        $this->artisan('finance:reminders')->expectsOutput('FINANCE_REMINDERS_CREATED=1')->assertSuccessful();
        $this->artisan('finance:reminders')->expectsOutput('FINANCE_REMINDERS_CREATED=0')->assertSuccessful();
        $notifications = app(ActivityNotificationService::class);
        $items = $notifications->listNotifications($actor['session_id'], 1, 100, false)['data'];
        $financeItems = array_values(array_filter($items, fn (array $item): bool => $item['type'] === 'finance.payment_overdue'));
        $this->assertCount(1, $financeItems);
        $id = (string) $financeItems[0]['id'];
        $this->assertNotNull($notifications->markRead($actor['session_id'], $id)['read_at']);
        $foreign = $this->financeActor();
        $this->assertSame('RESOURCE_NOT_FOUND', $this->captureDomainException(
            fn () => $notifications->markRead($foreign['session_id'], $id),
        )->machineCode);
        app(OrganizationSettingsService::class)->updateFinanceReminders($actor['session_id'], 2, false, (string) Str::uuid7());
        $this->assertNotContains('finance.payment_overdue', array_column($notifications->listNotifications($actor['session_id'], 1, 100, false)['data'], 'type'));
        $this->assertSame('RESOURCE_NOT_FOUND', $this->captureDomainException(
            fn () => $notifications->markRead($actor['session_id'], $id),
        )->machineCode);
        app(OrganizationSettingsService::class)->updateFinanceReminders($actor['session_id'], 3, true, (string) Str::uuid7());
        DB::table('membership_permissions')->where('membership_id', $actor['membership_id'])
            ->where('permission_code', 'student_finance.view')->update(['granted' => false]);
        $this->assertNotContains('finance.payment_overdue', array_column($notifications->listNotifications($actor['session_id'], 1, 100, false)['data'], 'type'));
        $this->assertSame('RESOURCE_NOT_FOUND', $this->captureDomainException(
            fn () => $notifications->markRead($actor['session_id'], $id),
        )->machineCode);
    }

    public function test_finance_reminders_are_per_recipient_and_expire_after_full_settlement(): void
    {
        $this->travelTo(now('Europe/Warsaw')->setDate(2026, 12, 10)->setTime(12, 0));
        $actor = $this->financeActor();
        $student = $this->student($actor);
        $finance = app(StudentFinanceService::class);
        $charge = $finance->createCharge($actor['session_id'], $student['id'], [
            'title' => 'Rata częściowa',
            'amount' => ['amount_minor' => 10000, 'currency' => 'PLN'],
            'due_at' => '2026-12-09',
        ], (string) Str::uuid7());
        $finance->recordPayment($actor['session_id'], $student['id'], [
            'charge_id' => $charge['id'],
            'amount' => ['amount_minor' => 3000, 'currency' => 'PLN'],
            'paid_at' => now()->toIso8601String(),
        ], (string) Str::uuid7());

        $secondMembership = FoundationSchema::member($actor['organization_id']);
        $secondUserId = (string) DB::table('organization_memberships')->where('id', $secondMembership)->value('user_id');
        $secondSessionId = (string) Str::uuid7();
        DB::table('auth_sessions')->insert([
            'id' => $secondSessionId,
            'user_id' => $secondUserId,
            'organization_membership_id' => $secondMembership,
            'token_or_framework_session_hash' => hash('sha256', $secondSessionId),
            'created_at' => now(),
        ]);
        FoundationSchema::grant($secondMembership, 'student_finance.view', ['organization']);

        app(OrganizationSettingsService::class)->updateFinanceReminders(
            $actor['session_id'], 1, true, (string) Str::uuid7(),
        );
        $reminders = app(FinanceReminderService::class);
        $this->assertSame(2, $reminders->run());
        $this->assertSame(0, $reminders->run());

        $notifications = app(ActivityNotificationService::class);
        $ownerItems = $notifications->listNotifications($actor['session_id'], 1, 100, false)['data'];
        $secondItems = $notifications->listNotifications($secondSessionId, 1, 100, false)['data'];
        $this->assertCount(1, $ownerItems);
        $this->assertCount(1, $secondItems);
        $this->assertSame('finance.payment_overdue', $ownerItems[0]['type']);
        $this->assertSame('finance.payment_overdue', $secondItems[0]['type']);
        $this->assertSame(3000, (int) DB::table('student_payments')->where('charge_id', $charge['id'])->sum('amount_minor'));

        $secondRead = $notifications->markRead($secondSessionId, (string) $secondItems[0]['id']);
        $this->assertNotNull($secondRead['read_at']);
        $this->assertNull($notifications->listNotifications($actor['session_id'], 1, 100, true)['data'][0]['read_at']);
        $this->assertSame($secondRead['read_at'], $notifications->listNotifications($secondSessionId, 1, 100, false)['data'][0]['read_at']);

        $finance->recordPayment($actor['session_id'], $student['id'], [
            'charge_id' => $charge['id'],
            'amount' => ['amount_minor' => 7000, 'currency' => 'PLN'],
            'paid_at' => now()->toIso8601String(),
        ], (string) Str::uuid7());

        $this->assertSame([], $notifications->listNotifications($actor['session_id'], 1, 100, false)['data']);
        $this->assertSame([], $notifications->listNotifications($secondSessionId, 1, 100, false)['data']);
        $this->assertSame(0, $reminders->run());
        $this->assertSame(2, DB::table('notifications')->where('organization_id', $actor['organization_id'])->count());

        $foreign = $this->financeActor();
        $this->assertSame([], $notifications->listNotifications($foreign['session_id'], 1, 100, false)['data']);
    }

    public function test_installment_split_preserves_total_and_history_and_replays_once(): void
    {
        $actor = $this->financeActor();
        $student = $this->student($actor);
        $finance = app(StudentFinanceService::class);
        $charge = $finance->createCharge($actor['session_id'], $student['id'], [
            'title' => 'Kurs',
            'amount' => ['amount_minor' => 100001, 'currency' => 'PLN'],
        ], (string) Str::uuid7());
        $path = "/api/v1/students/{$student['id']}/charges/{$charge['id']}/split";
        $payload = ['installments' => [
            ['amount_minor' => 40000, 'due_at' => '2026-01-01'],
            ['amount_minor' => 60001, 'due_at' => '2099-01-01'],
        ]];
        $this->withSession(['auth_session_id' => $actor['session_id']])->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson($path, ['installments' => [
                ['amount_minor' => 40000, 'due_at' => '2026-01-01'],
                ['amount_minor' => 60000, 'due_at' => '2099-01-01'],
            ]])->assertStatus(422);
        $this->assertSame(1, DB::table('student_charges')->where('student_id', $student['id'])->count());
        $key = (string) Str::uuid7();
        $first = $this->withHeader('Idempotency-Key', $key)->postJson($path, $payload)->assertCreated()
            ->assertJsonCount(2, 'installments');
        $this->postJson($path, $payload)->assertCreated()->assertExactJson($first->json());
        $this->assertSame(3, DB::table('student_charges')->where('student_id', $student['id'])->count());
        $this->assertNotNull(DB::table('student_charges')->where('id', $charge['id'])->value('cancelled_at'));
        $this->getJson('/api/v1/finance/summary')->assertOk()->assertJsonPath('balance_minor', 100001)->assertJsonPath('overdue_minor', 40000);
        $this->withHeader('Idempotency-Key', (string) Str::uuid7())->postJson($path, $payload)->assertConflict();
        $foreign = $this->financeActor();
        $this->withSession(['auth_session_id' => $foreign['session_id']])->postJson($path, $payload)->assertNotFound();
    }

    public function test_installment_split_rejects_charge_with_payment_history(): void
    {
        $actor = $this->financeActor();
        $student = $this->student($actor);
        $finance = app(StudentFinanceService::class);
        $charge = $finance->createCharge($actor['session_id'], $student['id'], [
            'title' => 'Kurs',
            'amount' => ['amount_minor' => 10000, 'currency' => 'PLN'],
        ], (string) Str::uuid7());
        $payment = $finance->recordPayment($actor['session_id'], $student['id'], [
            'charge_id' => $charge['id'],
            'amount' => ['amount_minor' => 1000, 'currency' => 'PLN'],
            'paid_at' => now()->toIso8601String(),
        ], (string) Str::uuid7());
        $finance->reversePayment($actor['session_id'], $student['id'], $payment['id'], 'Korekta', (string) Str::uuid7());
        $this->withSession(['auth_session_id' => $actor['session_id']])->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson("/api/v1/students/{$student['id']}/charges/{$charge['id']}/split", ['installments' => [
                ['amount_minor' => 5000, 'due_at' => '2026-01-01'],
                ['amount_minor' => 5000, 'due_at' => '2099-01-01'],
            ]])->assertConflict();
        $this->assertSame(1, DB::table('student_charges')->where('student_id', $student['id'])->count());
    }

    public function test_overdue_students_matches_dashboard_and_warsaw_civil_date(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 12, 9)->setTime(23, 30));
        $actor = $this->financeActor();
        $a = $this->student($actor, ['first_name' => 'A']);
        $b = $this->student($actor, ['first_name' => 'B', 'pesel' => null, 'no_pesel' => true, 'birth_date' => '1992-03-14']);
        $c = $this->student($actor, ['first_name' => 'C', 'pesel' => null, 'no_pesel' => true, 'birth_date' => '1993-03-14']);
        $finance = app(StudentFinanceService::class);
        $charge = fn (array $student, int $amount, ?string $due): array => $finance->createCharge($actor['session_id'], $student['id'], [
            'title' => 'Rata',
            'amount' => ['amount_minor' => $amount, 'currency' => 'PLN'],
            'due_at' => $due,
        ], (string) Str::uuid7());
        $first = $charge($a, 10000, '2026-12-08');
        $charge($a, 4000, '2026-12-09');
        $charge($b, 8000, '2026-12-10');
        $charge($c, 12000, null);
        $cancelled = $charge($a, 9000, '2026-12-01');
        $finance->cancelCharge($actor['session_id'], $a['id'], $cancelled['id'], 'Korekta', (string) Str::uuid7());
        $payment = $finance->recordPayment($actor['session_id'], $a['id'], [
            'charge_id' => $first['id'],
            'amount' => ['amount_minor' => 3000, 'currency' => 'PLN'],
            'paid_at' => now()->toIso8601String(),
        ], (string) Str::uuid7());
        $path = '/api/v1/finance/overdue-students';
        $this->withSession(['auth_session_id' => $actor['session_id']])->getJson($path)->assertOk()->assertExactJson([[
            'student_id' => $a['id'],
            'first_name' => 'A',
            'last_name' => 'Nowak',
            'overdue_minor' => 11000,
            'oldest_due_at' => '2026-12-08',
        ]]);
        $this->getJson('/api/v1/finance/summary')->assertOk()->assertJsonPath('overdue_minor', 11000)->assertJsonPath('balance_minor', 31000)->assertJsonPath('total_charged_minor', 34000);
        $finance->reversePayment($actor['session_id'], $a['id'], $payment['id'], 'Korekta', (string) Str::uuid7());
        $this->getJson($path)->assertOk()->assertJsonPath('0.overdue_minor', 14000);
        $this->getJson('/api/v1/finance/summary')->assertOk()->assertJsonPath('overdue_minor', 14000);
        $foreign = $this->financeActor();
        $this->withSession(['auth_session_id' => $foreign['session_id']])->getJson($path)->assertOk()->assertExactJson([]);
        $denied = $this->courseActorWithoutFinance();
        $this->withSession(['auth_session_id' => $denied['session_id']])->getJson($path)->assertForbidden();
        FoundationSchema::grant($denied['membership_id'], 'student_finance.view', ['assigned_students']);
        $this->getJson($path)->assertForbidden();
    }

    public function test_organization_summary_counts_only_current_ledger_and_isolates_tenants(): void
    {
        $actor = $this->financeActor();
        $student = $this->student($actor);
        $finance = app(StudentFinanceService::class);
        $charge = $finance->createCharge($actor['session_id'], $student['id'], [
            'title' => 'Rata',
            'amount' => ['amount_minor' => 10000, 'currency' => 'PLN'],
            'due_at' => now('Europe/Warsaw')->subDay()->toDateString(),
        ], (string) Str::uuid7());
        $payment = $finance->recordPayment($actor['session_id'], $student['id'], [
            'charge_id' => $charge['id'],
            'amount' => ['amount_minor' => 3000, 'currency' => 'PLN'],
            'paid_at' => now()->toIso8601String(),
        ], (string) Str::uuid7());
        $cancelled = $finance->createCharge($actor['session_id'], $student['id'], [
            'title' => 'Anulowana',
            'amount' => ['amount_minor' => 9000, 'currency' => 'PLN'],
        ], (string) Str::uuid7());
        $finance->cancelCharge($actor['session_id'], $student['id'], $cancelled['id'], 'Korekta', (string) Str::uuid7());
        $path = '/api/v1/finance/summary';
        $this->withSession(['auth_session_id' => $actor['session_id']])->getJson($path)->assertOk()->assertExactJson([
            'currency' => 'PLN',
            'total_charged_minor' => 10000,
            'total_paid_minor' => 3000,
            'balance_minor' => 7000,
            'overdue_minor' => 7000,
            'students_with_balance' => 1,
        ]);
        $finance->reversePayment($actor['session_id'], $student['id'], $payment['id'], 'Korekta', (string) Str::uuid7());
        $this->getJson($path)->assertOk()->assertJsonPath('balance_minor', 10000)->assertJsonPath('overdue_minor', 10000);
        $foreign = $this->financeActor();
        $this->withSession(['auth_session_id' => $foreign['session_id']])->getJson($path)->assertOk()->assertJsonPath('total_charged_minor', 0)->assertJsonPath('students_with_balance', 0);
        $denied = $this->courseActorWithoutFinance();
        $this->withSession(['auth_session_id' => $denied['session_id']])->getJson($path)->assertForbidden();
        FoundationSchema::grant($denied['membership_id'], 'student_finance.view', ['assigned_students']);
        $this->getJson($path)->assertForbidden();
    }

    public function test_partial_payments_and_reversal_drive_finance_projection_without_mutable_balance(): void
    {
        $actor = $this->financeActor();
        $student = $this->student($actor);
        $finance = app(StudentFinanceService::class);

        $charge = $finance->createCharge($actor['session_id'], $student['id'], [
            'title' => 'Kurs kat. B',
            'amount' => ['amount_minor' => 400000, 'currency' => 'PLN'],
            'due_at' => '2026-09-30',
        ], (string) Str::uuid7());

        $first = $finance->recordPayment($actor['session_id'], $student['id'], [
            'charge_id' => $charge['id'],
            'amount' => ['amount_minor' => 100000, 'currency' => 'PLN'],
            'paid_at' => '2026-09-11T10:00:00+02:00',
            'payment_method' => 'bank_transfer',
        ], (string) Str::uuid7());
        $finance->recordPayment($actor['session_id'], $student['id'], [
            'charge_id' => $charge['id'],
            'amount' => ['amount_minor' => 50000, 'currency' => 'PLN'],
            'paid_at' => '2026-09-11T11:00:00+02:00',
            'payment_method' => 'cash',
        ], (string) Str::uuid7());

        $projected = $finance->listCharges($actor['session_id'], $student['id'])[0];
        $this->assertSame('partially_paid', $projected['status']);
        $this->assertSame(150000, $projected['paid_amount']['amount_minor']);
        $this->assertSame(250000, $projected['remaining_amount']['amount_minor']);

        $summary = $finance->summary($actor['session_id'], $student['id']);
        $this->assertSame(400000, $summary['total_charged']['amount_minor']);
        $this->assertSame(150000, $summary['total_paid']['amount_minor']);
        $this->assertSame(250000, $summary['balance']['amount_minor']);

        $finance->reversePayment(
            $actor['session_id'],
            $student['id'],
            $first['id'],
            'Błędnie przypisana wpłata',
            (string) Str::uuid7(),
        );

        $reopened = $finance->listCharges($actor['session_id'], $student['id'])[0];
        $this->assertSame(50000, $reopened['paid_amount']['amount_minor']);
        $this->assertSame(350000, $reopened['remaining_amount']['amount_minor']);
        $this->assertSame(2, DB::table('student_payments')->where('charge_id', $charge['id'])->count());
        $this->assertSame(1, DB::table('student_payments')->where('charge_id', $charge['id'])->whereNotNull('reversed_at')->count());
    }

    public function test_course_installment_schedule_projects_paid_and_overdue_balances_per_enrollment(): void
    {
        $this->travelTo(now('Europe/Warsaw')->setDate(2026, 12, 25)->setTime(12, 0));
        $actor = $this->financeActor();
        $student = $this->student($actor);
        $instructor = $this->instructor($actor);
        $course = app(CourseEnrollmentService::class)->create($actor['session_id'], $student['id'], [
            'training_type' => 'basic',
            'driving_category_code' => 'B',
            'pkk_number' => 'PKK-FIN-INSTALLMENTS',
            'started_at' => '2026-09-11T08:00:00+02:00',
            'lead_instructor_id' => $instructor['id'],
        ], (string) Str::uuid7());

        $finance = app(StudentFinanceService::class);
        $charge = $finance->createCharge($actor['session_id'], $student['id'], [
            'title' => 'Kurs kat. B — czesne',
            'amount' => ['amount_minor' => 100001, 'currency' => 'PLN'],
            'course_enrollment_id' => $course['id'],
            'due_at' => '2026-11-30',
        ], (string) Str::uuid7());
        $schedule = $finance->splitCharge($actor['session_id'], $student['id'], $charge['id'], [
            ['amount_minor' => 40000, 'due_at' => '2026-12-01'],
            ['amount_minor' => 60001, 'due_at' => '2026-12-10'],
        ], (string) Str::uuid7());

        $finance->recordPayment($actor['session_id'], $student['id'], [
            'charge_id' => $schedule['installments'][0]['id'],
            'amount' => ['amount_minor' => 10000, 'currency' => 'PLN'],
            'paid_at' => now()->toIso8601String(),
        ], (string) Str::uuid7());

        $charges = $finance->listCharges($actor['session_id'], $student['id']);
        $this->assertSame(2, count(array_filter($charges, static fn (array $row): bool => $row['due_state'] === 'overdue')));
        $summary = $finance->summary($actor['session_id'], $student['id']);
        $this->assertSame(100001, $summary['total_charged']['amount_minor']);
        $this->assertSame(10000, $summary['total_paid']['amount_minor']);
        $this->assertSame(90001, $summary['balance']['amount_minor']);
        $this->assertSame(90001, $summary['overdue']['amount_minor']);
        $this->assertCount(1, $summary['by_course']);
        $this->assertSame($course['id'], $summary['by_course'][0]['course_enrollment_id']);
        $this->assertSame(100001, $summary['by_course'][0]['total_charged']['amount_minor']);
        $this->assertSame(10000, $summary['by_course'][0]['total_paid']['amount_minor']);
        $this->assertSame(90001, $summary['by_course'][0]['balance']['amount_minor']);
        $this->assertSame(90001, $summary['by_course'][0]['overdue']['amount_minor']);
        $this->assertSame(2, $summary['by_course'][0]['open_charges']);
        $this->assertSame(2, $summary['by_course'][0]['overdue_charges']);
    }

    public function test_overpayment_cancellation_and_payment_after_cancellation_fail_closed(): void
    {
        $actor = $this->financeActor();
        $student = $this->student($actor);
        $finance = app(StudentFinanceService::class);
        $charge = $finance->createCharge($actor['session_id'], $student['id'], [
            'title' => 'Rata kursu',
            'amount' => ['amount_minor' => 10000, 'currency' => 'PLN'],
        ], (string) Str::uuid7());

        $payment = $finance->recordPayment($actor['session_id'], $student['id'], [
            'charge_id' => $charge['id'],
            'amount' => ['amount_minor' => 6000, 'currency' => 'PLN'],
            'paid_at' => '2026-09-11T10:00:00+02:00',
        ], (string) Str::uuid7());

        $overpayment = $this->captureDomainException(fn () => $finance->recordPayment($actor['session_id'], $student['id'], [
            'charge_id' => $charge['id'],
            'amount' => ['amount_minor' => 5000, 'currency' => 'PLN'],
            'paid_at' => '2026-09-11T10:05:00+02:00',
        ], (string) Str::uuid7()));
        $this->assertSame('RESOURCE_VERSION_CONFLICT', $overpayment->machineCode);

        $cancelWithPayment = $this->captureDomainException(fn () => $finance->cancelCharge(
            $actor['session_id'], $student['id'], $charge['id'], 'Anulowanie', (string) Str::uuid7(),
        ));
        $this->assertSame('RESOURCE_VERSION_CONFLICT', $cancelWithPayment->machineCode);

        $finance->reversePayment(
            $actor['session_id'], $student['id'], $payment['id'], 'Korekta', (string) Str::uuid7(),
        );
        $cancelled = $finance->cancelCharge(
            $actor['session_id'], $student['id'], $charge['id'], 'Kurs anulowany', (string) Str::uuid7(),
        );
        $this->assertSame('cancelled', $cancelled['status']);

        $afterCancel = $this->captureDomainException(fn () => $finance->recordPayment($actor['session_id'], $student['id'], [
            'charge_id' => $charge['id'],
            'amount' => ['amount_minor' => 1000, 'currency' => 'PLN'],
            'paid_at' => '2026-09-11T12:00:00+02:00',
        ], (string) Str::uuid7()));
        $this->assertSame('RESOURCE_VERSION_CONFLICT', $afterCancel->machineCode);

        $summary = $finance->summary($actor['session_id'], $student['id']);
        $this->assertSame(0, $summary['total_charged']['amount_minor']);
        $this->assertSame(0, $summary['total_paid']['amount_minor']);
        $this->assertSame(0, $summary['balance']['amount_minor']);
    }

    public function test_same_idempotency_key_replays_charge_payment_reversal_and_cancel_without_second_effect(): void
    {
        $actor = $this->financeActor();
        $student = $this->student($actor);

        $chargeKey = (string) Str::uuid7();
        $chargePayload = [
            'title' => 'Kurs',
            'amount' => ['amount_minor' => 20000, 'currency' => 'PLN'],
        ];
        $firstCharge = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $chargeKey)
            ->postJson("/api/v1/students/{$student['id']}/charges", $chargePayload)
            ->assertCreated();
        $chargeId = (string) $firstCharge->json('id');
        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $chargeKey)
            ->postJson("/api/v1/students/{$student['id']}/charges", $chargePayload)
            ->assertCreated()
            ->assertJsonPath('id', $chargeId);
        $this->assertSame(1, DB::table('student_charges')->where('student_id', $student['id'])->count());

        $paymentKey = (string) Str::uuid7();
        $paymentPayload = [
            'charge_id' => $chargeId,
            'amount' => ['amount_minor' => 20000, 'currency' => 'PLN'],
            'paid_at' => '2026-09-11T10:00:00+02:00',
            'payment_method' => 'cash',
        ];
        $firstPayment = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $paymentKey)
            ->postJson("/api/v1/students/{$student['id']}/payments", $paymentPayload)
            ->assertCreated();
        $paymentId = (string) $firstPayment->json('id');
        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $paymentKey)
            ->postJson("/api/v1/students/{$student['id']}/payments", $paymentPayload)
            ->assertCreated()
            ->assertJsonPath('id', $paymentId);
        $this->assertSame(1, DB::table('student_payments')->where('charge_id', $chargeId)->count());

        $reverseKey = (string) Str::uuid7();
        $reversePayload = ['reason' => 'Korekta'];
        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $reverseKey)
            ->postJson("/api/v1/students/{$student['id']}/payments/{$paymentId}/reverse", $reversePayload)
            ->assertOk();
        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $reverseKey)
            ->postJson("/api/v1/students/{$student['id']}/payments/{$paymentId}/reverse", $reversePayload)
            ->assertOk();
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'student_payment_reversed')->where('entity_id', $paymentId)->count());

        $cancelKey = (string) Str::uuid7();
        $cancelPayload = ['reason' => 'Kurs anulowany'];
        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $cancelKey)
            ->postJson("/api/v1/students/{$student['id']}/charges/{$chargeId}/cancel", $cancelPayload)
            ->assertOk();
        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $cancelKey)
            ->postJson("/api/v1/students/{$student['id']}/charges/{$chargeId}/cancel", $cancelPayload)
            ->assertOk();
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'student_charge_cancelled')->where('entity_id', $chargeId)->count());
    }

    public function test_course_initial_cost_creates_one_exact_origin_and_retry_does_not_duplicate_charge(): void
    {
        $actor = $this->financeActor();
        $student = $this->student($actor);
        $instructor = $this->instructor($actor);
        $key = (string) Str::uuid7();
        $payload = [
            'training_type' => 'basic',
            'driving_category_code' => 'B',
            'pkk_number' => 'PKK-FINANCE-100',
            'started_at' => '2026-09-11T08:00:00+02:00',
            'lead_instructor_id' => $instructor['id'],
            'initial_cost' => ['amount_minor' => 350000, 'currency' => 'PLN'],
        ];

        $created = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $key)
            ->postJson("/api/v1/students/{$student['id']}/course-enrollments", $payload)
            ->assertCreated()
            ->assertJsonPath('initial_cost.amount_minor', 350000)
            ->assertJsonPath('initial_cost.currency', 'PLN');
        $courseId = (string) $created->json('id');

        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $key)
            ->postJson("/api/v1/students/{$student['id']}/course-enrollments", $payload)
            ->assertCreated()
            ->assertJsonPath('id', $courseId);

        $this->assertSame(1, DB::table('student_charges')->where('course_enrollment_id', $courseId)->count());
        $this->assertSame(1, DB::table('course_cost_charge_origins')->where('course_enrollment_id', $courseId)->count());

        app(StudentFinanceService::class)->createCharge($actor['session_id'], $student['id'], [
            'title' => 'Dodatkowa należność',
            'amount' => ['amount_minor' => 10000, 'currency' => 'PLN'],
            'course_enrollment_id' => $courseId,
        ], (string) Str::uuid7());

        $this->assertSame(2, DB::table('student_charges')->where('course_enrollment_id', $courseId)->count());
        $this->assertSame(1, DB::table('course_cost_charge_origins')->where('course_enrollment_id', $courseId)->count());
    }

    public function test_initial_cost_requires_finance_permission_and_rolls_back_whole_course(): void
    {
        $actor = $this->courseActorWithoutFinance();
        $student = $this->student($actor);
        $instructor = $this->instructor($actor);

        try {
            app(CourseEnrollmentService::class)->create($actor['session_id'], $student['id'], [
                'training_type' => 'basic',
                'driving_category_code' => 'B',
                'pkk_number' => 'PKK-NO-FINANCE',
                'started_at' => '2026-09-11T08:00:00+02:00',
                'lead_instructor_id' => $instructor['id'],
                'initial_cost' => ['amount_minor' => 300000, 'currency' => 'PLN'],
            ], (string) Str::uuid7());
            $this->fail('Expected finance authorization failure.');
        } catch (AuthorizationException) {
            $this->assertDatabaseCount('course_enrollments', 0);
            $this->assertDatabaseCount('student_charges', 0);
            $this->assertDatabaseCount('course_cost_charge_origins', 0);
            $this->assertDatabaseCount('pkk_profiles', 0);
        }
    }

    public function test_dbt_fin_001_exact_student_course_charge_payment_currency_relations_fail_closed(): void
    {
        $actor = $this->financeActor();
        $studentA = $this->student($actor);
        $studentB = $this->student($actor, [
            'pesel' => null,
            'no_pesel' => true,
            'birth_date' => '1992-03-14',
        ]);
        $instructor = $this->instructor($actor);

        $studentBCourse = app(CourseEnrollmentService::class)->create(
            $actor['session_id'],
            $studentB['id'],
            [
                'training_type' => 'basic',
                'driving_category_code' => 'B',
                'pkk_number' => 'PKK-FIN-REL-B',
                'started_at' => '2026-09-11T08:00:00+02:00',
                'lead_instructor_id' => $instructor['id'],
            ],
            (string) Str::uuid7(),
        );

        $finance = app(StudentFinanceService::class);
        $wrongStudentCourse = $this->captureDomainException(fn () => $finance->createCharge(
            $actor['session_id'],
            $studentA['id'],
            [
                'title' => 'Nieprawidłowy kurs',
                'amount' => ['amount_minor' => 10000, 'currency' => 'PLN'],
                'course_enrollment_id' => $studentBCourse['id'],
            ],
            (string) Str::uuid7(),
        ));
        $this->assertSame('VALIDATION_FAILED', $wrongStudentCourse->machineCode);
        $this->assertDatabaseCount('student_charges', 0);

        $other = $this->financeActor();
        $otherStudent = $this->student($other);
        $otherInstructor = $this->instructor($other);
        $foreignCourse = app(CourseEnrollmentService::class)->create(
            $other['session_id'],
            $otherStudent['id'],
            [
                'training_type' => 'basic',
                'driving_category_code' => 'B',
                'pkk_number' => 'PKK-FIN-REL-FOREIGN',
                'started_at' => '2026-09-11T09:00:00+02:00',
                'lead_instructor_id' => $otherInstructor['id'],
            ],
            (string) Str::uuid7(),
        );

        $foreignCourseAttempt = $this->captureDomainException(fn () => $finance->createCharge(
            $actor['session_id'],
            $studentA['id'],
            [
                'title' => 'Obcy kurs',
                'amount' => ['amount_minor' => 10000, 'currency' => 'PLN'],
                'course_enrollment_id' => $foreignCourse['id'],
            ],
            (string) Str::uuid7(),
        ));
        $this->assertSame('VALIDATION_FAILED', $foreignCourseAttempt->machineCode);
        $this->assertDatabaseCount('student_charges', 0);

        $charge = $finance->createCharge($actor['session_id'], $studentA['id'], [
            'title' => 'Prawidłowa należność',
            'amount' => ['amount_minor' => 20000, 'currency' => 'PLN'],
        ], (string) Str::uuid7());

        $wrongCurrency = $this->captureDomainException(fn () => $finance->recordPayment(
            $actor['session_id'],
            $studentA['id'],
            [
                'charge_id' => $charge['id'],
                'amount' => ['amount_minor' => 5000, 'currency' => 'EUR'],
                'paid_at' => '2026-09-11T10:00:00+02:00',
            ],
            (string) Str::uuid7(),
        ));
        $this->assertSame('VALIDATION_FAILED', $wrongCurrency->machineCode);
        $this->assertDatabaseCount('student_payments', 0);

        $stored = DB::table('student_charges')->where('id', $charge['id'])->firstOrFail();
        $this->assertSame($actor['organization_id'], (string) $stored->organization_id);
        $this->assertSame($studentA['id'], (string) $stored->student_id);
        $this->assertSame('PLN', (string) $stored->currency);
    }

    public function test_cross_tenant_finance_target_is_not_visible(): void
    {
        $owner = $this->financeActor();
        $other = $this->financeActor();
        $student = $this->student($owner);

        $exception = $this->captureDomainException(
            fn () => app(StudentFinanceService::class)->listCharges($other['session_id'], $student['id']),
        );

        $this->assertSame('RESOURCE_NOT_FOUND', $exception->machineCode);
    }

    /** @return array{organization_id:string,user_id:string,membership_id:string,session_id:string} */
    private function financeActor(): array
    {
        $actor = $this->courseActorWithoutFinance();
        foreach ([
            'student_finance.view',
            'student_finance.create_charge',
            'student_finance.cancel_charge',
            'student_finance.record_payment',
            'student_finance.reverse_payment',
        ] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }

        return $actor;
    }

    /** @return array{organization_id:string,user_id:string,membership_id:string,session_id:string} */
    private function courseActorWithoutFinance(): array
    {
        $actor = FoundationSchema::actor();
        foreach ([
            'students.view', 'students.create',
            'courses.view', 'courses.create',
        ] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }

        return $actor;
    }

    /**
     * @param  array{organization_id:string,user_id:string,membership_id:string,session_id:string}  $actor
     * @param  array<string,mixed>  $overrides
     * @return array<string,mixed>
     */
    private function student(array $actor, array $overrides = []): array
    {
        return app(StudentService::class)->create($actor['session_id'], [
            'first_name' => 'Anna',
            'last_name' => 'Nowak',
            'pesel' => '02070803628',
            'no_pesel' => false,
            ...$overrides,
        ], (string) Str::uuid7());
    }

    /**
     * @param  array{organization_id:string,user_id:string,membership_id:string,session_id:string}  $actor
     * @return array<string,mixed>
     */
    private function instructor(array $actor): array
    {
        return app(StaffService::class)->create($actor['session_id'], [
            'email' => 'finance.instructor.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
            'first_name' => 'Jan',
            'last_name' => 'Instruktor',
            'staff_type_codes' => ['Instructor'],
            'category_ids' => [],
            'location_ids' => [],
        ], (string) Str::uuid7());
    }

    /** @param callable():mixed $callback */
    private function captureDomainException(callable $callback): ResourceDomainException
    {
        try {
            $callback();
        } catch (ResourceDomainException $exception) {
            return $exception;
        }

        $this->fail('Expected ResourceDomainException.');
    }
}
