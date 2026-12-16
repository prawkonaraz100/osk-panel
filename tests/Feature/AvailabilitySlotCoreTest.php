<?php

namespace Tests\Feature;

use App\Modules\CalendarTraining\AvailabilitySlotService;
use App\Modules\CalendarTraining\CalendarEventService;
use App\Modules\CalendarTraining\InstructorAbsenceService;
use App\Modules\CalendarTraining\LearnerSlotPublicationPreflight;
use App\Modules\CalendarTraining\ScheduleClaimService;
use App\Modules\CalendarTraining\TrainingSessionService;
use App\Modules\ResourcesCore\ResourceDomainException;
use App\Modules\ResourcesCore\StaffService;
use App\Modules\ResourcesCore\VehicleService;
use App\Modules\StudentsCourses\CourseEnrollmentService;
use App\Modules\StudentsCourses\StudentService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class AvailabilitySlotCoreTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FoundationSchema::reset();
    }

    public function test_absence_excludes_second_database_session_until_commit(): void
    {
        $fixture = $this->fixture();
        $session = $fixture['actor']['session_id'];
        $id = $fixture['instructor']['id'];
        $organization = $fixture['actor']['organization_id'];
        $key = 'calendar-resource|'.$organization.'|instructor|'.$id;
        $interval = ['starts_at' => '2026-09-14T07:00:00+00:00', 'ends_at' => '2026-09-14T10:00:00+00:00'];
        $connectionName = DB::getDefaultConnection();
        config(['database.connections.absence_competitor' => config('database.connections.'.$connectionName)]);
        $competitor = DB::connection('absence_competitor');

        try {
            $this->assertNotSame(DB::selectOne('SELECT pg_backend_pid() AS pid')->pid, $competitor->selectOne('SELECT pg_backend_pid() AS pid')->pid);
            DB::transaction(function () use ($session, $id, $interval, $competitor, $key): void {
                app(InstructorAbsenceService::class)->replace($session, $id, [$interval], (string) Str::uuid7());
                $competitor->transaction(function () use ($competitor, $key): void {
                    $lock = $competitor->selectOne('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0)) AS acquired', [$key]);
                    $this->assertFalse($lock->acquired);
                });
            });
            $competitor->transaction(function () use ($competitor, $key): void {
                $lock = $competitor->selectOne('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0)) AS acquired', [$key]);
                $this->assertTrue($lock->acquired);
            });
            DB::setDefaultConnection('absence_competitor');
            $conflict = $this->captureDomainException(fn () => $this->slots()->create($session, ['instructor_id' => $id, ...$interval], (string) Str::uuid7()));
            $this->assertSame('CALENDAR_RESOURCE_CONFLICT', $conflict->machineCode);
            $this->assertDatabaseCount('availability_slots', 0);
        } finally {
            DB::setDefaultConnection($connectionName);
            DB::purge('absence_competitor');
        }
    }

    public function test_absence_holds_shared_resource_lock_and_rejects_calendar_and_slot_changes(): void
    {
        $fixture = $this->fixture();
        $session = $fixture['actor']['session_id'];
        $id = $fixture['instructor']['id'];
        $organization = $fixture['actor']['organization_id'];
        $absence = app(InstructorAbsenceService::class);
        $interval = ['starts_at' => '2026-09-14T07:00:00+00:00', 'ends_at' => '2026-09-14T10:00:00+00:00'];
        DB::transaction(function () use ($absence, $session, $id, $organization, $interval): void {
            $absence->replace($session, $id, [$interval], (string) Str::uuid7());
            $key = 'calendar-resource|'.$organization.'|instructor|'.$id;
            $this->assertTrue(DB::table('pg_locks')
                ->whereRaw('pid = pg_backend_pid()')
                ->where('locktype', 'advisory')
                ->where('granted', true)
                ->whereRaw('classid::bigint = ((hashtextextended(?, 0) >> 32) & 4294967295)', [$key])
                ->whereRaw('objid::bigint = (hashtextextended(?, 0) & 4294967295)', [$key])
                ->where('objsubid', 1)->exists());
        });
        $slot = $this->slots()->create($session, $this->slotPayload($id), (string) Str::uuid7());
        $conflict = $this->captureDomainException(fn () => $this->slots()->update($session, $slot['id'], $interval, (string) Str::uuid7(), '"v1"'));
        $this->assertSame('CALENDAR_RESOURCE_CONFLICT', $conflict->machineCode);
        $this->assertDatabaseHas('availability_slots', ['id' => $slot['id'], 'version' => 1]);
        $this->assertDatabaseCount('availability_slot_lifecycle_events', 1);
        $event = [
            'event_type' => 'general_event',
            'name' => 'Absence conflict',
            'instructor_id' => $id,
            ...$interval,
        ];
        $conflict = $this->captureDomainException(fn () => app(CalendarEventService::class)->create($session, $event, (string) Str::uuid7()));
        $this->assertSame('CALENDAR_RESOURCE_CONFLICT', $conflict->machineCode);
        $this->assertDatabaseCount('calendar_events', 0);
        $this->assertDatabaseCount('calendar_resource_claims', 0);
        app(CalendarEventService::class)->create($session, [
            ...$event,
            'starts_at' => $interval['ends_at'],
            'ends_at' => '2026-09-14T11:00:00+00:00',
        ], (string) Str::uuid7());
        $this->assertDatabaseCount('calendar_events', 1);
        $absence->replace($session, $id, [], (string) Str::uuid7());
        $updated = $this->slots()->update($session, $slot['id'], $interval, (string) Str::uuid7(), '"v1"');
        $this->assertSame(2, $updated['version']);
    }

    public function test_absence_blocks_generation_and_rejects_existing_slot_conflicts(): void
    {
        $fixture = $this->fixture();
        $id = $fixture['instructor']['id'];
        $path = '/api/v1/instructors/'.$id.'/absences';
        $this->withSession(['auth_session_id' => $fixture['actor']['session_id']]);
        $interval = ['starts_at' => '2026-09-14T07:00:00+00:00', 'ends_at' => '2026-09-14T10:00:00+00:00'];
        $this->putJson($path, ['intervals' => [$interval]])->assertOk()->assertExactJson(['intervals' => [$interval]]);
        $this->getJson($path)->assertOk()->assertExactJson(['intervals' => [$interval]]);
        $payload = ['instructor_id' => $id, 'starts_at' => '2026-09-14T09:00:00+02:00', 'ends_at' => '2026-09-14T10:00:00+02:00', 'weeks' => 2];
        $this->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/availability-slots', array_diff_key($payload, ['weeks' => true]))
            ->assertStatus(409)->assertJsonPath('error.code', 'CALENDAR_RESOURCE_CONFLICT');
        $this->assertDatabaseCount('availability_slots', 0);
        $this->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/availability-slots/generate-weekly', $payload)
            ->assertCreated()->assertJsonCount(1, 'created')->assertJsonPath('skipped', 1);
        $conflict = ['starts_at' => '2026-09-21T07:00:00+00:00', 'ends_at' => '2026-09-21T10:00:00+00:00'];
        $this->putJson($path, ['intervals' => [$interval, $conflict]])->assertStatus(422);
        $this->getJson($path)->assertOk()->assertExactJson(['intervals' => [$interval]]);
        $this->assertDatabaseCount('availability_slots', 1);
    }

    public function test_instructor_absence_conflict_preview_is_read_only_and_tenant_scoped(): void
    {
        $fixture = $this->fixture();
        $session = $fixture['actor']['session_id'];
        $instructorId = $fixture['instructor']['id'];
        $organizationId = $fixture['actor']['organization_id'];
        $interval = [
            'starts_at' => '2026-09-14T07:00:00+00:00',
            'ends_at' => '2026-09-14T10:00:00+00:00',
        ];
        $event = app(CalendarEventService::class)->create($session, [
            'event_type' => 'general_event',
            'name' => 'Zajęty termin instruktora',
            'instructor_id' => $instructorId,
            ...$interval,
        ], (string) Str::uuid7());

        $beforeClaims = DB::table('calendar_resource_claims')
            ->where('organization_id', $organizationId)
            ->count();
        $preview = app(InstructorAbsenceService::class)->previewConflicts(
            $session,
            $instructorId,
            $interval['starts_at'],
            $interval['ends_at'],
        );

        $this->assertSame(1, count($preview['conflicts']));
        $this->assertFalse($preview['truncated']);
        $this->assertSame('calendar_event', $preview['conflicts'][0]['kind']);
        $this->assertSame($event['id'], $preview['conflicts'][0]['id']);
        $this->assertSame($beforeClaims, DB::table('calendar_resource_claims')
            ->where('organization_id', $organizationId)
            ->count());
        $this->withSession(['auth_session_id' => $session])
            ->getJson('/api/v1/instructors/'.$instructorId.'/absences?preview=1&from='.urlencode($interval['starts_at']).'&to='.urlencode($interval['ends_at']))
            ->assertOk()
            ->assertJsonPath('conflicts.0.kind', 'calendar_event')
            ->assertJsonPath('conflicts.0.id', $event['id']);
    }

    public function test_saved_template_generates_individual_slots_and_skips_duplicates(): void
    {
        $fixture = $this->fixture();
        $path = '/api/v1/instructors/'.$fixture['instructor']['id'].'/weekly-template';
        $this->withSession(['auth_session_id' => $fixture['actor']['session_id']]);
        $this->putJson($path, ['intervals' => [
            ['day' => 1, 'start' => '09:00', 'end' => '11:30'],
            ['day' => 3, 'start' => '10:00', 'end' => '11:00'],
        ]])->assertOk();
        $payload = ['from' => '2026-09-14', 'to' => '2026-09-20', 'duration_minutes' => 60];
        $this->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson($path.'/generate', $payload)
            ->assertCreated()->assertJsonCount(3, 'created')->assertJsonPath('skipped', 0);
        $this->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson($path.'/generate', $payload)
            ->assertCreated()->assertJsonCount(0, 'created')->assertJsonPath('skipped', 3);
        $this->assertDatabaseCount('availability_slots', 3);
        $this->assertDatabaseCount('calendar_resource_claims', 0);
    }

    public function test_weekly_template_is_persisted_without_creating_slots_and_rejects_overlap(): void
    {
        $fixture = $this->fixture();
        $path = '/api/v1/instructors/'.$fixture['instructor']['id'].'/weekly-template';
        $this->withSession(['auth_session_id' => $fixture['actor']['session_id']]);
        $this->getJson($path)->assertOk()->assertExactJson(['intervals' => []]);
        $intervals = [
            ['day' => 1, 'start' => '09:00', 'end' => '11:00'],
            ['day' => 1, 'start' => '11:00', 'end' => '13:00'],
            ['day' => 5, 'start' => '10:00', 'end' => '12:00'],
        ];
        $this->putJson($path, ['intervals' => $intervals])->assertOk()->assertExactJson(['intervals' => $intervals]);
        $this->getJson($path)->assertOk()->assertExactJson(['intervals' => $intervals]);
        $this->putJson($path, ['intervals' => [...$intervals, ['day' => 1, 'start' => '10:00', 'end' => '12:00']]])->assertStatus(422);
        $this->getJson($path)->assertOk()->assertExactJson(['intervals' => $intervals]);
        $this->assertDatabaseCount('availability_slots', 0);
        $this->assertDatabaseCount('calendar_resource_claims', 0);
        $this->putJson($path, ['intervals' => []])->assertOk()->assertExactJson(['intervals' => []]);
    }

    public function test_weekly_generation_skips_existing_slots_and_is_idempotent(): void
    {
        $fixture = $this->fixture();
        $payload = [...$this->slotPayload($fixture['instructor']['id']), 'weeks' => 3];
        $this->slots()->create($fixture['actor']['session_id'], $this->slotPayload($fixture['instructor']['id']), (string) Str::uuid7());
        $this->withSession(['auth_session_id' => $fixture['actor']['session_id']]);
        $key = (string) Str::uuid7();
        $response = $this->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/availability-slots/generate-weekly', $payload)
            ->assertCreated()->assertJsonCount(2, 'created')->assertJsonPath('skipped', 1);
        $this->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/availability-slots/generate-weekly', $payload)
            ->assertCreated()->assertExactJson($response->json());
        $this->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/availability-slots/generate-weekly', $payload)
            ->assertCreated()->assertJsonCount(0, 'created')->assertJsonPath('skipped', 3);
        $this->assertDatabaseCount('availability_slots', 3);
        $this->assertDatabaseCount('calendar_resource_claims', 0);
    }

    public function test_learner_booking_resource_locks_require_transaction_and_do_not_create_claims(): void
    {
        $fixture = $this->fixture();
        $claims = app(ScheduleClaimService::class);
        $organizationId = $fixture['actor']['organization_id'];
        $studentId = $fixture['student']['id'];
        $instructorId = $fixture['instructor']['id'];

        try {
            $claims->lockAvailabilityBookingResources($organizationId, $studentId, $instructorId, null, null);
            $this->fail('Expected transaction requirement.');
        } catch (\LogicException $exception) {
            $this->assertSame('Schedule claims must be changed inside a PostgreSQL business transaction.', $exception->getMessage());
        }

        DB::transaction(function () use ($claims, $organizationId, $studentId, $instructorId): void {
            $claims->lockAvailabilityBookingResources($organizationId, $studentId, $instructorId, null, null);
            foreach (['student|'.$studentId, 'instructor|'.$instructorId] as $resource) {
                $key = 'calendar-resource|'.$organizationId.'|'.$resource;
                $this->assertTrue(DB::table('pg_locks')
                    ->whereRaw('pid = pg_backend_pid()')
                    ->where('locktype', 'advisory')
                    ->where('granted', true)
                    ->whereRaw('classid::bigint = ((hashtextextended(?, 0) >> 32) & 4294967295)', [$key])
                    ->whereRaw('objid::bigint = (hashtextextended(?, 0) & 4294967295)', [$key])
                    ->where('objsubid', 1)
                    ->exists());
            }
            $this->assertDatabaseCount('calendar_resource_claims', 0);
        });

        $this->assertDatabaseCount('calendar_resource_claims', 0);
    }

    public function test_publication_is_non_reserving_and_material_patch_is_versioned_while_noop_is_not(): void
    {
        $fixture = $this->fixture();
        $created = $this->slots()->create(
            $fixture['actor']['session_id'],
            $this->slotPayload($fixture['instructor']['id']),
            (string) Str::uuid7(),
        );

        $this->assertSame('available', $created['status']);
        $this->assertSame(1, $created['version']);
        $this->assertSame(0, DB::table('calendar_resource_claims')->count());
        $this->assertSame(1, DB::table('availability_slot_lifecycle_events')
            ->where('availability_slot_id', $created['id'])
            ->where('event_type', 'created')
            ->count());

        $noop = $this->slots()->update(
            $fixture['actor']['session_id'],
            $created['id'],
            ['ends_at' => '2026-09-11T11:00:00+02:00'],
            (string) Str::uuid7(),
            '"v1"',
        );
        $this->assertSame(1, $noop['version']);
        $this->assertSame(1, DB::table('availability_slot_lifecycle_events')->where('availability_slot_id', $created['id'])->count());

        $updated = $this->slots()->update(
            $fixture['actor']['session_id'],
            $created['id'],
            ['ends_at' => '2026-09-11T11:30:00+02:00'],
            (string) Str::uuid7(),
            '"v1"',
        );
        $this->assertSame(2, $updated['version']);
        $this->assertSame(1, DB::table('availability_slot_lifecycle_events')
            ->where('availability_slot_id', $created['id'])
            ->where('event_type', 'updated')
            ->count());
        $this->assertSame(0, DB::table('calendar_resource_claims')->count());
    }

    public function test_booking_is_idempotent_versioned_and_creates_exact_claims_without_training_effect(): void
    {
        $fixture = $this->fixture();
        $slot = $this->slots()->create(
            $fixture['actor']['session_id'],
            $this->slotPayload($fixture['instructor']['id']),
            (string) Str::uuid7(),
        );

        $missing = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson("/api/v1/availability-slots/{$slot['id']}/book", ['student_id' => $fixture['student']['id']]);
        $missing->assertStatus(428)->assertJsonPath('error.code', 'PRECONDITION_REQUIRED');

        $key = (string) Str::uuid7();
        $booked = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeaders(['Idempotency-Key' => $key, 'If-Match' => '"v1"'])
            ->postJson("/api/v1/availability-slots/{$slot['id']}/book", ['student_id' => $fixture['student']['id']]);
        $booked->assertOk()
            ->assertHeader('ETag', '"v2"')
            ->assertJsonPath('status', 'booked')
            ->assertJsonPath('booked_student_id', $fixture['student']['id']);

        $replay = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeaders(['Idempotency-Key' => $key, 'If-Match' => '"v1"'])
            ->postJson("/api/v1/availability-slots/{$slot['id']}/book", ['student_id' => $fixture['student']['id']]);
        $replay->assertOk()->assertHeader('ETag', '"v2"');

        $this->assertSame(2, DB::table('calendar_resource_claims')
            ->where('claim_owner_kind', 'availability_slot_booking')
            ->where('claim_owner_id', $slot['id'])
            ->count());
        $this->assertSame(1, DB::table('availability_slot_lifecycle_events')
            ->where('availability_slot_id', $slot['id'])
            ->where('event_type', 'booked')
            ->count());
        $this->assertSame(0, DB::table('calendar_events')->count());
        $this->assertSame(0, DB::table('training_sessions')->count());
        $this->assertSame(0, DB::table('training_hour_ledger_entries')->count());
    }

    public function test_booking_conflict_rolls_back_slot_to_available_without_partial_claims(): void
    {
        $fixture = $this->fixture();
        app(CalendarEventService::class)->create(
            $fixture['actor']['session_id'],
            [
                'event_type' => 'general_event',
                'name' => 'Zajęty instruktor',
                'starts_at' => '2026-09-11T10:00:00+02:00',
                'ends_at' => '2026-09-11T11:00:00+02:00',
                'student_id' => null,
                'instructor_id' => $fixture['instructor']['id'],
                'vehicle_id' => null,
                'location_id' => null,
                'custom_meeting_place' => null,
            ],
            (string) Str::uuid7(),
        );
        $slot = $this->slots()->create(
            $fixture['actor']['session_id'],
            $this->slotPayload($fixture['instructor']['id']),
            (string) Str::uuid7(),
        );

        $exception = $this->captureDomainException(fn () => $this->slots()->book(
            $fixture['actor']['session_id'],
            $slot['id'],
            $fixture['student']['id'],
            (string) Str::uuid7(),
            '"v1"',
        ));
        $this->assertSame('CALENDAR_RESOURCE_CONFLICT', $exception->machineCode);

        $current = DB::table('availability_slots')->where('id', $slot['id'])->firstOrFail();
        $this->assertSame('available', $current->status);
        $this->assertSame(1, (int) $current->version);
        $this->assertNull($current->booked_student_id);
        $this->assertSame(0, DB::table('calendar_resource_claims')
            ->where('claim_owner_kind', 'availability_slot_booking')
            ->where('claim_owner_id', $slot['id'])
            ->count());
        $this->assertSame(1, DB::table('availability_slot_lifecycle_events')->where('availability_slot_id', $slot['id'])->count());
    }

    public function test_cancel_booked_slot_releases_claims_preserves_student_snapshot_and_cannot_rebook(): void
    {
        $fixture = $this->fixture();
        $slot = $this->slots()->create(
            $fixture['actor']['session_id'],
            $this->slotPayload($fixture['instructor']['id']),
            (string) Str::uuid7(),
        );
        $this->slots()->book(
            $fixture['actor']['session_id'],
            $slot['id'],
            $fixture['student']['id'],
            (string) Str::uuid7(),
            '"v1"',
        );

        $key = (string) Str::uuid7();
        $cancelled = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeaders(['Idempotency-Key' => $key, 'If-Match' => '"v2"'])
            ->postJson("/api/v1/availability-slots/{$slot['id']}/cancel", ['reason' => 'Zmiana planu']);
        $cancelled->assertOk()
            ->assertHeader('ETag', '"v3"')
            ->assertJsonPath('status', 'cancelled')
            ->assertJsonPath('booked_student_id', null);

        $replay = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeaders(['Idempotency-Key' => $key, 'If-Match' => '"v2"'])
            ->postJson("/api/v1/availability-slots/{$slot['id']}/cancel", ['reason' => 'Zmiana planu']);
        $replay->assertOk()->assertHeader('ETag', '"v3"');

        $history = DB::table('availability_slot_lifecycle_events')
            ->where('availability_slot_id', $slot['id'])
            ->where('event_type', 'cancelled')
            ->firstOrFail();
        $this->assertSame($fixture['student']['id'], $history->booking_student_id_snapshot);
        $this->assertSame('Zmiana planu', $history->reason);
        $this->assertSame(0, DB::table('calendar_resource_claims')
            ->where('claim_owner_kind', 'availability_slot_booking')
            ->where('claim_owner_id', $slot['id'])
            ->count());

        $freshBook = $this->captureDomainException(fn () => $this->slots()->book(
            $fixture['actor']['session_id'],
            $slot['id'],
            $fixture['student']['id'],
            (string) Str::uuid7(),
            '"v3"',
        ));
        $this->assertSame('RESOURCE_VERSION_CONFLICT', $freshBook->machineCode);
        $this->assertSame(3, DB::table('availability_slot_lifecycle_events')->where('availability_slot_id', $slot['id'])->count());
    }

    public function test_publish_own_scope_cannot_transfer_slot_or_inspect_another_instructors_state(): void
    {
        $fixture = $this->fixture();
        app(StaffService::class)->createPanelAccount(
            $fixture['actor']['session_id'],
            $fixture['instructor']['id'],
            (string) Str::uuid7(),
        );
        $link = DB::table('staff_membership_links')
            ->where('staff_profile_id', $fixture['instructor']['id'])
            ->whereNull('unlinked_at')
            ->firstOrFail();
        DB::table('organization_memberships')->where('id', $link->organization_membership_id)->update(['status' => 'active']);
        FoundationSchema::grant((string) $link->organization_membership_id, 'calendar.view', ['own']);
        FoundationSchema::grant((string) $link->organization_membership_id, 'calendar.publish_student_slots', ['own']);

        $ownSessionId = (string) Str::uuid7();
        $userId = (string) DB::table('organization_memberships')
            ->where('id', $link->organization_membership_id)
            ->value('user_id');
        DB::table('auth_sessions')->insert([
            'id' => $ownSessionId,
            'user_id' => $userId,
            'organization_membership_id' => $link->organization_membership_id,
            'token_or_framework_session_hash' => hash('sha256', $ownSessionId),
            'created_at' => now(),
        ]);

        $slot = $this->slots()->create(
            $ownSessionId,
            $this->slotPayload($fixture['instructor']['id']),
            (string) Str::uuid7(),
        );
        $other = app(StaffService::class)->create(
            $fixture['actor']['session_id'],
            [
                'email' => 'availability.other.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
                'first_name' => 'Ewa',
                'last_name' => 'Instruktor',
                'staff_type_codes' => ['Instructor'],
                'category_ids' => [],
                'location_ids' => [],
            ],
            (string) Str::uuid7(),
        );

        $denied = $this->captureDomainException(fn () => $this->slots()->update(
            $ownSessionId,
            $slot['id'],
            ['instructor_id' => $other['id']],
            (string) Str::uuid7(),
            '"v1"',
        ));
        $this->assertSame('RESOURCE_NOT_FOUND', $denied->machineCode);
        $this->assertSame($fixture['instructor']['id'], DB::table('availability_slots')->where('id', $slot['id'])->value('instructor_id'));

        $otherSlot = $this->slots()->create(
            $fixture['actor']['session_id'],
            $this->slotPayload($other['id']),
            (string) Str::uuid7(),
        );
        $this->withSession(['auth_session_id' => $ownSessionId])
            ->getJson('/api/v1/availability-slots')
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $slot['id']);

        foreach (['"v1"', '"v999"'] as $tag) {
            $this->withSession(['auth_session_id' => $ownSessionId])
                ->withHeader('If-Match', $tag)
                ->patchJson("/api/v1/availability-slots/{$otherSlot['id']}", ['ends_at' => '2026-09-11T12:00:00+02:00'])
                ->assertNotFound()->assertJsonPath('error.code', 'RESOURCE_NOT_FOUND');

            $this->withSession(['auth_session_id' => $ownSessionId])
                ->withHeaders(['If-Match' => $tag, 'Idempotency-Key' => (string) Str::uuid7()])
                ->postJson("/api/v1/availability-slots/{$otherSlot['id']}/cancel")
                ->assertNotFound()->assertJsonPath('error.code', 'RESOURCE_NOT_FOUND');
        }
        $this->assertSame(1, (int) DB::table('availability_slots')->where('id', $otherSlot['id'])->value('version'));
        $this->assertSame(1, DB::table('availability_slot_lifecycle_events')->where('availability_slot_id', $otherSlot['id'])->count());

        $this->slots()->cancel(
            $fixture['actor']['session_id'],
            $otherSlot['id'],
            'Test terminal state',
            (string) Str::uuid7(),
            '"v1"',
        );
        $this->withSession(['auth_session_id' => $ownSessionId])
            ->withHeader('If-Match', '"v2"')
            ->patchJson("/api/v1/availability-slots/{$otherSlot['id']}", ['ends_at' => '2026-09-11T12:00:00+02:00'])
            ->assertNotFound()->assertJsonPath('error.code', 'RESOURCE_NOT_FOUND');
        $this->withSession(['auth_session_id' => $ownSessionId])
            ->withHeaders(['If-Match' => '"v2"', 'Idempotency-Key' => (string) Str::uuid7()])
            ->postJson("/api/v1/availability-slots/{$otherSlot['id']}/cancel")
            ->assertNotFound()->assertJsonPath('error.code', 'RESOURCE_NOT_FOUND');
        $this->assertSame('cancelled', DB::table('availability_slots')->where('id', $otherSlot['id'])->value('status'));
        $this->assertSame(2, (int) DB::table('availability_slots')->where('id', $otherSlot['id'])->value('version'));
        $this->assertSame(2, DB::table('availability_slot_lifecycle_events')->where('availability_slot_id', $otherSlot['id'])->count());

        // The authorized target still enforces optimistic concurrency and permits a correct write.
        $this->withSession(['auth_session_id' => $ownSessionId])
            ->withHeader('If-Match', '"v999"')
            ->patchJson("/api/v1/availability-slots/{$slot['id']}", ['ends_at' => '2026-09-11T12:00:00+02:00'])
            ->assertStatus(409)->assertJsonPath('error.code', 'RESOURCE_VERSION_CONFLICT');
        $this->withSession(['auth_session_id' => $ownSessionId])
            ->withHeader('If-Match', '"v1"')
            ->patchJson("/api/v1/availability-slots/{$slot['id']}", ['ends_at' => '2026-09-11T12:00:00+02:00'])
            ->assertOk()->assertHeader('ETag', '"v2"');
    }

    public function test_student_availability_filter_excludes_slots_with_current_student_or_resource_claims(): void
    {
        $fixture = $this->fixture();
        $sessionId = $fixture['actor']['session_id'];
        $organizationId = $fixture['actor']['organization_id'];
        $otherStudent = app(StudentService::class)->create(
            $sessionId,
            ['first_name' => 'Piotr', 'last_name' => 'Wolny', 'pesel' => '99010112345', 'no_pesel' => false],
            (string) Str::uuid7(),
        );
        $otherInstructor = app(StaffService::class)->create(
            $sessionId,
            [
                'email' => 'availability.other.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
                'first_name' => 'Adam',
                'last_name' => 'Drugi',
                'staff_type_codes' => ['Instructor'],
                'category_ids' => [],
                'location_ids' => [],
            ],
            (string) Str::uuid7(),
        );

        $studentConflictSlot = $this->slots()->create($sessionId, [
            ...$this->slotPayload($otherInstructor['id']),
            'starts_at' => '2026-09-11T10:00:00+02:00',
            'ends_at' => '2026-09-11T11:00:00+02:00',
        ], (string) Str::uuid7());

        app(TrainingSessionService::class)->create($sessionId, $fixture['course']['id'], [
            'session_type' => 'practical',
            'starts_at' => '2026-09-11T10:00:00+02:00',
            'ends_at' => '2026-09-11T11:00:00+02:00',
            'instructor_id' => $fixture['instructor']['id'],
        ], (string) Str::uuid7());

        $studentFiltered = $this->withSession(['auth_session_id' => $sessionId])
            ->getJson('/api/v1/availability-slots?from=2026-09-11T00:00:00%2B02:00&to=2026-09-12T00:00:00%2B02:00&student_id='.$fixture['student']['id']);
        $studentFiltered->assertOk()->assertJsonCount(0);

        $otherStudentFiltered = $this->withSession(['auth_session_id' => $sessionId])
            ->getJson('/api/v1/availability-slots?from=2026-09-11T00:00:00%2B02:00&to=2026-09-12T00:00:00%2B02:00&student_id='.$otherStudent['id']);
        $otherStudentFiltered->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.id', $studentConflictSlot['id']);

        $instructorConflictSlot = $this->slots()->create($sessionId, [
            ...$this->slotPayload($fixture['instructor']['id']),
            'starts_at' => '2026-09-11T10:00:00+02:00',
            'ends_at' => '2026-09-11T11:00:00+02:00',
        ], (string) Str::uuid7());
        $otherStudentFiltered = $this->withSession(['auth_session_id' => $sessionId])
            ->getJson('/api/v1/availability-slots?from=2026-09-11T00:00:00%2B02:00&to=2026-09-12T00:00:00%2B02:00&student_id='.$otherStudent['id']);
        $otherStudentFiltered->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.id', $studentConflictSlot['id']);

        $vehicle = app(VehicleService::class)->create($sessionId, [
            'registration_number' => 'AVAIL123',
            'make' => 'Test',
            'model' => 'Yaris',
            'category_ids' => [],
        ], (string) Str::uuid7());
        $otherCourse = app(CourseEnrollmentService::class)->create($sessionId, $otherStudent['id'], [
            'training_type' => 'basic',
            'driving_category_code' => 'B',
            'pkk_number' => 'PKK-'.str_replace('-', '', (string) Str::uuid7()),
            'started_at' => '2026-09-11T08:00:00+02:00',
            'declared_theory_minutes' => 0,
            'declared_practical_minutes' => 0,
            'recognized_external_theory_minutes' => 0,
            'recognized_external_practical_minutes' => 0,
            'lead_instructor_id' => $fixture['instructor']['id'],
            'location_id' => null,
        ], (string) Str::uuid7());
        app(TrainingSessionService::class)->create($sessionId, $otherCourse['id'], [
            'session_type' => 'practical',
            'starts_at' => '2026-09-11T12:00:00+02:00',
            'ends_at' => '2026-09-11T13:00:00+02:00',
            'instructor_id' => $fixture['instructor']['id'],
            'vehicle_id' => $vehicle['id'],
        ], (string) Str::uuid7());
        $vehicleConflictSlot = $this->slots()->create($sessionId, [
            ...$this->slotPayload($otherInstructor['id']),
            'vehicle_id' => $vehicle['id'],
            'starts_at' => '2026-09-11T12:00:00+02:00',
            'ends_at' => '2026-09-11T13:00:00+02:00',
        ], (string) Str::uuid7());
        $fixtureStudentFiltered = $this->withSession(['auth_session_id' => $sessionId])
            ->getJson('/api/v1/availability-slots?from=2026-09-11T00:00:00%2B02:00&to=2026-09-12T00:00:00%2B02:00&student_id='.$fixture['student']['id']);
        $fixtureStudentFiltered->assertOk()->assertJsonCount(0);
        $this->assertDatabaseHas('availability_slots', ['id' => $vehicleConflictSlot['id']]);

        $foreign = FoundationSchema::actor();
        FoundationSchema::grant($foreign['membership_id'], 'students.create', ['organization']);
        $foreignStudent = app(StudentService::class)->create(
            $foreign['session_id'],
            ['first_name' => 'Obcy', 'last_name' => 'Kursant', 'pesel' => '88010112345', 'no_pesel' => false],
            (string) Str::uuid7(),
        );
        $this->withSession(['auth_session_id' => $sessionId])
            ->getJson('/api/v1/availability-slots?student_id='.$foreignStudent['id'])
            ->assertNotFound();

        $this->assertSame($organizationId, DB::table('availability_slots')->where('id', $studentConflictSlot['id'])->value('organization_id'));
    }

    public function test_learner_publication_preflight_requires_category_and_does_not_mutate_slot(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-10T10:00:00+02:00'));
        try {
            $fixture = $this->fixture();
            $sessionId = $fixture['actor']['session_id'];
            $categoryId = (string) DB::table('driving_categories')->where('code', 'B')->value('id');
            $slot = $this->slots()->create($sessionId, $this->slotPayload($fixture['instructor']['id']), (string) Str::uuid7());
            $preflight = app(LearnerSlotPublicationPreflight::class);
            $exception = $this->captureDomainException(fn () => $preflight->preview($sessionId, $slot['id'], $categoryId, 1));
            $this->assertSame(422, $exception->httpStatus);

            app(StaffService::class)->update($sessionId, $fixture['instructor']['id'], ['category_ids' => [$categoryId]], (string) Str::uuid7());
            $auditCount = DB::table('audit_logs')->count();
            $this->assertSame([
                'slot_id' => $slot['id'],
                'slot_version' => 1,
                'driving_category_id' => $categoryId,
                'starts_at' => '2026-09-11T10:00:00+02:00',
                'ends_at' => '2026-09-11T11:00:00+02:00',
            ], $preflight->preview($sessionId, $slot['id'], $categoryId, 1));
            $this->assertSame($auditCount, DB::table('audit_logs')->count());
            $this->assertSame(1, DB::table('availability_slot_lifecycle_events')->where('availability_slot_id', $slot['id'])->count());
            $this->assertSame(0, DB::table('calendar_resource_claims')->count());

            $this->slots()->update($sessionId, $slot['id'], ['ends_at' => '2026-09-11T11:30:00+02:00'], (string) Str::uuid7(), '"v1"');
            $stale = $this->captureDomainException(fn () => $preflight->preview($sessionId, $slot['id'], $categoryId, 1));
            $this->assertSame(409, $stale->httpStatus);
            $this->assertSame(2, $preflight->preview($sessionId, $slot['id'], $categoryId, 2)['slot_version']);

            $this->slots()->book($sessionId, $slot['id'], $fixture['student']['id'], (string) Str::uuid7(), '"v2"');
            $booked = $this->captureDomainException(fn () => $preflight->preview($sessionId, $slot['id'], $categoryId, 3));
            $this->assertSame(409, $booked->httpStatus);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_learner_publication_preflight_checks_vehicle_category_and_calendar_claims(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-10T10:00:00+02:00'));
        try {
            $fixture = $this->fixture();
            $sessionId = $fixture['actor']['session_id'];
            $instructorId = $fixture['instructor']['id'];
            $categoryId = (string) DB::table('driving_categories')->where('code', 'B')->value('id');
            app(StaffService::class)->update($sessionId, $instructorId, ['category_ids' => [$categoryId]], (string) Str::uuid7());
            $vehicle = app(VehicleService::class)->create($sessionId, [
                'registration_number' => 'TEST123',
                'make' => 'Test',
                'model' => 'Test',
                'category_ids' => [],
            ], (string) Str::uuid7());
            $slot = $this->slots()->create($sessionId, [
                ...$this->slotPayload($instructorId),
                'vehicle_id' => $vehicle['id'],
            ], (string) Str::uuid7());
            $preflight = app(LearnerSlotPublicationPreflight::class);
            $invalid = $this->captureDomainException(fn () => $preflight->preview($sessionId, $slot['id'], $categoryId, 1));
            $this->assertSame(422, $invalid->httpStatus);
            app(VehicleService::class)->update($sessionId, $vehicle['id'], ['category_ids' => [$categoryId]], (string) Str::uuid7());
            $this->assertSame($slot['id'], $preflight->preview($sessionId, $slot['id'], $categoryId, 1)['slot_id']);

            app(CalendarEventService::class)->create($sessionId, [
                'event_type' => 'general_event',
                'name' => 'Adjacent event',
                'starts_at' => '2026-09-11T09:00:00+02:00',
                'ends_at' => '2026-09-11T10:00:00+02:00',
                'instructor_id' => $instructorId,
            ], (string) Str::uuid7());
            $this->assertSame($slot['id'], $preflight->preview($sessionId, $slot['id'], $categoryId, 1)['slot_id']);
            app(CalendarEventService::class)->create($sessionId, [
                'event_type' => 'general_event',
                'name' => 'Occupied vehicle',
                'starts_at' => '2026-09-11T10:30:00+02:00',
                'ends_at' => '2026-09-11T11:30:00+02:00',
                'vehicle_id' => $vehicle['id'],
            ], (string) Str::uuid7());
            $busy = $this->captureDomainException(fn () => $preflight->preview($sessionId, $slot['id'], $categoryId, 1));
            $this->assertSame('CALENDAR_RESOURCE_CONFLICT', $busy->machineCode);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_learner_publication_preflight_denies_unscoped_staff_before_state_or_version(): void
    {
        $fixture = $this->fixture();
        $sessionId = $fixture['actor']['session_id'];
        $slot = $this->slots()->create($sessionId, $this->slotPayload($fixture['instructor']['id']), (string) Str::uuid7());
        $categoryId = (string) DB::table('driving_categories')->where('code', 'B')->value('id');
        $foreign = FoundationSchema::actor();
        FoundationSchema::grant($foreign['membership_id'], 'calendar.publish_student_slots', ['organization']);
        $preflight = app(LearnerSlotPublicationPreflight::class);
        $hidden = $this->captureDomainException(fn () => $preflight->preview($foreign['session_id'], $slot['id'], $categoryId, 999));
        $this->assertSame(404, $hidden->httpStatus);

        DB::table('membership_permission_scopes')
            ->where('membership_id', $fixture['actor']['membership_id'])
            ->where('permission_code', 'calendar.publish_student_slots')->delete();
        DB::table('membership_permissions')
            ->where('membership_id', $fixture['actor']['membership_id'])
            ->where('permission_code', 'calendar.publish_student_slots')->delete();
        $denied = $this->captureDomainException(fn () => $preflight->preview($sessionId, $slot['id'], $categoryId, 999));
        $this->assertSame(404, $denied->httpStatus);
    }

    public function test_availability_search_applies_date_range_and_multiple_resource_filters_together(): void
    {
        $fixture = $this->fixture();
        $sessionId = $fixture['actor']['session_id'];
        $vehicle = app(VehicleService::class)->create($sessionId, [
            'registration_number' => 'FIND123',
            'make' => 'Toyota',
            'model' => 'Yaris',
            'category_ids' => [],
        ], (string) Str::uuid7());
        $otherInstructor = app(StaffService::class)->create($sessionId, [
            'email' => 'availability.find.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
            'first_name' => 'Marek',
            'last_name' => 'Drugi',
            'staff_type_codes' => ['Instructor'],
            'category_ids' => [],
            'location_ids' => [],
        ], (string) Str::uuid7());

        $matching = $this->slots()->create($sessionId, [
            ...$this->slotPayload($fixture['instructor']['id']),
            'vehicle_id' => $vehicle['id'],
            'starts_at' => '2026-09-15T10:00:00+02:00',
            'ends_at' => '2026-09-15T11:00:00+02:00',
        ], (string) Str::uuid7());
        $this->slots()->create($sessionId, [
            ...$this->slotPayload($otherInstructor['id']),
            'vehicle_id' => $vehicle['id'],
            'starts_at' => '2026-09-15T12:00:00+02:00',
            'ends_at' => '2026-09-15T13:00:00+02:00',
        ], (string) Str::uuid7());
        $this->slots()->create($sessionId, [
            ...$this->slotPayload($fixture['instructor']['id']),
            'vehicle_id' => $vehicle['id'],
            'starts_at' => '2026-09-16T10:00:00+02:00',
            'ends_at' => '2026-09-16T11:00:00+02:00',
        ], (string) Str::uuid7());

        $response = $this->withSession(['auth_session_id' => $sessionId])
            ->getJson('/api/v1/availability-slots?from=2026-09-15T00:00:00%2B02:00&to=2026-09-16T00:00:00%2B02:00&staff_id='.$fixture['instructor']['id'].'&vehicle_id='.$vehicle['id']);

        $response->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $matching['id']);
    }

    public function test_availability_search_rejects_reversed_or_overlong_date_ranges(): void
    {
        $fixture = $this->fixture();
        $sessionId = $fixture['actor']['session_id'];

        $this->withSession(['auth_session_id' => $sessionId])
            ->getJson('/api/v1/availability-slots?from=2026-09-16T00:00:00%2B02:00&to=2026-09-15T00:00:00%2B02:00')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['to']);

        $this->withSession(['auth_session_id' => $sessionId])
            ->getJson('/api/v1/availability-slots?from=2026-09-01T00:00:00%2B02:00&to=2026-12-01T00:00:00%2B01:00')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['to']);
    }

    private function slots(): AvailabilitySlotService
    {
        return app(AvailabilitySlotService::class);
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
            'calendar.view', 'calendar.manage.organization', 'calendar.publish_student_slots', 'calendar.book_for_student',
            'students.view', 'students.create', 'courses.view', 'courses.create', 'training_sessions.create',
        ] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }

        $instructor = app(StaffService::class)->create(
            $actor['session_id'],
            [
                'email' => 'availability.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
                'first_name' => 'Jan',
                'last_name' => 'Instruktor',
                'staff_type_codes' => ['Instructor'],
                'category_ids' => [],
                'location_ids' => [],
            ],
            (string) Str::uuid7(),
        );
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

    /** @return array<string,mixed> */
    private function slotPayload(string $instructorId): array
    {
        return [
            'instructor_id' => $instructorId,
            'vehicle_id' => null,
            'location_id' => null,
            'starts_at' => '2026-09-11T10:00:00+02:00',
            'ends_at' => '2026-09-11T11:00:00+02:00',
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

    public function test_availability_and_instructor_absence_resolve_wall_times_in_organization_timezone(): void
    {
        $fixture = $this->fixture();
        $organizationId = $fixture['actor']['organization_id'];
        DB::table('organizations')->where('id', $organizationId)->update(['timezone' => 'America/Los_Angeles']);
        $absence = app(InstructorAbsenceService::class)->replace($fixture['actor']['session_id'], $fixture['instructor']['id'], [[
            'starts_at' => '2026-09-11T09:00',
            'ends_at' => '2026-09-11T10:00',
        ]], (string) Str::uuid7());
        $this->assertSame('2026-09-11T16:00:00+00:00', CarbonImmutable::parse($absence['intervals'][0]['starts_at'])->utc()->toIso8601String());

        $slot = $this->slots()->create($fixture['actor']['session_id'], [
            'instructor_id' => $fixture['instructor']['id'],
            'starts_at' => '2026-09-11T10:00',
            'ends_at' => '2026-09-11T11:00',
        ], (string) Str::uuid7());
        $this->assertSame('2026-09-11T17:00:00+00:00', CarbonImmutable::parse($slot['starts_at'])->utc()->toIso8601String());

        $conflict = $this->captureDomainException(fn () => app(InstructorAbsenceService::class)->replace(
            $fixture['actor']['session_id'],
            $fixture['instructor']['id'],
            [['starts_at' => '2026-09-11T10:30', 'ends_at' => '2026-09-11T11:30']],
            (string) Str::uuid7(),
        ));
        $this->assertSame('VALIDATION_FAILED', $conflict->machineCode);
    }
}
