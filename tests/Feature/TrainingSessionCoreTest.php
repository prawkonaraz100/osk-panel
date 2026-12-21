<?php

namespace Tests\Feature;

use App\Modules\CalendarTraining\GroupTrainingSessionService;
use App\Modules\CalendarTraining\TrainingSessionService;
use App\Modules\ResourcesCore\ResourceDomainException;
use App\Modules\ResourcesCore\StaffService;
use App\Modules\StudentsCourses\CourseEnrollmentService;
use App\Modules\StudentsCourses\StudentService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class TrainingSessionCoreTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FoundationSchema::reset();
    }

    public function test_planned_session_creates_exact_shared_claims_and_rejects_overlap_but_allows_adjacent_interval(): void
    {
        $fixture = $this->fixture();
        $first = $this->training()->create(
            $fixture['actor']['session_id'],
            $fixture['course']['id'],
            $this->sessionPayload($fixture['instructor']['id'], '2026-09-11T10:00:00+02:00', '2026-09-11T11:00:00+02:00'),
            (string) Str::uuid7(),
        );

        $this->assertSame(2, DB::table('calendar_resource_claims')->where('claim_owner_id', $first['id'])->count());
        $this->assertSame(0, DB::table('training_session_attendance')->where('training_session_id', $first['id'])->count());
        $this->assertSame(0, DB::table('training_hour_ledger_entries')->where('training_session_id', $first['id'])->count());

        $exception = $this->captureDomainException(fn () => $this->training()->create(
            $fixture['actor']['session_id'],
            $fixture['course']['id'],
            $this->sessionPayload($fixture['instructor']['id'], '2026-09-11T10:30:00+02:00', '2026-09-11T11:30:00+02:00'),
            (string) Str::uuid7(),
        ));
        $this->assertSame('CALENDAR_RESOURCE_CONFLICT', $exception->machineCode);
        $this->assertSame(1, DB::table('training_sessions')->count());

        $adjacent = $this->training()->create(
            $fixture['actor']['session_id'],
            $fixture['course']['id'],
            $this->sessionPayload($fixture['instructor']['id'], '2026-09-11T11:00:00+02:00', '2026-09-11T12:00:00+02:00'),
            (string) Str::uuid7(),
        );
        $this->assertSame('planned', $adjacent['status']);
        $this->assertSame(2, DB::table('training_sessions')->count());
    }

    public function test_verified_present_attendance_then_complete_creates_exactly_one_credit_and_releases_claims(): void
    {
        $fixture = $this->fixture();
        $session = $this->training()->create(
            $fixture['actor']['session_id'],
            $fixture['course']['id'],
            $this->sessionPayload($fixture['instructor']['id']),
            (string) Str::uuid7(),
        );

        $attendance = $this->training()->recordAttendance(
            $fixture['actor']['session_id'],
            $session['id'],
            'present',
            (string) Str::uuid7(),
            '"v1"',
        );
        $this->assertSame(2, $attendance['session_version']);

        $completed = $this->training()->complete($fixture['actor']['session_id'], $session['id'], (string) Str::uuid7());
        $this->assertSame('completed', $completed['status']);
        $this->assertSame(3, $completed['version']);
        $this->assertSame(1, DB::table('training_hour_ledger_entries')->where('training_session_id', $session['id'])->where('entry_type', 'credit')->count());
        $credit = DB::table('training_hour_ledger_entries')->where('training_session_id', $session['id'])->firstOrFail();
        $this->assertSame(60, (int) $credit->minutes);
        $this->assertSame('theory', $credit->training_part);
        $this->assertSame(0, DB::table('calendar_resource_claims')->where('claim_owner_id', $session['id'])->count());

        $freshSecondComplete = $this->captureDomainException(fn () => $this->training()->complete(
            $fixture['actor']['session_id'],
            $session['id'],
            (string) Str::uuid7(),
        ));
        $this->assertSame('RESOURCE_VERSION_CONFLICT', $freshSecondComplete->machineCode);
        $this->assertSame(1, DB::table('training_hour_ledger_entries')->where('training_session_id', $session['id'])->where('entry_type', 'credit')->count());
    }

    public function test_absent_completion_and_cancellation_never_credit_formal_time(): void
    {
        $fixture = $this->fixture();
        $absent = $this->training()->create(
            $fixture['actor']['session_id'],
            $fixture['course']['id'],
            $this->sessionPayload($fixture['instructor']['id']),
            (string) Str::uuid7(),
        );
        $this->training()->recordAttendance($fixture['actor']['session_id'], $absent['id'], 'absent', (string) Str::uuid7(), '"v1"');
        $this->training()->complete($fixture['actor']['session_id'], $absent['id'], (string) Str::uuid7());
        $this->assertSame(0, DB::table('training_hour_ledger_entries')->where('training_session_id', $absent['id'])->count());
        $this->assertSame(0, DB::table('calendar_resource_claims')->where('claim_owner_id', $absent['id'])->count());

        $cancelled = $this->training()->create(
            $fixture['actor']['session_id'],
            $fixture['course']['id'],
            $this->sessionPayload($fixture['instructor']['id'], '2026-09-12T10:00:00+02:00', '2026-09-12T11:00:00+02:00'),
            (string) Str::uuid7(),
        );
        $this->training()->recordAttendance($fixture['actor']['session_id'], $cancelled['id'], 'present', (string) Str::uuid7(), '"v1"');
        $result = $this->training()->cancel($fixture['actor']['session_id'], $cancelled['id'], 'Odwołane zajęcia', (string) Str::uuid7());
        $this->assertSame('cancelled', $result['status']);
        $this->assertSame(1, DB::table('training_session_attendance')->where('training_session_id', $cancelled['id'])->count());
        $this->assertSame(0, DB::table('training_hour_ledger_entries')->where('training_session_id', $cancelled['id'])->count());
        $this->assertSame(0, DB::table('calendar_resource_claims')->where('claim_owner_id', $cancelled['id'])->count());
    }

    public function test_attendance_and_patch_use_training_session_version_and_patch_cannot_change_session_type(): void
    {
        $fixture = $this->fixture();
        $session = $this->training()->create(
            $fixture['actor']['session_id'],
            $fixture['course']['id'],
            $this->sessionPayload($fixture['instructor']['id']),
            (string) Str::uuid7(),
        );

        $missing = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->putJson("/api/v1/training-sessions/{$session['id']}/attendance", ['status' => 'present']);
        $missing->assertStatus(428)->assertJsonPath('error.code', 'PRECONDITION_REQUIRED');

        $attendance = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('If-Match', '"v1"')
            ->putJson("/api/v1/training-sessions/{$session['id']}/attendance", ['status' => 'present']);
        $attendance->assertOk()->assertHeader('ETag', '"v2"');

        $stale = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('If-Match', '"v1"')
            ->patchJson("/api/v1/training-sessions/{$session['id']}", ['ends_at' => '2026-09-11T11:30:00+02:00']);
        $stale->assertConflict()->assertJsonPath('error.code', 'RESOURCE_VERSION_CONFLICT');

        $typeMutation = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('If-Match', '"v2"')
            ->patchJson("/api/v1/training-sessions/{$session['id']}", ['session_type' => 'practical']);
        $typeMutation->assertUnprocessable();
    }

    public function test_http_create_and_complete_are_idempotent_and_do_not_duplicate_credit(): void
    {
        $fixture = $this->fixture();
        $createKey = (string) Str::uuid7();
        $payload = $this->sessionPayload($fixture['instructor']['id']);

        $created = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', $createKey)
            ->postJson("/api/v1/course-enrollments/{$fixture['course']['id']}/training-sessions", $payload);
        $created->assertCreated()->assertHeader('ETag', '"v1"');
        $sessionId = (string) $created->json('id');

        $replay = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', $createKey)
            ->postJson("/api/v1/course-enrollments/{$fixture['course']['id']}/training-sessions", $payload);
        $replay->assertCreated();
        $this->assertSame($sessionId, $replay->json('id'));
        $this->assertSame(1, DB::table('training_sessions')->count());

        $this->training()->recordAttendance($fixture['actor']['session_id'], $sessionId, 'present', (string) Str::uuid7(), '"v1"');
        $completeKey = (string) Str::uuid7();
        $first = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', $completeKey)
            ->postJson("/api/v1/training-sessions/{$sessionId}/complete");
        $first->assertOk()->assertHeader('ETag', '"v3"');

        $second = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', $completeKey)
            ->postJson("/api/v1/training-sessions/{$sessionId}/complete");
        $second->assertOk()->assertHeader('ETag', '"v3"');
        $this->assertSame(1, DB::table('training_hour_ledger_entries')->where('training_session_id', $sessionId)->where('entry_type', 'credit')->count());
    }

    public function test_interactive_completion_rejects_stale_attendance_version_and_replays_fresh_command(): void
    {
        $fixture = $this->fixture();
        $session = $this->training()->create(
            $fixture['actor']['session_id'],
            $fixture['course']['id'],
            $this->sessionPayload($fixture['instructor']['id']),
            (string) Str::uuid7(),
        );
        $sessionId = $session['id'];
        $this->training()->recordAttendance($fixture['actor']['session_id'], $sessionId, 'present', (string) Str::uuid7(), '"v1"');
        $this->training()->recordAttendance($fixture['actor']['session_id'], $sessionId, 'absent', (string) Str::uuid7(), '"v2"');

        $stale = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->withHeader('If-Match', '"v2"')
            ->postJson("/api/v1/training-sessions/{$sessionId}/complete");
        $stale->assertConflict()->assertJsonPath('error.code', 'RESOURCE_VERSION_CONFLICT');
        $this->assertSame('planned', DB::table('training_sessions')->where('id', $sessionId)->value('status'));
        $this->assertSame(0, DB::table('training_hour_ledger_entries')->where('training_session_id', $sessionId)->count());

        $key = (string) Str::uuid7();
        $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', $key)
            ->withHeader('If-Match', '"v3"')
            ->postJson("/api/v1/training-sessions/{$sessionId}/complete")
            ->assertOk()->assertHeader('ETag', '"v4"')->assertJsonPath('status', 'completed');
        $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', $key)
            ->withHeader('If-Match', '"v3"')
            ->postJson("/api/v1/training-sessions/{$sessionId}/complete")
            ->assertOk()->assertHeader('ETag', '"v4"');
        $this->assertSame(0, DB::table('training_hour_ledger_entries')->where('training_session_id', $sessionId)->count());
    }

    public function test_manual_correction_is_append_only_requires_fresh_course_version_and_preserves_nonnegative_projection(): void
    {
        $fixture = $this->fixture();
        $session = $this->training()->create(
            $fixture['actor']['session_id'],
            $fixture['course']['id'],
            $this->sessionPayload($fixture['instructor']['id']),
            (string) Str::uuid7(),
        );
        $this->training()->recordAttendance($fixture['actor']['session_id'], $session['id'], 'present', (string) Str::uuid7(), '"v1"');
        $this->training()->complete($fixture['actor']['session_id'], $session['id'], (string) Str::uuid7());
        $credit = DB::table('training_hour_ledger_entries')->where('training_session_id', $session['id'])->firstOrFail();

        $correction = $this->training()->correctHours(
            $fixture['actor']['session_id'],
            $fixture['course']['id'],
            'theory',
            -15,
            'Korekta protokołu',
            (string) $credit->id,
            (string) Str::uuid7(),
            '"v1"',
        );
        $this->assertSame('correction', $correction['entry_type']);
        $this->assertSame(2, $correction['course_version']);
        $this->assertSame(2, DB::table('training_hour_ledger_entries')->where('course_enrollment_id', $fixture['course']['id'])->count());
        $this->assertSame(45, (int) DB::table('training_hour_ledger_entries')->where('course_enrollment_id', $fixture['course']['id'])->where('training_part', 'theory')->sum('minutes'));

        $stale = $this->captureDomainException(fn () => $this->training()->correctHours(
            $fixture['actor']['session_id'],
            $fixture['course']['id'],
            'theory',
            5,
            'Stale correction',
            null,
            (string) Str::uuid7(),
            '"v1"',
        ));
        $this->assertSame('RESOURCE_VERSION_CONFLICT', $stale->machineCode);

        $negative = $this->captureDomainException(fn () => $this->training()->correctHours(
            $fixture['actor']['session_id'],
            $fixture['course']['id'],
            'theory',
            -100,
            'Invalid negative projection',
            null,
            (string) Str::uuid7(),
            '"v2"',
        ));
        $this->assertSame('VALIDATION_FAILED', $negative->machineCode);
        $this->assertSame(2, DB::table('training_hour_ledger_entries')->where('course_enrollment_id', $fixture['course']['id'])->count());
    }

    public function test_own_scope_is_bound_to_active_staff_profile_and_session_instructor(): void
    {
        $fixture = $this->fixture();
        app(StaffService::class)->createPanelAccount($fixture['actor']['session_id'], $fixture['instructor']['id'], (string) Str::uuid7());
        $link = DB::table('staff_membership_links')->where('staff_profile_id', $fixture['instructor']['id'])->whereNull('unlinked_at')->firstOrFail();
        DB::table('organization_memberships')->where('id', $link->organization_membership_id)->update(['status' => 'active']);
        foreach (['training_sessions.view', 'training_sessions.create', 'training_sessions.edit'] as $permission) {
            FoundationSchema::grant((string) $link->organization_membership_id, $permission, ['own']);
        }

        $ownSessionId = (string) Str::uuid7();
        DB::table('auth_sessions')->insert([
            'id' => $ownSessionId,
            'user_id' => DB::table('organization_memberships')->where('id', $link->organization_membership_id)->value('user_id'),
            'organization_membership_id' => $link->organization_membership_id,
            'token_or_framework_session_hash' => hash('sha256', $ownSessionId),
            'created_at' => now(),
        ]);

        $created = $this->training()->create(
            $ownSessionId,
            $fixture['course']['id'],
            $this->sessionPayload($fixture['instructor']['id']),
            (string) Str::uuid7(),
        );
        $this->assertSame($created['id'], $this->training()->get($ownSessionId, $created['id'])['id']);

        $otherInstructor = $this->instructor($fixture['actor']);
        $other = $this->training()->create(
            $fixture['actor']['session_id'],
            $fixture['course']['id'],
            $this->sessionPayload($otherInstructor['id'], '2026-09-12T10:00:00+02:00', '2026-09-12T11:00:00+02:00'),
            (string) Str::uuid7(),
        );
        $denied = $this->captureDomainException(fn () => $this->training()->get($ownSessionId, $other['id']));
        $this->assertSame('RESOURCE_NOT_FOUND', $denied->machineCode);
    }

    public function test_group_theory_attendance_credits_each_course_once_and_records_append_only_corrections(): void
    {
        $fixture = $this->fixture();
        $this->prepareGroupAttendanceSchema();
        foreach ([
            'group_training_sessions.view', 'group_training_sessions.create',
            'group_training_sessions.attendance', 'group_training_sessions.correct_attendance',
            'group_training_sessions.view_debt',
        ] as $permission) {
            FoundationSchema::grant($fixture['actor']['membership_id'], $permission, ['organization']);
        }

        $secondStudent = app(StudentService::class)->create(
            $fixture['actor']['session_id'],
            ['first_name' => 'Piotr', 'last_name' => 'Kowalski', 'pesel' => null, 'no_pesel' => true, 'birth_date' => '1999-05-17'],
            (string) Str::uuid7(),
        );
        $secondCourse = app(CourseEnrollmentService::class)->create(
            $fixture['actor']['session_id'],
            $secondStudent['id'],
            [
                'training_type' => 'basic',
                'driving_category_code' => 'B',
                'pkk_number' => 'PKK-'.str_replace('-', '', (string) Str::uuid7()),
                'started_at' => '2026-09-11T08:00:00+02:00',
                'declared_theory_minutes' => 120,
                'declared_practical_minutes' => 0,
                'recognized_external_theory_minutes' => 0,
                'recognized_external_practical_minutes' => 0,
                'lead_instructor_id' => $fixture['instructor']['id'],
                'location_id' => null,
            ],
            (string) Str::uuid7(),
        );
        DB::table('course_enrollments')->where('id', $fixture['course']['id'])->update(['declared_theory_minutes' => 120]);

        $groups = app(GroupTrainingSessionService::class);
        $group = $groups->create($fixture['actor']['session_id'], [
            'starts_at' => '2026-09-11T10:00:00+02:00',
            'ends_at' => '2026-09-11T11:00:00+02:00',
            'instructor_id' => $fixture['instructor']['id'],
            'course_enrollment_ids' => [$fixture['course']['id'], $secondCourse['id']],
        ]);
        $this->assertSame(strtotime('2026-09-11T10:00:00+02:00'), strtotime((string) $group['starts_at']));
        $this->assertSame(strtotime('2026-09-11T11:00:00+02:00'), strtotime((string) $group['ends_at']));
        $this->assertCount(2, $group['participants']);
        $this->assertSame(3, DB::table('calendar_resource_claims')
            ->where('organization_id', $fixture['actor']['organization_id'])
            ->where('claim_owner_kind', 'group_training_session')
            ->where('claim_owner_id', $group['id'])->count());
        try {
            DB::transaction(function () use ($group, $fixture): void {
                DB::table('group_training_session_participants')->insert([
                    'id' => (string) Str::uuid7(),
                    'organization_id' => (string) Str::uuid7(),
                    'group_training_session_id' => $group['id'],
                    'course_enrollment_id' => $fixture['course']['id'],
                    'attendance_status' => 'pending',
                    'credited_minutes' => 0,
                    'version' => 1,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });
            $this->fail('Cross-organization participant insert should violate the composite tenant foreign key.');
        } catch (QueryException $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }
        foreach ($group['participants'] as $participant) {
            $status = $participant['course_enrollment_id'] === $fixture['course']['id'] ? 'present' : 'absent';
            $groups->attendance($fixture['actor']['session_id'], $group['id'], $participant['id'], $status, 'Lista obecności', false);
        }

        $completed = $groups->complete($fixture['actor']['session_id'], $group['id']);
        $this->assertSame('completed', $completed['status']);
        $this->assertSame(0, DB::table('calendar_resource_claims')->where('claim_owner_kind', 'group_training_session')->where('claim_owner_id', $group['id'])->count());
        $this->assertSame(1, DB::table('training_hour_ledger_entries')->where('group_training_session_id', $group['id'])->where('entry_type', 'credit')->count());
        $replacement = $this->training()->create(
            $fixture['actor']['session_id'],
            $fixture['course']['id'],
            $this->sessionPayload($fixture['instructor']['id'], '2026-09-11T10:00:00+02:00', '2026-09-11T11:00:00+02:00'),
            (string) Str::uuid7(),
        );
        $this->assertSame('planned', $replacement['status'], 'Completed group sessions must release participant and instructor claims.');
        $groups->complete($fixture['actor']['session_id'], $group['id']);
        $this->assertSame(1, DB::table('training_hour_ledger_entries')->where('group_training_session_id', $group['id'])->where('entry_type', 'credit')->count());

        $first = collect($group['participants'])->firstWhere('course_enrollment_id', $fixture['course']['id']);
        $this->assertNotNull($first);
        $groups->attendance($fixture['actor']['session_id'], $group['id'], $first['id'], 'absent', 'Korekta podpisanej listy', true);
        $this->assertSame(3, DB::table('group_training_attendance_events')->where('group_training_session_id', $group['id'])->count());
        try {
            DB::transaction(static fn () => DB::table('group_training_attendance_events')->where('group_training_session_id', $group['id'])->update(['reason' => 'tampering']));
            $this->fail('Attendance history update should be rejected by the database trigger.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('append-only', $exception->getMessage());
        }
        $this->assertSame(0, (int) DB::table('training_hour_ledger_entries')->where('group_training_session_id', $group['id'])
            ->where('course_enrollment_id', $first['course_enrollment_id'])->sum('minutes'));
        $firstCredit = DB::table('training_hour_ledger_entries')->where('group_training_session_id', $group['id'])
            ->where('course_enrollment_id', $first['course_enrollment_id'])->where('entry_type', 'credit')->first();
        $firstCorrection = DB::table('training_hour_ledger_entries')->where('group_training_session_id', $group['id'])
            ->where('course_enrollment_id', $first['course_enrollment_id'])->where('entry_type', 'correction')->first();
        $this->assertNotNull($firstCredit);
        $this->assertNotNull($firstCorrection);
        $this->assertSame($firstCredit->id, $firstCorrection->source_entry_id);
        $this->assertSame($group['id'], $firstCorrection->group_training_session_id);
        $this->assertSame(0, (int) DB::table('training_hour_ledger_entries')->where('group_training_session_id', $group['id'])
            ->where('course_enrollment_id', $secondCourse['id'])->sum('minutes'));

        $debt = $groups->debt($fixture['actor']['session_id']);
        $firstDebt = collect($debt)->firstWhere('course_enrollment_id', $fixture['course']['id']);
        $secondDebt = collect($debt)->firstWhere('course_enrollment_id', $secondCourse['id']);
        $this->assertSame(120, $firstDebt['outstanding_minutes']);
        $this->assertSame(120, $secondDebt['outstanding_minutes']);

        $second = collect($group['participants'])->firstWhere('course_enrollment_id', $secondCourse['id']);
        $this->assertNotNull($second);
        $groups->attendance($fixture['actor']['session_id'], $group['id'], $second['id'], 'present', 'Korekta nieobecności', true);
        $this->assertSame(4, DB::table('group_training_attendance_events')->where('group_training_session_id', $group['id'])->count());
        $this->assertSame(60, (int) DB::table('training_hour_ledger_entries')->where('group_training_session_id', $group['id'])
            ->where('course_enrollment_id', $secondCourse['id'])->sum('minutes'));
        $this->assertSame(1, DB::table('training_hour_ledger_entries')->where('group_training_session_id', $group['id'])
            ->where('course_enrollment_id', $secondCourse['id'])->where('entry_type', 'credit')->count());
        $updatedDebt = $groups->debt($fixture['actor']['session_id']);
        $updatedSecondDebt = collect($updatedDebt)->firstWhere('course_enrollment_id', $secondCourse['id']);
        $this->assertSame(60, $updatedSecondDebt['outstanding_minutes']);
    }

    public function test_bulk_practical_completion_records_explicit_attendance_and_credits_only_present_lessons(): void
    {
        $fixture = $this->fixture();
        $firstPayload = $this->sessionPayload($fixture['instructor']['id'], '2026-09-11T10:00:00+02:00', '2026-09-11T11:00:00+02:00');
        $firstPayload['session_type'] = 'practical';
        $secondPayload = $this->sessionPayload($fixture['instructor']['id'], '2026-09-11T11:00:00+02:00', '2026-09-11T12:00:00+02:00');
        $secondPayload['session_type'] = 'practical';
        $first = $this->training()->create($fixture['actor']['session_id'], $fixture['course']['id'], $firstPayload, (string) Str::uuid7());
        $second = $this->training()->create($fixture['actor']['session_id'], $fixture['course']['id'], $secondPayload, (string) Str::uuid7());

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/bulk-complete', [
                'updates' => [
                    ['training_session_id' => $second['id'], 'version' => 1, 'attendance_status' => 'absent'],
                    ['training_session_id' => $first['id'], 'version' => 1, 'attendance_status' => 'present'],
                ],
            ]);

        $response->assertOk()->assertJsonPath('count', 2)->assertJsonCount(2, 'completed');
        $this->assertSame(2, DB::table('training_sessions')->where('status', 'completed')->count());
        $this->assertSame(1, DB::table('training_hour_ledger_entries')->where('training_session_id', $first['id'])->where('entry_type', 'credit')->count());
        $this->assertSame(0, DB::table('training_hour_ledger_entries')->where('training_session_id', $second['id'])->where('entry_type', 'credit')->count());
        $this->assertSame(60, (int) DB::table('training_hour_ledger_entries')->where('training_session_id', $first['id'])->sum('minutes'));
        $this->assertSame(0, DB::table('calendar_resource_claims')->whereIn('claim_owner_id', [$first['id'], $second['id']])->count());
        $this->assertSame('present', DB::table('training_session_attendance')->where('training_session_id', $first['id'])->value('status'));
        $this->assertSame('absent', DB::table('training_session_attendance')->where('training_session_id', $second['id'])->value('status'));
    }

    public function test_bulk_practical_completion_rejects_lessons_from_different_osk_local_days(): void
    {
        $fixture = $this->fixture();
        DB::table('organizations')->where('id', $fixture['actor']['organization_id'])->update([
            'timezone' => 'America/Los_Angeles',
        ]);

        // These instants share a UTC date, but fall on different OSK-local dates.
        $firstPayload = $this->sessionPayload($fixture['instructor']['id'], '2026-09-11T06:30:00+00:00', '2026-09-11T07:30:00+00:00');
        $firstPayload['session_type'] = 'practical';
        $secondPayload = $this->sessionPayload($fixture['instructor']['id'], '2026-09-11T08:30:00+00:00', '2026-09-11T09:30:00+00:00');
        $secondPayload['session_type'] = 'practical';
        $first = $this->training()->create($fixture['actor']['session_id'], $fixture['course']['id'], $firstPayload, (string) Str::uuid7());
        $second = $this->training()->create($fixture['actor']['session_id'], $fixture['course']['id'], $secondPayload, (string) Str::uuid7());

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/bulk-complete', [
                'updates' => [
                    ['training_session_id' => $first['id'], 'version' => 1, 'attendance_status' => 'present'],
                    ['training_session_id' => $second['id'], 'version' => 1, 'attendance_status' => 'absent'],
                ],
            ]);

        $response->assertStatus(422);
        $this->assertSame(2, DB::table('training_sessions')->where('status', 'planned')->count());
        $this->assertSame(0, DB::table('training_session_attendance')->count());
        $this->assertSame(0, DB::table('training_hour_ledger_entries')->where('entry_type', 'credit')->count());
        $this->assertSame(4, DB::table('calendar_resource_claims')->count());
    }

    public function test_bulk_practical_completion_is_atomic_when_any_selected_version_is_stale(): void
    {
        $fixture = $this->fixture();
        $firstPayload = $this->sessionPayload($fixture['instructor']['id'], '2026-09-11T10:00:00+02:00', '2026-09-11T11:00:00+02:00');
        $firstPayload['session_type'] = 'practical';
        $secondPayload = $this->sessionPayload($fixture['instructor']['id'], '2026-09-11T11:00:00+02:00', '2026-09-11T12:00:00+02:00');
        $secondPayload['session_type'] = 'practical';
        $first = $this->training()->create($fixture['actor']['session_id'], $fixture['course']['id'], $firstPayload, (string) Str::uuid7());
        $second = $this->training()->create($fixture['actor']['session_id'], $fixture['course']['id'], $secondPayload, (string) Str::uuid7());

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/bulk-complete', [
                'updates' => [
                    ['training_session_id' => $first['id'], 'version' => 1, 'attendance_status' => 'present'],
                    ['training_session_id' => $second['id'], 'version' => 9, 'attendance_status' => 'absent'],
                ],
            ]);

        $response->assertStatus(409);
        $this->assertSame(2, DB::table('training_sessions')->where('status', 'planned')->count());
        $this->assertSame(0, DB::table('training_session_attendance')->count());
        $this->assertSame(0, DB::table('training_hour_ledger_entries')->where('entry_type', 'credit')->count());
        $this->assertSame(4, DB::table('calendar_resource_claims')->count());
    }

    public function test_bulk_practical_completion_is_idempotent_and_rejects_theory_sessions(): void
    {
        $fixture = $this->fixture();
        $firstPayload = $this->sessionPayload($fixture['instructor']['id'], '2026-09-11T10:00:00+02:00', '2026-09-11T11:00:00+02:00');
        $firstPayload['session_type'] = 'practical';
        $secondPayload = $this->sessionPayload($fixture['instructor']['id'], '2026-09-11T11:00:00+02:00', '2026-09-11T12:00:00+02:00');
        $secondPayload['session_type'] = 'practical';
        $first = $this->training()->create($fixture['actor']['session_id'], $fixture['course']['id'], $firstPayload, (string) Str::uuid7());
        $second = $this->training()->create($fixture['actor']['session_id'], $fixture['course']['id'], $secondPayload, (string) Str::uuid7());
        $key = (string) Str::uuid7();
        $payload = [
            'updates' => [
                ['training_session_id' => $first['id'], 'version' => 1, 'attendance_status' => 'present'],
                ['training_session_id' => $second['id'], 'version' => 1, 'attendance_status' => 'present'],
            ],
        ];

        $firstResponse = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/calendar/driving-lessons/bulk-complete', $payload);
        $firstResponse->assertOk()->assertJsonPath('count', 2);

        $replay = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/calendar/driving-lessons/bulk-complete', $payload);
        $replay->assertOk()->assertExactJson($firstResponse->json());
        $this->assertSame(2, DB::table('training_hour_ledger_entries')->where('entry_type', 'credit')->count());

        $theory = $this->training()->create(
            $fixture['actor']['session_id'],
            $fixture['course']['id'],
            $this->sessionPayload($fixture['instructor']['id'], '2026-09-11T12:00:00+02:00', '2026-09-11T13:00:00+02:00'),
            (string) Str::uuid7(),
        );
        $practical = $this->training()->create($fixture['actor']['session_id'], $fixture['course']['id'], $firstPayload, (string) Str::uuid7());
        $invalid = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/bulk-complete', [
                'updates' => [
                    ['training_session_id' => $theory['id'], 'version' => 1, 'attendance_status' => 'present'],
                    ['training_session_id' => $practical['id'], 'version' => 1, 'attendance_status' => 'present'],
                ],
            ]);
        $invalid->assertStatus(409);
        $this->assertSame('planned', DB::table('training_sessions')->where('id', $practical['id'])->value('status'));
        $this->assertSame(0, DB::table('training_session_attendance')->where('training_session_id', $practical['id'])->count());
    }

    private function prepareGroupAttendanceSchema(): void
    {
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS course_enrollments_org_id_unique ON course_enrollments (organization_id, id)');
        DB::statement('ALTER TABLE training_hour_ledger_entries ADD COLUMN IF NOT EXISTS group_training_session_id uuid NULL');
        DB::statement(<<<'SQL'
CREATE TABLE group_training_sessions (
    id uuid PRIMARY KEY, organization_id uuid NOT NULL, instructor_id uuid NOT NULL,
    starts_at timestamptz NOT NULL, ends_at timestamptz NOT NULL, duration_minutes integer NOT NULL,
    status varchar(24) NOT NULL, version integer NOT NULL, created_by_user_id uuid NOT NULL,
    created_at timestamptz NOT NULL, updated_at timestamptz NOT NULL,
    UNIQUE (organization_id, id)
)
SQL);
        DB::statement(<<<'SQL'
CREATE TABLE group_training_session_participants (
    id uuid PRIMARY KEY, organization_id uuid NOT NULL, group_training_session_id uuid NOT NULL,
    course_enrollment_id uuid NOT NULL, attendance_status varchar(24) NOT NULL,
    credited_minutes integer NOT NULL, version integer NOT NULL, created_at timestamptz NOT NULL, updated_at timestamptz NOT NULL,
    FOREIGN KEY (organization_id, group_training_session_id) REFERENCES group_training_sessions (organization_id, id),
    FOREIGN KEY (organization_id, course_enrollment_id) REFERENCES course_enrollments (organization_id, id),
    UNIQUE (organization_id, id),
    UNIQUE (organization_id, group_training_session_id, id),
    UNIQUE (group_training_session_id, course_enrollment_id),
    UNIQUE (organization_id, group_training_session_id, course_enrollment_id)
)
SQL);
        DB::statement(<<<'SQL'
ALTER TABLE training_hour_ledger_entries
ADD CONSTRAINT training_hour_ledger_group_participant_fk
FOREIGN KEY (organization_id, group_training_session_id, course_enrollment_id)
REFERENCES group_training_session_participants (organization_id, group_training_session_id, course_enrollment_id)
SQL);
        DB::statement(<<<'SQL'
CREATE TABLE group_training_attendance_events (
    id uuid PRIMARY KEY, organization_id uuid NOT NULL, group_training_session_id uuid NOT NULL,
    participant_id uuid NOT NULL,
    FOREIGN KEY (organization_id, group_training_session_id, participant_id) REFERENCES group_training_session_participants (organization_id, group_training_session_id, id),
    event_type varchar(24) NOT NULL, previous_status varchar(24) NULL, new_status varchar(24) NOT NULL,
    previous_minutes integer NULL, new_minutes integer NOT NULL, reason text NOT NULL,
    actor_user_id uuid NOT NULL, created_at timestamptz NOT NULL
)
SQL);
        DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION group_training_attendance_events_reject_mutation()
RETURNS trigger
LANGUAGE plpgsql
AS $a14$
BEGIN
    RAISE EXCEPTION 'group training attendance history is append-only';
END;
$a14$
SQL);
        DB::statement(<<<'SQL'
CREATE TRIGGER group_training_attendance_events_immutable
BEFORE UPDATE OR DELETE ON group_training_attendance_events
FOR EACH ROW EXECUTE FUNCTION group_training_attendance_events_reject_mutation()
SQL);
        DB::statement(<<<'SQL'
CREATE UNIQUE INDEX training_hour_ledger_group_credit_unique
ON training_hour_ledger_entries (group_training_session_id, course_enrollment_id)
WHERE group_training_session_id IS NOT NULL AND entry_type = 'credit'
SQL);
    }

    private function training(): TrainingSessionService
    {
        return app(TrainingSessionService::class);
    }

    /**
     * @return array{
     *   actor:array{organization_id:string,user_id:string,membership_id:string,session_id:string},
     *   instructor:array<string,mixed>,
     *   student:array<string,mixed>,
     *   course:array<string,mixed>
     * }
     */
    private function fixture(): array
    {
        $actor = FoundationSchema::actor();
        foreach ([
            'students.view', 'students.create', 'students.edit',
            'courses.view', 'courses.create', 'courses.edit', 'courses.cancel', 'courses.restore', 'courses.stage.change',
            'training_sessions.view', 'training_sessions.create', 'training_sessions.edit', 'training_sessions.cancel',
            'training_hours.correct', 'course_requirements.correct', 'external_training.recognize',
        ] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }

        $instructor = $this->instructor($actor);
        $student = app(StudentService::class)->create(
            $actor['session_id'],
            ['first_name' => 'Anna', 'last_name' => 'Nowak', 'pesel' => '02070803628', 'no_pesel' => false],
            (string) Str::uuid7(),
        );
        $course = app(CourseEnrollmentService::class)->create(
            $actor['session_id'],
            $student['id'],
            [
                'training_type' => 'basic',
                'driving_category_code' => 'B',
                'pkk_number' => 'PKK-'.str_replace('-', '', (string) Str::uuid7()),
                'started_at' => '2026-09-11T08:00:00+02:00',
                'declared_theory_minutes' => 0,
                'declared_practical_minutes' => 0,
                'recognized_external_theory_minutes' => 0,
                'recognized_external_practical_minutes' => 0,
                'lead_instructor_id' => $instructor['id'],
                'location_id' => null,
            ],
            (string) Str::uuid7(),
        );

        return compact('actor', 'instructor', 'student', 'course');
    }

    /**
     * @param  array{organization_id:string,user_id:string,membership_id:string,session_id:string}  $actor
     * @return array<string,mixed>
     */
    private function instructor(array $actor): array
    {
        return app(StaffService::class)->create(
            $actor['session_id'],
            [
                'email' => 'training.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
                'first_name' => 'Jan',
                'last_name' => 'Instruktor',
                'staff_type_codes' => ['Instructor'],
                'category_ids' => [],
                'location_ids' => [],
            ],
            (string) Str::uuid7(),
        );
    }

    /** @return array<string,mixed> */
    private function sessionPayload(string $instructorId, string $startsAt = '2026-09-11T10:00:00+02:00', string $endsAt = '2026-09-11T11:00:00+02:00'): array
    {
        return [
            'session_type' => 'theory',
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'instructor_id' => $instructorId,
            'vehicle_id' => null,
            'location_id' => null,
        ];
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
