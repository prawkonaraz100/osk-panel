<?php

namespace Tests\Feature;

use App\Modules\CalendarTraining\AvailabilitySlotService;
use App\Modules\CalendarTraining\CalendarWaitlistOfferExpiryService;
use App\Modules\CalendarTraining\CalendarWaitlistRetentionService;
use App\Modules\CalendarTraining\TrainingSessionService;
use App\Modules\ResourcesCore\StaffService;
use App\Modules\StudentsCourses\CourseEnrollmentService;
use App\Modules\StudentsCourses\StudentService;
use App\Support\Privacy\RetentionExecutor;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Debug\ExceptionHandler as ExceptionHandlerContract;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class CalendarInternalWaitlistTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-09-10T08:00:00+02:00');
        FoundationSchema::reset();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_cancelled_future_lesson_projects_matching_waitlist_candidates_without_creating_a_booking(): void
    {
        $fixture = $this->fixture();
        $service = app(TrainingSessionService::class);
        $session = $service->create(
            $fixture['actor']['session_id'],
            $fixture['course']['id'],
            [
                'session_type' => 'practical',
                'starts_at' => '2026-09-11T10:00:00+02:00',
                'ends_at' => '2026-09-11T11:00:00+02:00',
                'instructor_id' => $fixture['instructor']['id'],
                'vehicle_id' => null,
                'location_id' => null,
            ],
            (string) Str::uuid7(),
        );
        $service->cancel(
            $fixture['actor']['session_id'],
            $session['id'],
            'Kursant odwołał jazdę',
            (string) Str::uuid7(),
        );

        $path = '/api/v1/calendar/waitlist/cancelled-lessons/'.$session['id'].'/candidates';
        $this->office($fixture['actor']['session_id'])
            ->getJson($path)
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.booking_created', false);

        $entry = $this->office($fixture['actor']['session_id'])
            ->postJson('/api/v1/calendar/waitlist', $this->withConsent([
                'student_id' => $fixture['student']['id'],
                'preferred_from' => '2026-09-11T09:00:00+02:00',
                'preferred_until' => '2026-09-11T12:00:00+02:00',
            ]))->assertCreated();

        $this->office($fixture['actor']['session_id'])
            ->getJson($path)
            ->assertOk()
            ->assertJsonPath('cancelled_lesson.id', $session['id'])
            ->assertJsonPath('data.0.waitlist_entry_id', $entry->json('id'))
            ->assertJsonPath('data.0.student_id', $fixture['student']['id'])
            ->assertJsonPath('data.0.course_enrollment_id', $fixture['course']['id'])
            ->assertJsonPath('meta.booking_created', false);

        $this->assertDatabaseHas('training_sessions', ['id' => $session['id'], 'status' => 'cancelled']);
        $this->assertSame(1, DB::table('training_sessions')->where('organization_id', $fixture['actor']['organization_id'])->count());
        $this->assertDatabaseHas('calendar_waitlist_entries', ['id' => $entry->json('id'), 'status' => 'waiting']);
    }

    public function test_waitlist_category_validity_uses_the_organizations_local_slot_date(): void
    {
        $fixture = $this->fixture();
        DB::table('organizations')->where('id', $fixture['actor']['organization_id'])->update([
            'timezone' => 'America/Los_Angeles',
        ]);
        DB::table('driving_categories')->where('code', 'B')->update([
            'valid_from' => '2026-09-11',
        ]);
        $slot = app(AvailabilitySlotService::class)->create(
            $fixture['actor']['session_id'],
            [
                'instructor_id' => $fixture['instructor']['id'],
                'vehicle_id' => null,
                'location_id' => null,
                'starts_at' => '2026-09-11T00:30:00Z',
                'ends_at' => '2026-09-11T01:30:00Z',
            ],
            (string) Str::uuid7(),
        );
        $entry = $this->office($fixture['actor']['session_id'])
            ->postJson('/api/v1/calendar/waitlist', $this->withConsent(['student_id' => $fixture['student']['id']]))
            ->assertCreated();

        $this->office($fixture['actor']['session_id'])
            ->getJson('/api/v1/calendar/waitlist/'.$entry->json('id').'/suggestions')
            ->assertOk()
            ->assertJsonCount(0, 'data');
        $this->assertDatabaseHas('availability_slots', ['id' => $slot['id'], 'status' => 'available']);
    }

    public function test_office_waitlist_offer_does_not_book_until_explicit_acceptance(): void
    {
        $fixture = $this->fixture();
        $slot = app(AvailabilitySlotService::class)->create(
            $fixture['actor']['session_id'],
            [
                'instructor_id' => $fixture['instructor']['id'],
                'vehicle_id' => null,
                'location_id' => null,
                'starts_at' => '2026-09-11T10:00:00+02:00',
                'ends_at' => '2026-09-11T11:00:00+02:00',
            ],
            (string) Str::uuid7(),
        );

        $created = $this->office($fixture['actor']['session_id'])
            ->postJson('/api/v1/calendar/waitlist', $this->withConsent([
                'student_id' => $fixture['student']['id'],
                'preferred_from' => '2026-09-11T09:00:00+02:00',
                'preferred_until' => '2026-09-11T12:00:00+02:00',
                'note' => 'Poranny termin',
            ]));
        $created->assertCreated()->assertJsonPath('status', 'waiting');
        $entryId = (string) $created->json('id');

        $this->office($fixture['actor']['session_id'])
            ->putJson("/api/v1/calendar/waitlist/{$entryId}", ['note' => 'Zmieniona notatka'])
            ->assertOk();
        $this->assertDatabaseHas('calendar_waitlist_events', [
            'waitlist_entry_id' => $entryId,
            'event_type' => 'updated',
        ]);

        $suggestions = $this->office($fixture['actor']['session_id'])
            ->getJson("/api/v1/calendar/waitlist/{$entryId}/suggestions");
        $suggestions->assertOk()->assertJsonPath('data.0.id', $slot['id']);

        $offered = $this->office($fixture['actor']['session_id'])
            ->postJson("/api/v1/calendar/waitlist/{$entryId}/offer", ['slot_id' => $slot['id']]);
        $offered->assertOk()
            ->assertJsonPath('booking_created', false)
            ->assertJsonPath('entry.status', 'offered');

        $this->assertDatabaseHas('availability_slots', [
            'id' => $slot['id'],
            'status' => 'available',
            'booked_student_id' => null,
            'version' => 1,
        ]);

        $accepted = $this->office($fixture['actor']['session_id'])
            ->withHeaders(['Idempotency-Key' => (string) Str::uuid7()])
            ->postJson("/api/v1/calendar/waitlist/{$entryId}/accept");
        $accepted->assertCreated()
            ->assertJsonPath('entry.status', 'accepted')
            ->assertJsonPath('booking.status', 'booked')
            ->assertJsonPath('booking.booked_student_id', $fixture['student']['id']);

        $this->assertDatabaseHas('availability_slots', [
            'id' => $slot['id'],
            'status' => 'booked',
            'booked_student_id' => $fixture['student']['id'],
            'version' => 2,
        ]);
        $this->assertDatabaseHas('calendar_waitlist_events', [
            'waitlist_entry_id' => $entryId,
            'event_type' => 'accepted',
        ]);
    }

    public function test_offers_are_serialized_in_fifo_order_until_earlier_entry_is_closed(): void
    {
        $fixture = $this->fixture();
        $secondStudent = app(StudentService::class)->create(
            $fixture['actor']['session_id'],
            ['first_name' => 'Piotr', 'last_name' => 'Nowak', 'pesel' => '03070812344', 'no_pesel' => false],
            (string) Str::uuid7(),
        );
        app(CourseEnrollmentService::class)->create(
            $fixture['actor']['session_id'],
            $secondStudent['id'],
            [
                'training_type' => 'basic',
                'driving_category_code' => 'B',
                'pkk_number' => 'WAITLIST-'.str_replace('-', '', (string) Str::uuid7()),
                'started_at' => '2026-09-10T08:00:00+02:00',
                'declared_theory_minutes' => 0,
                'declared_practical_minutes' => 0,
                'recognized_external_theory_minutes' => 0,
                'recognized_external_practical_minutes' => 0,
                'lead_instructor_id' => $fixture['instructor']['id'],
                'location_id' => null,
            ],
            (string) Str::uuid7(),
        );
        $slot = app(AvailabilitySlotService::class)->create(
            $fixture['actor']['session_id'],
            [
                'instructor_id' => $fixture['instructor']['id'],
                'vehicle_id' => null,
                'location_id' => null,
                'starts_at' => '2026-09-11T10:00:00+02:00',
                'ends_at' => '2026-09-11T11:00:00+02:00',
            ],
            (string) Str::uuid7(),
        );

        $first = $this->office($fixture['actor']['session_id'])
            ->postJson('/api/v1/calendar/waitlist', $this->withConsent(['student_id' => $fixture['student']['id']]))
            ->assertCreated()->json();
        $second = $this->office($fixture['actor']['session_id'])
            ->postJson('/api/v1/calendar/waitlist', $this->withConsent(['student_id' => $secondStudent['id']]))
            ->assertCreated()->json();

        $this->office($fixture['actor']['session_id'])
            ->postJson("/api/v1/calendar/waitlist/{$second['id']}/offer", ['slot_id' => $slot['id']])
            ->assertStatus(409);

        $this->office($fixture['actor']['session_id'])
            ->postJson("/api/v1/calendar/waitlist/{$first['id']}/offer", ['slot_id' => $slot['id']])
            ->assertOk()
            ->assertJsonPath('booking_created', false);

        $this->office($fixture['actor']['session_id'])
            ->postJson("/api/v1/calendar/waitlist/{$second['id']}/offer", ['slot_id' => $slot['id']])
            ->assertStatus(409);

        $this->office($fixture['actor']['session_id'])
            ->postJson("/api/v1/calendar/waitlist/{$first['id']}/close")
            ->assertOk();

        $this->office($fixture['actor']['session_id'])
            ->postJson("/api/v1/calendar/waitlist/{$second['id']}/offer", ['slot_id' => $slot['id']])
            ->assertOk()
            ->assertJsonPath('booking_created', false);

        $this->assertDatabaseHas('availability_slots', [
            'id' => $slot['id'],
            'status' => 'available',
            'booked_student_id' => null,
        ]);
    }

    public function test_update_revalidates_preference_window_using_persisted_other_boundary(): void
    {
        $fixture = $this->fixture();
        $entry = $this->office($fixture['actor']['session_id'])
            ->postJson('/api/v1/calendar/waitlist', $this->withConsent([
                'student_id' => $fixture['student']['id'],
                'preferred_from' => '2026-09-11T09:00:00+02:00',
                'preferred_until' => '2026-09-11T12:00:00+02:00',
            ]))
            ->assertCreated()
            ->json();

        $this->office($fixture['actor']['session_id'])
            ->putJson("/api/v1/calendar/waitlist/{$entry['id']}", [
                'preferred_from' => '2026-09-11T13:00:00+02:00',
            ])
            ->assertUnprocessable();

        $this->assertDatabaseHas('calendar_waitlist_entries', [
            'id' => $entry['id'],
            'preferred_from' => '2026-09-11T07:00:00.000000Z',
            'preferred_until' => '2026-09-11T10:00:00.000000Z',
            'status' => 'waiting',
        ]);
    }

    public function test_waitlist_suggestions_reject_instructor_category_mismatch(): void
    {
        $fixture = $this->fixture();
        $otherInstructor = app(StaffService::class)->create(
            $fixture['actor']['session_id'],
            [
                'email' => 'waitlist.other.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
                'first_name' => 'Piotr',
                'last_name' => 'Instruktor',
                'staff_type_codes' => ['Instructor'],
                'category_ids' => [(string) DB::table('driving_categories')->where('code', 'C')->value('id')],
                'location_ids' => [],
            ],
            (string) Str::uuid7(),
        );
        $slot = app(AvailabilitySlotService::class)->create(
            $fixture['actor']['session_id'],
            [
                'instructor_id' => $otherInstructor['id'],
                'vehicle_id' => null,
                'location_id' => null,
                'starts_at' => '2026-09-11T10:00:00+02:00',
                'ends_at' => '2026-09-11T11:00:00+02:00',
            ],
            (string) Str::uuid7(),
        );
        $entry = $this->office($fixture['actor']['session_id'])
            ->postJson('/api/v1/calendar/waitlist', $this->withConsent(['student_id' => $fixture['student']['id']]))
            ->assertCreated()
            ->json();

        $this->office($fixture['actor']['session_id'])
            ->getJson("/api/v1/calendar/waitlist/{$entry['id']}/suggestions")
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->office($fixture['actor']['session_id'])
            ->postJson("/api/v1/calendar/waitlist/{$entry['id']}/offer", ['slot_id' => $slot['id']])
            ->assertStatus(409);
    }

    public function test_waitlist_entries_are_isolated_between_organizations(): void
    {
        $fixture = $this->fixture();
        $entry = $this->office($fixture['actor']['session_id'])
            ->postJson('/api/v1/calendar/waitlist', $this->withConsent(['student_id' => $fixture['student']['id']]))
            ->assertCreated()
            ->json();

        $foreign = FoundationSchema::actor();
        FoundationSchema::grant($foreign['membership_id'], 'calendar.manage.organization', ['organization']);
        FoundationSchema::grant($foreign['membership_id'], 'students.view', ['organization']);

        $this->office($foreign['session_id'])
            ->getJson('/api/v1/calendar/waitlist')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->office($foreign['session_id'])
            ->putJson("/api/v1/calendar/waitlist/{$entry['id']}", ['note' => 'foreign mutation'])
            ->assertNotFound();

        $this->office($foreign['session_id'])
            ->postJson("/api/v1/calendar/waitlist/{$entry['id']}/offer", ['slot_id' => (string) Str::uuid7()])
            ->assertNotFound();

        $this->assertDatabaseHas('calendar_waitlist_entries', [
            'id' => $entry['id'],
            'organization_id' => $fixture['actor']['organization_id'],
            'status' => 'waiting',
            'note' => null,
        ]);
        $this->assertDatabaseMissing('calendar_waitlist_events', [
            'waitlist_entry_id' => $entry['id'],
            'event_type' => 'updated',
        ]);
    }

    public function test_waitlist_creation_requires_candidate_consent_evidence_before_any_entry_is_written(): void
    {
        $fixture = $this->fixture();

        $this->office($fixture['actor']['session_id'])
            ->postJson('/api/v1/calendar/waitlist', ['student_id' => $fixture['student']['id']])
            ->assertUnprocessable();

        $this->assertSame(0, DB::table('calendar_waitlist_entries')
            ->where('organization_id', $fixture['actor']['organization_id'])->count());
    }

    public function test_waitlist_offer_uses_configured_120_minute_ttl_and_expiry_restores_fifo_position(): void
    {
        $fixture = $this->fixture();
        $slot = app(AvailabilitySlotService::class)->create(
            $fixture['actor']['session_id'],
            ['instructor_id' => $fixture['instructor']['id'], 'vehicle_id' => null, 'location_id' => null,
                'starts_at' => '2026-09-11T10:00:00+02:00', 'ends_at' => '2026-09-11T11:00:00+02:00'],
            (string) Str::uuid7(),
        );
        $entry = $this->office($fixture['actor']['session_id'])
            ->postJson('/api/v1/calendar/waitlist', $this->withConsent(['student_id' => $fixture['student']['id']]))
            ->assertCreated()->json();

        $this->office($fixture['actor']['session_id'])->putJson('/api/v1/calendar/waitlist/settings', ['offer_ttl_minutes' => 120])
            ->assertOk()->assertJsonPath('offer_ttl_minutes', 120);
        $offered = $this->office($fixture['actor']['session_id'])
            ->postJson('/api/v1/calendar/waitlist/'.$entry['id'].'/offer', ['slot_id' => $slot['id']])
            ->assertOk()->json();
        $this->assertTrue(Carbon::parse($offered['expires_at'])->equalTo(now()->addMinutes(120)));

        DB::table('calendar_waitlist_entries')->where('id', $entry['id'])->update(['offer_expires_at' => now()->subSecond()]);
        $this->office($fixture['actor']['session_id'])->getJson('/api/v1/calendar/waitlist')
            ->assertOk()->assertJsonPath('data.0.status', 'waiting')->assertJsonPath('data.0.position', 1);
        $this->assertDatabaseHas('calendar_waitlist_events', [
            'waitlist_entry_id' => $entry['id'], 'event_type' => 'expired',
        ]);
    }

    public function test_office_can_manually_reprioritize_waiting_entries_with_reason_in_append_only_audit(): void
    {
        $fixture = $this->fixture();
        $secondStudent = app(StudentService::class)->create(
            $fixture['actor']['session_id'],
            ['first_name' => 'Anna', 'last_name' => 'Kowalska', 'pesel' => '03070812344', 'no_pesel' => false],
            (string) Str::uuid7(),
        );
        app(CourseEnrollmentService::class)->create(
            $fixture['actor']['session_id'],
            $secondStudent['id'],
            [
                'training_type' => 'basic',
                'driving_category_code' => 'B',
                'pkk_number' => 'WAITLIST-'.str_replace('-', '', (string) Str::uuid7()),
                'started_at' => '2026-09-10T08:00:00+02:00',
                'declared_theory_minutes' => 0,
                'declared_practical_minutes' => 0,
                'recognized_external_theory_minutes' => 0,
                'recognized_external_practical_minutes' => 0,
                'lead_instructor_id' => $fixture['instructor']['id'],
                'location_id' => null,
            ],
            (string) Str::uuid7(),
        );

        $first = $this->office($fixture['actor']['session_id'])
            ->postJson('/api/v1/calendar/waitlist', $this->withConsent(['student_id' => $fixture['student']['id']]))
            ->assertCreated()->json();
        $second = $this->office($fixture['actor']['session_id'])
            ->postJson('/api/v1/calendar/waitlist', $this->withConsent(['student_id' => $secondStudent['id']]))
            ->assertCreated()->json();

        $this->office($fixture['actor']['session_id'])
            ->postJson('/api/v1/calendar/waitlist/'.$second['id'].'/priority', [
                'position' => 1,
                'reason' => 'Kursant ma pilny termin egzaminu.',
            ])
            ->assertOk()
            ->assertJsonPath('id', $second['id'])
            ->assertJsonPath('position', 1)
            ->assertJsonPath('changed', true);

        $this->office($fixture['actor']['session_id'])
            ->getJson('/api/v1/calendar/waitlist')
            ->assertOk()
            ->assertJsonPath('data.0.id', $second['id'])
            ->assertJsonPath('data.1.id', $first['id']);

        $events = DB::table('calendar_waitlist_events')
            ->where('waitlist_entry_id', $second['id'])
            ->where('event_type', 'updated')
            ->orderByDesc('occurred_at')
            ->get();
        $event = $events->first();
        $this->assertNotNull($event);
        $after = json_decode((string) $event->after_state, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(2, $after['priority_change']['from']);
        $this->assertSame(1, $after['priority_change']['to']);
        $this->assertSame('Kursant ma pilny termin egzaminu.', $after['priority_change']['reason']);
        $this->assertSame($fixture['actor']['membership_id'], $event->actor_membership_id);
    }

    public function test_waitlist_routes_are_default_deny_without_calendar_management_grant(): void
    {
        $actor = FoundationSchema::actor();

        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/calendar/waitlist')
            ->assertForbidden();
    }

    public function test_waitlist_legal_hold_requires_both_scoped_grants_and_cannot_cross_tenant(): void
    {
        $fixture = $this->fixture();
        $entry = $this->office($fixture['actor']['session_id'])
            ->postJson('/api/v1/calendar/waitlist', $this->withConsent([
                'student_id' => $fixture['student']['id'],
                'note' => 'Dane objęte kontrolą retencji',
            ]))->assertCreated()->json();

        foreach (['calendar.manage.organization', 'students.view'] as $permission) {
            DB::table('membership_permissions')
                ->where('membership_id', $fixture['actor']['membership_id'])
                ->where('permission_code', $permission)
                ->update(['granted' => false]);

            $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
                ->postJson('/api/v1/calendar/waitlist/'.$entry['id'].'/retention-hold', [
                    'reason' => 'Kontrola uprawnień retencji',
                ])->assertForbidden();
            $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
                ->deleteJson('/api/v1/calendar/waitlist/'.$entry['id'].'/retention-hold')
                ->assertForbidden();

            FoundationSchema::grant($fixture['actor']['membership_id'], $permission, ['organization']);
        }

        $foreignActor = FoundationSchema::actor();
        try {
            app(CalendarWaitlistRetentionService::class)->setLegalHold(
                $foreignActor['organization_id'],
                $entry['id'],
                $foreignActor['membership_id'],
                true,
                'Próba przekroczenia granicy organizacji',
            );
            $this->fail('A membership from another organization must not place a hold on this entry.');
        } catch (\LogicException $exception) {
            $this->assertSame(
                'Waitlist entry is not available in the requested organization.',
                $exception->getMessage(),
            );
        }

        $this->assertDatabaseHas('calendar_waitlist_entries', [
            'id' => $entry['id'],
            'retention_legal_hold' => false,
            'note' => 'Dane objęte kontrolą retencji',
        ]);
        $this->assertSame(0, DB::table('calendar_waitlist_events')
            ->where('waitlist_entry_id', $entry['id'])
            ->whereIn('event_type', ['retention_hold_placed', 'retention_hold_released'])
            ->count());
    }

    public function test_offered_slot_version_change_blocks_acceptance_and_keeps_entry_offered(): void
    {
        $fixture = $this->fixture();
        $slots = app(AvailabilitySlotService::class);
        $slot = $slots->create(
            $fixture['actor']['session_id'],
            [
                'instructor_id' => $fixture['instructor']['id'],
                'vehicle_id' => null,
                'location_id' => null,
                'starts_at' => '2026-09-11T10:00:00+02:00',
                'ends_at' => '2026-09-11T11:00:00+02:00',
            ],
            (string) Str::uuid7(),
        );
        $entry = $this->office($fixture['actor']['session_id'])
            ->postJson('/api/v1/calendar/waitlist', $this->withConsent(['student_id' => $fixture['student']['id']]))
            ->assertCreated()
            ->json();
        $entryId = (string) $entry['id'];

        $this->office($fixture['actor']['session_id'])
            ->postJson("/api/v1/calendar/waitlist/{$entryId}/offer", ['slot_id' => $slot['id']])
            ->assertOk();

        $slots->update(
            $fixture['actor']['session_id'],
            $slot['id'],
            ['starts_at' => '2026-09-11T11:00:00+02:00', 'ends_at' => '2026-09-11T12:00:00+02:00'],
            (string) Str::uuid7(),
            '"v1"',
        );

        $this->office($fixture['actor']['session_id'])
            ->withHeaders(['Idempotency-Key' => (string) Str::uuid7()])
            ->postJson("/api/v1/calendar/waitlist/{$entryId}/accept")
            ->assertStatus(409);

        $this->assertDatabaseHas('calendar_waitlist_entries', [
            'id' => $entryId,
            'status' => 'offered',
            'assigned_slot_id' => $slot['id'],
        ]);
    }

    /** @param array<string,mixed> $payload @return array<string,mixed> */
    public function test_background_expiry_returns_ordinary_offer_to_fifo_without_http_and_is_idempotent(): void
    {
        $fixture = $this->fixture();
        $slot = app(AvailabilitySlotService::class)->create(
            $fixture['actor']['session_id'],
            ['instructor_id' => $fixture['instructor']['id'], 'vehicle_id' => null, 'location_id' => null,
                'starts_at' => '2026-09-11T10:00:00+02:00', 'ends_at' => '2026-09-11T11:00:00+02:00'],
            (string) Str::uuid7(),
        );
        $entry = $this->office($fixture['actor']['session_id'])
            ->postJson('/api/v1/calendar/waitlist', $this->withConsent(['student_id' => $fixture['student']['id']]))
            ->assertCreated()->json();
        $this->office($fixture['actor']['session_id'])
            ->postJson('/api/v1/calendar/waitlist/'.$entry['id'].'/offer', ['slot_id' => $slot['id']])
            ->assertOk();

        DB::table('calendar_waitlist_entries')->where('id', $entry['id'])
            ->update(['offer_expires_at' => now()->subSecond()]);

        $expiry = app(CalendarWaitlistOfferExpiryService::class);
        $this->assertSame(0, Artisan::call('calendar:waitlist:expire', ['--limit' => 100]));
        $commandOutput = Artisan::output();
        $second = $expiry->expire(100);

        $this->assertStringContainsString('WAITLIST_ORDINARY_EXPIRED=1', $commandOutput);
        $this->assertStringContainsString('WAITLIST_EXPIRY_PROCESSED=1', $commandOutput);
        $this->assertSame(0, $second['processed']);
        $this->assertDatabaseHas('calendar_waitlist_entries', [
            'id' => $entry['id'], 'status' => 'waiting', 'position' => $entry['position'],
            'assigned_slot_id' => null, 'offer_expires_at' => null,
        ]);
        $this->assertDatabaseHas('calendar_waitlist_events', [
            'waitlist_entry_id' => $entry['id'], 'event_type' => 'expired',
            'actor_kind' => 'system', 'actor_membership_id' => null,
            'actor_system_key' => 'calendar_waitlist_expiry',
        ]);
        $expiryEvent = DB::table('calendar_waitlist_events')->where('waitlist_entry_id', $entry['id'])
            ->where('event_type', 'expired')->first();
        $expirySnapshot = json_decode((string) $expiryEvent->before_state, true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('student_id', $expirySnapshot);
        $this->assertArrayNotHasKey('note', $expirySnapshot);
    }

    public function test_background_expiry_marks_cancelled_lesson_offer_with_system_actor(): void
    {
        $fixture = $this->fixture();
        $lesson = app(TrainingSessionService::class)->create(
            $fixture['actor']['session_id'], $fixture['course']['id'],
            ['session_type' => 'practical', 'starts_at' => '2026-09-11T10:00:00+02:00',
                'ends_at' => '2026-09-11T11:00:00+02:00', 'instructor_id' => $fixture['instructor']['id'],
                'vehicle_id' => null, 'location_id' => null],
            (string) Str::uuid7(),
        );
        app(TrainingSessionService::class)->cancel(
            $fixture['actor']['session_id'], $lesson['id'], 'Zwolnienie terminu', (string) Str::uuid7(), true,
        );
        $entry = $this->office($fixture['actor']['session_id'])
            ->postJson('/api/v1/calendar/waitlist', $this->withConsent(['student_id' => $fixture['student']['id']]))
            ->assertCreated()->json();
        $offer = $this->office($fixture['actor']['session_id'])
            ->postJson('/api/v1/calendar/waitlist/cancelled-lessons/'.$lesson['id'].'/offers', [
                'waitlist_entry_id' => $entry['id'],
            ])->assertCreated()->json('offer');
        // The source expiry timestamp is immutable; advance the test clock past the persisted TTL.
        Carbon::setTestNow(Carbon::parse((string) $offer['expires_at'])->addSecond());

        $result = app(CalendarWaitlistOfferExpiryService::class)->expire(100);

        $this->assertSame(1, $result['cancelled_lesson_expired']);
        $this->assertDatabaseHas('calendar_cancelled_lesson_offers', [
            'id' => $offer['id'], 'status' => 'expired', 'responded_by_membership_id' => null,
            'responded_actor_kind' => 'system', 'responded_system_key' => 'calendar_waitlist_expiry',
        ]);
        $this->assertDatabaseHas('calendar_waitlist_events', [
            'waitlist_entry_id' => $entry['id'], 'event_type' => 'lesson_offer_expired',
            'actor_kind' => 'system', 'actor_membership_id' => null,
            'actor_system_key' => 'calendar_waitlist_expiry',
        ]);
        $expiryEvent = DB::table('calendar_waitlist_events')->where('waitlist_entry_id', $entry['id'])
            ->where('event_type', 'lesson_offer_expired')->first();
        $expirySnapshot = json_decode((string) $expiryEvent->before_state, true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('student_id', $expirySnapshot);
        $this->assertArrayNotHasKey('course_enrollment_id', $expirySnapshot);
        $this->assertDatabaseHas('calendar_waitlist_entries', ['id' => $entry['id'], 'status' => 'waiting']);
    }

    private function withConsent(array $payload): array
    {
        return $payload + [
            'consent_given' => true,
            'consent_evidence_type' => 'signed_form',
            'consent_evidence_reference' => 'synthetic-evidence-'.(string) Str::uuid7(),
            'consent_text_version' => 'waitlist-v1',
            'consented_at' => now()->toIso8601String(),
        ];
    }

    private function office(string $sessionId): static
    {
        return $this->withSession(['auth_session_id' => $sessionId]);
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
            'calendar.view',
            'calendar.manage.organization',
            'calendar.publish_student_slots',
            'calendar.book_for_student',
            'students.view',
            'students.create',
            'courses.view',
            'courses.create',
            'training_sessions.create',
            'training_sessions.cancel',
        ] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }

        $instructor = app(StaffService::class)->create(
            $actor['session_id'],
            [
                'email' => 'waitlist.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
                'first_name' => 'Jan',
                'last_name' => 'Instruktor',
                'staff_type_codes' => ['Instructor'],
                'category_ids' => [(string) DB::table('driving_categories')->where('code', 'B')->value('id')],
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
                'pkk_number' => 'WAITLIST-'.str_replace('-', '', (string) Str::uuid7()),
                'started_at' => '2026-09-10T08:00:00+02:00',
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

    public function test_waitlist_rejects_dst_gap_and_repeated_minutes_then_matches_post_transition_slots(): void
    {
        $fixture = $this->fixture();
        DB::table('organizations')->where('id', $fixture['actor']['organization_id'])->update([
            'timezone' => 'America/Los_Angeles',
        ]);

        $gap = $this->office($fixture['actor']['session_id'])->postJson('/api/v1/calendar/waitlist', $this->withConsent([
            'student_id' => $fixture['student']['id'],
            'preferred_from' => '2027-03-14T02:30',
        ]));
        $gap->assertUnprocessable();
        $this->assertSame(0, DB::table('calendar_waitlist_entries')->count());

        $repeated = $this->office($fixture['actor']['session_id'])->postJson('/api/v1/calendar/waitlist', $this->withConsent([
            'student_id' => $fixture['student']['id'],
            'preferred_from' => '2026-11-01T01:30',
        ]));
        $repeated->assertUnprocessable();
        $this->assertSame(0, DB::table('calendar_waitlist_entries')->count());

        $slot = app(AvailabilitySlotService::class)->create($fixture['actor']['session_id'], [
            'instructor_id' => $fixture['instructor']['id'],
            'starts_at' => '2026-11-08T18:00:00+00:00',
            'ends_at' => '2026-11-08T19:00:00+00:00',
        ], (string) Str::uuid7());

        $created = $this->office($fixture['actor']['session_id'])->postJson('/api/v1/calendar/waitlist', $this->withConsent([
            'student_id' => $fixture['student']['id'],
            'preferred_from' => '2026-11-08T09:00',
            'preferred_until' => '2026-11-08T11:00',
        ]))->assertCreated();
        $this->assertSame('2026-11-08T17:00:00+00:00', Carbon::parse($created->json('preferred_from'))->utc()->toIso8601String());
        $this->assertSame('2026-11-08T19:00:00+00:00', Carbon::parse($created->json('preferred_until'))->utc()->toIso8601String());

        $suggestions = $this->office($fixture['actor']['session_id'])
            ->getJson('/api/v1/calendar/waitlist/'.$created->json('id').'/suggestions');
        $suggestions->assertOk()->assertJsonPath('data.0.id', $slot['id']);
        $this->assertSame('2026-11-08T18:00:00+00:00', Carbon::parse($suggestions->json('data.0.starts_at'))->utc()->toIso8601String());
    }

    public function test_waitlist_wall_time_and_category_dates_use_organization_timezone(): void
    {
        $fixture = $this->fixture();
        DB::table('organizations')->where('id', $fixture['actor']['organization_id'])->update(['timezone' => 'America/Los_Angeles']);
        $slot = app(AvailabilitySlotService::class)->create($fixture['actor']['session_id'], [
            'instructor_id' => $fixture['instructor']['id'],
            'starts_at' => '2026-09-11T10:00',
            'ends_at' => '2026-09-11T11:00',
        ], (string) Str::uuid7());
        $created = $this->office($fixture['actor']['session_id'])->postJson('/api/v1/calendar/waitlist', $this->withConsent([
            'student_id' => $fixture['student']['id'],
            'preferred_from' => '2026-09-11T09:00',
            'preferred_until' => '2026-09-11T12:00',
        ]))->assertCreated();
        $this->assertSame('2026-09-11T16:00:00+00:00', Carbon::parse($created->json('preferred_from'))->utc()->toIso8601String());
        $this->assertSame('2026-09-11T19:00:00+00:00', Carbon::parse($created->json('preferred_until'))->utc()->toIso8601String());
        $suggestions = $this->office($fixture['actor']['session_id'])
            ->getJson('/api/v1/calendar/waitlist/'.$created->json('id').'/suggestions');
        $suggestions->assertOk()->assertJsonPath('data.0.id', $slot['id']);
        $this->assertSame('2026-09-11T17:00:00+00:00', Carbon::parse($slot['starts_at'])->utc()->toIso8601String());

        $updated = $this->office($fixture['actor']['session_id'])
            ->putJson('/api/v1/calendar/waitlist/'.$created->json('id'), [
                'preferred_from' => '2026-09-11T10:00',
                'preferred_until' => '2026-09-11T13:00',
            ])->assertOk();
        $this->assertSame('2026-09-11T17:00:00+00:00', Carbon::parse($updated->json('preferred_from'))->utc()->toIso8601String());
        $this->assertSame('2026-09-11T20:00:00+00:00', Carbon::parse($updated->json('preferred_until'))->utc()->toIso8601String());
    }

    public function test_cancelled_lesson_offer_is_persisted_and_acceptance_creates_a_new_session_atomically(): void
    {
        $fixture = $this->fixture();
        $training = app(TrainingSessionService::class);
        $lesson = $training->create($fixture['actor']['session_id'], $fixture['course']['id'], [
            'session_type' => 'practical', 'starts_at' => '2026-09-11T10:00:00+02:00',
            'ends_at' => '2026-09-11T11:00:00+02:00', 'instructor_id' => $fixture['instructor']['id'],
            'vehicle_id' => null, 'location_id' => null,
        ], (string) Str::uuid7());
        $training->cancel($fixture['actor']['session_id'], $lesson['id'], 'Zwolnienie terminu', (string) Str::uuid7(), true);
        $entry = $this->office($fixture['actor']['session_id'])->postJson('/api/v1/calendar/waitlist', $this->withConsent(['student_id' => $fixture['student']['id']]))->assertCreated()->json();
        $offer = $this->office($fixture['actor']['session_id'])->postJson('/api/v1/calendar/waitlist/cancelled-lessons/'.$lesson['id'].'/offers', [
            'waitlist_entry_id' => $entry['id'],
        ])->assertCreated()->assertJsonPath('booking_created', false)->json('offer');
        $this->assertDatabaseHas('calendar_cancelled_lesson_offers', [
            'id' => $offer['id'], 'status' => 'offered', 'training_session_id' => $lesson['id'],
            'waitlist_entry_id' => $entry['id'], 'source_session_version' => $lesson['version'] + 1,
        ]);
        $this->assertGreaterThan(now()->addMinutes(29)->timestamp, strtotime($offer['expires_at']));
        $accepted = $this->office($fixture['actor']['session_id'])
            ->postJson('/api/v1/calendar/waitlist/cancelled-lesson-offers/'.$offer['id'].'/accept')
            ->assertCreated()->assertJsonPath('offer.status', 'accepted')
            ->assertJsonPath('entry.status', 'accepted')->assertJsonPath('training_session.status', 'planned');
        $this->assertDatabaseHas('calendar_cancelled_lesson_offers', ['id' => $offer['id'], 'status' => 'accepted']);
        $this->assertDatabaseHas('calendar_waitlist_entries', ['id' => $entry['id'], 'status' => 'accepted']);
        $this->assertDatabaseHas('training_sessions', [
            'id' => $accepted->json('training_session.id'), 'organization_id' => $fixture['actor']['organization_id'],
            'course_enrollment_id' => $fixture['course']['id'], 'status' => 'planned',
        ]);
        $this->office($fixture['actor']['session_id'])
            ->postJson('/api/v1/calendar/waitlist/cancelled-lesson-offers/'.$offer['id'].'/accept')
            ->assertStatus(409);
    }

    public function test_cancelled_lesson_offer_rejects_stale_expired_and_unavailable_candidates_and_can_be_rejected(): void
    {
        $fixture = $this->fixture();
        $training = app(TrainingSessionService::class);
        $lesson = $training->create($fixture['actor']['session_id'], $fixture['course']['id'], [
            'session_type' => 'practical', 'starts_at' => '2026-09-11T10:00:00+02:00',
            'ends_at' => '2026-09-11T11:00:00+02:00', 'instructor_id' => $fixture['instructor']['id'],
            'vehicle_id' => null, 'location_id' => null,
        ], (string) Str::uuid7());
        $training->cancel($fixture['actor']['session_id'], $lesson['id'], 'Zwolnienie terminu', (string) Str::uuid7(), true);
        $entry = $this->office($fixture['actor']['session_id'])->postJson('/api/v1/calendar/waitlist', $this->withConsent(['student_id' => $fixture['student']['id']]))->assertCreated()->json();
        $offer = $this->office($fixture['actor']['session_id'])->postJson('/api/v1/calendar/waitlist/cancelled-lessons/'.$lesson['id'].'/offers', [
            'waitlist_entry_id' => $entry['id'],
        ])->assertCreated()->json('offer');
        DB::table('training_sessions')->where('id', $lesson['id'])->update([
            'starts_at' => '2026-09-11T10:30:00+02:00', 'ends_at' => '2026-09-11T11:30:00+02:00',
            'version' => DB::raw('version + 1'),
        ]);
        $this->office($fixture['actor']['session_id'])->postJson('/api/v1/calendar/waitlist/cancelled-lesson-offers/'.$offer['id'].'/accept')->assertStatus(409);
        $this->assertDatabaseHas('calendar_cancelled_lesson_offers', ['id' => $offer['id'], 'status' => 'offered']);
        Carbon::setTestNow(now()->addMinutes(120)->addSecond());
        $this->office($fixture['actor']['session_id'])->postJson('/api/v1/calendar/waitlist/cancelled-lesson-offers/'.$offer['id'].'/accept')->assertStatus(409);
        $this->assertDatabaseHas('calendar_cancelled_lesson_offers', ['id' => $offer['id'], 'status' => 'expired']);
        $offer2 = $this->office($fixture['actor']['session_id'])->postJson('/api/v1/calendar/waitlist/cancelled-lessons/'.$lesson['id'].'/offers', [
            'waitlist_entry_id' => $entry['id'],
        ])->assertCreated()->json('offer');

        $otherStudent = app(StudentService::class)->create(
            $fixture['actor']['session_id'],
            ['first_name' => 'Piotr', 'last_name' => 'Zajęty', 'pesel' => '03070812344', 'no_pesel' => false],
            (string) Str::uuid7(),
        );
        $otherCourse = app(CourseEnrollmentService::class)->create(
            $fixture['actor']['session_id'],
            $otherStudent['id'],
            [
                'training_type' => 'basic', 'driving_category_code' => 'B',
                'pkk_number' => 'WAITLIST-CONFLICT-'.str_replace('-', '', (string) Str::uuid7()),
                'started_at' => '2026-09-10T08:00:00+02:00', 'declared_theory_minutes' => 0,
                'declared_practical_minutes' => 0, 'recognized_external_theory_minutes' => 0,
                'recognized_external_practical_minutes' => 0, 'lead_instructor_id' => $fixture['instructor']['id'],
                'location_id' => null,
            ],
            (string) Str::uuid7(),
        );
        $training->create($fixture['actor']['session_id'], $otherCourse['id'], [
            'session_type' => 'practical', 'starts_at' => '2026-09-11T10:00:00+02:00',
            'ends_at' => '2026-09-11T11:00:00+02:00', 'instructor_id' => $fixture['instructor']['id'],
            'vehicle_id' => null, 'location_id' => null,
        ], (string) Str::uuid7());
        $this->office($fixture['actor']['session_id'])
            ->postJson('/api/v1/calendar/waitlist/cancelled-lesson-offers/'.$offer2['id'].'/accept')
            ->assertStatus(409);
        $this->assertDatabaseHas('calendar_cancelled_lesson_offers', ['id' => $offer2['id'], 'status' => 'offered']);
        DB::table('course_enrollments')->where('id', $fixture['course']['id'])->update(['cancelled_at' => now()]);
        $this->office($fixture['actor']['session_id'])->postJson('/api/v1/calendar/waitlist/cancelled-lesson-offers/'.$offer2['id'].'/accept')->assertStatus(409);
        DB::table('course_enrollments')->where('id', $fixture['course']['id'])->update(['cancelled_at' => null]);
        $this->office($fixture['actor']['session_id'])->postJson('/api/v1/calendar/waitlist/cancelled-lesson-offers/'.$offer2['id'].'/reject')
            ->assertOk()->assertJsonPath('status', 'rejected');
        $this->assertDatabaseHas('calendar_cancelled_lesson_offers', ['id' => $offer2['id'], 'status' => 'rejected']);
        $this->assertDatabaseHas('calendar_waitlist_entries', ['id' => $entry['id'], 'status' => 'rejected']);
    }

    public function test_cancelled_lesson_offer_is_tenant_scoped_and_acceptance_is_default_deny(): void
    {
        $fixture = $this->fixture();
        $training = app(TrainingSessionService::class);
        $lesson = $training->create($fixture['actor']['session_id'], $fixture['course']['id'], [
            'session_type' => 'practical', 'starts_at' => '2026-09-11T10:00:00+02:00',
            'ends_at' => '2026-09-11T11:00:00+02:00', 'instructor_id' => $fixture['instructor']['id'],
            'vehicle_id' => null, 'location_id' => null,
        ], (string) Str::uuid7());
        $training->cancel($fixture['actor']['session_id'], $lesson['id'], 'Zwolnienie terminu', (string) Str::uuid7(), true);
        $entry = $this->office($fixture['actor']['session_id'])->postJson('/api/v1/calendar/waitlist', $this->withConsent(['student_id' => $fixture['student']['id']]))->assertCreated()->json();
        $offer = $this->office($fixture['actor']['session_id'])->postJson('/api/v1/calendar/waitlist/cancelled-lessons/'.$lesson['id'].'/offers', [
            'waitlist_entry_id' => $entry['id'],
        ])->assertCreated()->json('offer');
        $foreign = FoundationSchema::actor();
        FoundationSchema::grant($foreign['membership_id'], 'calendar.manage.organization', ['organization']);
        FoundationSchema::grant($foreign['membership_id'], 'students.view', ['organization']);
        $this->office($foreign['session_id'])->postJson('/api/v1/calendar/waitlist/cancelled-lesson-offers/'.$offer['id'].'/accept')->assertNotFound();
        $this->office($foreign['session_id'])->postJson('/api/v1/calendar/waitlist/cancelled-lesson-offers/'.$offer['id'].'/reject')->assertNotFound();
        // Default-deny must be exercised by a member of the offer's tenant.
        // A separately-created actor belongs to another OSK and correctly receives 404.
        $deniedMembershipId = FoundationSchema::member($fixture['actor']['organization_id']);
        $deniedUserId = (string) DB::table('organization_memberships')->where('id', $deniedMembershipId)->value('user_id');
        $deniedSessionId = (string) Str::uuid7();
        DB::table('auth_sessions')->insert([
            'id' => $deniedSessionId,
            'user_id' => $deniedUserId,
            'organization_membership_id' => $deniedMembershipId,
            'token_or_framework_session_hash' => hash('sha256', $deniedSessionId),
            'created_at' => now(),
        ]);
        FoundationSchema::grant($deniedMembershipId, 'calendar.manage.organization', ['organization']);
        FoundationSchema::grant($deniedMembershipId, 'students.view', ['organization']);
        FoundationSchema::grant($deniedMembershipId, 'training_sessions.create', ['organization']);
        $this->office($deniedSessionId)->postJson('/api/v1/calendar/waitlist/cancelled-lesson-offers/'.$offer['id'].'/accept')->assertForbidden();
        $this->assertDatabaseHas('calendar_cancelled_lesson_offers', ['id' => $offer['id'], 'status' => 'offered']);
    }

    public function test_waitlist_contact_retention_waits_for_30_days_and_all_student_relationships_then_is_idempotent(): void
    {
        $fixture = $this->fixture();
        config()->set('retention.executor.enabled', true);
        $entry = $this->office($fixture['actor']['session_id'])->postJson('/api/v1/calendar/waitlist', $this->withConsent([
            'student_id' => $fixture['student']['id'],
            'note' => 'Kontakt do kursanta',
        ]))->assertCreated()->json();
        $training = app(TrainingSessionService::class);
        $lesson = $training->create($fixture['actor']['session_id'], $fixture['course']['id'], [
            'session_type' => 'practical', 'starts_at' => '2026-09-11T10:00:00+02:00',
            'ends_at' => '2026-09-11T11:00:00+02:00', 'instructor_id' => $fixture['instructor']['id'],
            'vehicle_id' => null, 'location_id' => null,
        ], (string) Str::uuid7());
        $training->cancel($fixture['actor']['session_id'], $lesson['id'], 'Zwolniony termin', (string) Str::uuid7(), true);
        $cancelledOffer = $this->office($fixture['actor']['session_id'])
            ->postJson('/api/v1/calendar/waitlist/cancelled-lessons/'.$lesson['id'].'/offers', [
                'waitlist_entry_id' => $entry['id'],
            ])->assertCreated()->json('offer');
        $offerCreatedEvent = DB::table('calendar_waitlist_events')->where('waitlist_entry_id', $entry['id'])
            ->where('event_type', 'lesson_offer_created')->first();
        $offerSnapshot = json_decode((string) $offerCreatedEvent->after_state, true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('student_id', $offerSnapshot);
        $this->assertArrayNotHasKey('course_enrollment_id', $offerSnapshot);
        $this->office($fixture['actor']['session_id'])
            ->postJson('/api/v1/calendar/waitlist/cancelled-lesson-offers/'.$cancelledOffer['id'].'/reject')
            ->assertOk();

        DB::table('calendar_waitlist_entries')->where('id', $entry['id'])->update([
            'created_at' => now()->subDays(40),
            'status' => 'cancelled', 'closed_at' => now()->subDays(30)->addSecond(),
        ]);

        $executor = app(RetentionExecutor::class);
        $beforeRelationshipEnd = $executor->preview(
            'calendar_waitlist_contact', '2026-09-12-v1', 'waitlist contact retention boundary',
            $fixture['actor']['organization_id'], CarbonImmutable::now(),
        );
        $this->assertSame(0, $beforeRelationshipEnd['candidate_count']);

        DB::table('course_enrollments')->where('id', $fixture['course']['id'])
            ->update(['created_at' => now()->subDays(3), 'started_at' => now()->subDays(2), 'completed_at' => now()->subDay()]);
        $beforeThirtyDays = $executor->preview(
            'calendar_waitlist_contact', '2026-09-12-v1', 'waitlist contact retention boundary',
            $fixture['actor']['organization_id'], CarbonImmutable::now(),
        );
        $this->assertSame(0, $beforeThirtyDays['candidate_count']);

        DB::table('calendar_waitlist_entries')->where('id', $entry['id'])
            ->update(['closed_at' => now()->subDays(30)->subSecond()]);
        $afterThirtyDays = $executor->preview(
            'calendar_waitlist_contact', '2026-09-12-v1', 'waitlist contact retention boundary',
            $fixture['actor']['organization_id'], CarbonImmutable::now(),
        );
        $this->assertSame(0, $afterThirtyDays['candidate_count']);
        DB::table('course_enrollments')->where('id', $fixture['course']['id'])
            ->update(['created_at' => now()->subDays(33), 'started_at' => now()->subDays(32), 'completed_at' => now()->subDays(31)]);
        $afterRelationshipGrace = $executor->preview(
            'calendar_waitlist_contact', '2026-09-12-v1', 'waitlist contact relationship-end retention boundary',
            $fixture['actor']['organization_id'], CarbonImmutable::now(),
        );
        $this->assertSame(1, $afterRelationshipGrace['candidate_count']);

        $first = $executor->execute(
            'calendar_waitlist_contact', '2026-09-12-v1', 'approved waitlist contact anonymization',
            RetentionExecutor::EXECUTION_CONFIRMATION, $fixture['actor']['organization_id'], CarbonImmutable::now(),
        );
        $second = $executor->execute(
            'calendar_waitlist_contact', '2026-09-12-v1', 'repeat waitlist contact anonymization',
            RetentionExecutor::EXECUTION_CONFIRMATION, $fixture['actor']['organization_id'], CarbonImmutable::now(),
        );

        $this->assertSame(1, $first['deleted_or_redacted_count']);
        $this->assertSame(0, $second['candidate_count']);
        $this->assertDatabaseHas('calendar_waitlist_entries', [
            'id' => $entry['id'], 'student_id' => null, 'note' => null, 'status' => 'cancelled',
        ]);
        $this->assertDatabaseHas('calendar_waitlist_consent_evidence', [
            'waitlist_entry_id' => $entry['id'], 'evidence_type' => 'signed_form',
            'evidence_reference' => $entry['consent_evidence_reference'], 'redacted_at' => null,
        ]);
        $this->assertDatabaseHas('calendar_cancelled_lesson_offers', [
            'id' => $cancelledOffer['id'], 'student_id' => null, 'course_enrollment_id' => null,
            'status' => 'rejected',
        ]);
        $this->assertSame(1, DB::table('calendar_waitlist_events')->where('waitlist_entry_id', $entry['id'])
            ->where('event_type', 'contact_anonymized')->count());
    }

    public function test_waitlist_consent_evidence_is_separately_retained_for_36_months_and_legal_hold_is_audited(): void
    {
        $fixture = $this->fixture();
        config()->set('retention.executor.enabled', true);
        $retentionClock = Carbon::now();
        Carbon::setTestNow($retentionClock->copy()->subMonths(35));
        $entry = $this->office($fixture['actor']['session_id'])->postJson('/api/v1/calendar/waitlist', $this->withConsent([
            'student_id' => $fixture['student']['id'],
        ]))->assertCreated()->json();
        Carbon::setTestNow($retentionClock);
        DB::table('calendar_waitlist_entries')->where('id', $entry['id'])->update([
            'status' => 'cancelled', 'closed_at' => now()->subDays(40),
        ]);
        DB::table('course_enrollments')->where('id', $fixture['course']['id'])
            ->update(['created_at' => now()->subDays(41), 'started_at' => now()->subDays(40), 'completed_at' => now()->subDays(35)]);
        $executor = app(RetentionExecutor::class);
        $beforeThirtySixMonths = $executor->preview(
            'calendar_waitlist_consent_evidence', '2026-09-12-v1', 'waitlist consent evidence retention boundary',
            $fixture['actor']['organization_id'], CarbonImmutable::now(),
        );
        $this->assertSame(0, $beforeThirtySixMonths['candidate_count']);
        $auditBeforeThirtySixMonths = $executor->preview(
            'calendar_waitlist_audit_evidence', '2026-09-12-v1', 'waitlist audit evidence retention boundary',
            $fixture['actor']['organization_id'], CarbonImmutable::now(),
        );
        $this->assertSame(0, $auditBeforeThirtySixMonths['candidate_count']);

        Carbon::setTestNow($retentionClock->copy()->addMonth()->addSecond());
        $this->office($fixture['actor']['session_id'])
            ->postJson('/api/v1/calendar/waitlist/'.$entry['id'].'/retention-hold', [
                'reason' => 'Postępowanie reklamacyjne — zachować dowody',
            ])->assertOk()->assertJsonPath('legal_hold', true);

        $heldContact = $executor->preview(
            'calendar_waitlist_contact', '2026-09-12-v1', 'waitlist contact retention hold boundary',
            $fixture['actor']['organization_id'], CarbonImmutable::now(),
        );
        $this->assertSame(0, $heldContact['candidate_count']);
        $this->assertSame(1, $heldContact['skipped_hold_count']);
        $blockedContact = $executor->execute(
            'calendar_waitlist_contact', '2026-09-12-v1', 'hold must block contact anonymization',
            RetentionExecutor::EXECUTION_CONFIRMATION, $fixture['actor']['organization_id'], CarbonImmutable::now(),
        );
        $this->assertSame(0, $blockedContact['deleted_or_redacted_count']);

        $heldAudit = $executor->preview(
            'calendar_waitlist_audit_evidence', '2026-09-12-v1', 'waitlist audit evidence retention hold boundary',
            $fixture['actor']['organization_id'], CarbonImmutable::now(),
        );
        $this->assertSame(0, $heldAudit['candidate_count']);
        $this->assertSame(1, $heldAudit['skipped_hold_count']);
        $blockedAudit = $executor->execute(
            'calendar_waitlist_audit_evidence', '2026-09-12-v1', 'hold must block audit evidence redaction',
            RetentionExecutor::EXECUTION_CONFIRMATION, $fixture['actor']['organization_id'], CarbonImmutable::now(),
        );
        $this->assertSame(0, $blockedAudit['deleted_or_redacted_count']);

        $held = $executor->preview(
            'calendar_waitlist_consent_evidence', '2026-09-12-v1', 'waitlist consent evidence retention boundary',
            $fixture['actor']['organization_id'], CarbonImmutable::now(),
        );
        $this->assertSame(0, $held['candidate_count']);
        $this->assertSame(1, $held['skipped_hold_count']);
        $blocked = $executor->execute(
            'calendar_waitlist_consent_evidence', '2026-09-12-v1', 'hold must block consent evidence redaction',
            RetentionExecutor::EXECUTION_CONFIRMATION, $fixture['actor']['organization_id'], CarbonImmutable::now(),
        );
        $this->assertSame(0, $blocked['deleted_or_redacted_count']);
        $this->assertDatabaseHas('calendar_waitlist_consent_evidence', [
            'waitlist_entry_id' => $entry['id'], 'evidence_type' => 'signed_form', 'redacted_at' => null,
        ]);

        $this->office($fixture['actor']['session_id'])
            ->deleteJson('/api/v1/calendar/waitlist/'.$entry['id'].'/retention-hold')
            ->assertOk()->assertJsonPath('legal_hold', false);
        $releasedHold = DB::table('calendar_waitlist_entries')->where('id', $entry['id'])->first();
        $this->assertNull($releasedHold->retention_legal_hold_reason);
        $this->assertNull($releasedHold->retention_legal_hold_set_by_membership_id);
        $this->assertNotNull($releasedHold->retention_legal_hold_cleared_at);
        $contactRedacted = $executor->execute(
            'calendar_waitlist_contact', '2026-09-12-v1', 'approved waitlist contact anonymization after hold release',
            RetentionExecutor::EXECUTION_CONFIRMATION, $fixture['actor']['organization_id'], CarbonImmutable::now(),
        );
        $this->assertSame(1, $contactRedacted['deleted_or_redacted_count']);
        $this->assertDatabaseHas('calendar_waitlist_entries', ['id' => $entry['id'], 'student_id' => null]);
        $this->assertDatabaseHas('calendar_waitlist_consent_evidence', [
            'waitlist_entry_id' => $entry['id'], 'evidence_type' => 'signed_form', 'redacted_at' => null,
        ]);
        $this->assertDatabaseHas('calendar_waitlist_events', [
            'waitlist_entry_id' => $entry['id'], 'event_type' => 'retention_hold_placed',
            'actor_kind' => 'organization_membership', 'actor_membership_id' => $fixture['actor']['membership_id'],
        ]);
        $this->assertDatabaseHas('calendar_waitlist_events', [
            'waitlist_entry_id' => $entry['id'], 'event_type' => 'retention_hold_released',
            'actor_kind' => 'organization_membership', 'actor_membership_id' => $fixture['actor']['membership_id'],
        ]);

        $redacted = $executor->execute(
            'calendar_waitlist_consent_evidence', '2026-09-12-v1', 'approved 36-month consent evidence anonymization',
            RetentionExecutor::EXECUTION_CONFIRMATION, $fixture['actor']['organization_id'], CarbonImmutable::now(),
        );
        $repeat = $executor->execute(
            'calendar_waitlist_consent_evidence', '2026-09-12-v1', 'repeat consent evidence anonymization',
            RetentionExecutor::EXECUTION_CONFIRMATION, $fixture['actor']['organization_id'], CarbonImmutable::now(),
        );
        $this->assertSame(1, $redacted['deleted_or_redacted_count']);
        $this->assertSame(0, $repeat['candidate_count']);
        $this->assertDatabaseHas('calendar_waitlist_consent_evidence', [
            'waitlist_entry_id' => $entry['id'], 'evidence_type' => 'redacted',
            'evidence_reference' => null, 'text_version' => null, 'captured_by_membership_id' => null,
        ]);
        try {
            DB::transaction(function () use ($entry): void {
                DB::table('calendar_waitlist_consent_evidence')->where('waitlist_entry_id', $entry['id'])->delete();
            });
            $this->fail('Consent evidence must not be physically deleted after redaction.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('may only be redacted', strtolower($exception->getMessage()));
        }
        try {
            DB::transaction(function () use ($entry): void {
                DB::table('calendar_waitlist_consent_evidence')->where('waitlist_entry_id', $entry['id'])
                    ->update(['evidence_type' => 'signed_form']);
            });
            $this->fail('Consent evidence redaction must be one-way.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('one-way retention redaction', strtolower($exception->getMessage()));
        }
        $this->assertDatabaseHas('calendar_waitlist_entries', [
            'id' => $entry['id'], 'student_id' => null,
        ]);
        $this->assertSame(1, DB::table('calendar_waitlist_events')->where('waitlist_entry_id', $entry['id'])
            ->where('event_type', 'consent_evidence_anonymized')->count());

        $auditRedacted = $executor->execute(
            'calendar_waitlist_audit_evidence', '2026-09-12-v1', 'approved 36-month waitlist audit evidence redaction',
            RetentionExecutor::EXECUTION_CONFIRMATION, $fixture['actor']['organization_id'], CarbonImmutable::now(),
        );
        $this->assertSame(1, $auditRedacted['deleted_or_redacted_count']);
        $auditRedactedAgain = $executor->execute(
            'calendar_waitlist_audit_evidence', '2026-09-12-v1', 'repeat audit evidence redaction safely',
            RetentionExecutor::EXECUTION_CONFIRMATION, $fixture['actor']['organization_id'], CarbonImmutable::now(),
        );
        $this->assertSame(0, $auditRedactedAgain['deleted_or_redacted_count']);
        $this->assertDatabaseHas('data_retention_execution_runs', [
            'data_class' => 'calendar_waitlist_audit_evidence',
            'deleted_or_redacted_count' => 1,
            'result' => 'completed',
        ]);
        $this->assertDatabaseHas('calendar_waitlist_events', [
            'waitlist_entry_id' => $entry['id'], 'event_type' => 'created',
            'actor_kind' => 'redacted', 'actor_membership_id' => null, 'actor_system_key' => null,
        ]);
        $redactedAudit = DB::table('calendar_waitlist_events')->where('waitlist_entry_id', $entry['id'])
            ->where('event_type', 'created')->first();
        $this->assertNotNull($redactedAudit->redacted_at);
        $this->assertSame(['redacted' => true], json_decode((string) $redactedAudit->before_state, true, 512, JSON_THROW_ON_ERROR));
        $this->assertSame(['redacted' => true], json_decode((string) $redactedAudit->after_state, true, 512, JSON_THROW_ON_ERROR));
        try {
            DB::transaction(function () use ($redactedAudit): void {
                DB::table('calendar_waitlist_events')->where('id', $redactedAudit->id)->delete();
            });
            $this->fail('Waitlist audit events must never be physically deleted.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('may not be deleted', strtolower($exception->getMessage()));
        }
        try {
            DB::transaction(function () use ($redactedAudit): void {
                DB::table('calendar_waitlist_events')->where('id', $redactedAudit->id)
                    ->update(['actor_kind' => 'organization_membership']);
            });
            $this->fail('Waitlist audit evidence redaction must be one-way.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('one-way 36-month redaction', strtolower($exception->getMessage()));
        }
    }

    public function test_acceptance_wins_a_real_postgres_lock_race_against_background_expiry(): void
    {
        $fixture = $this->fixture();
        $slot = app(AvailabilitySlotService::class)->create($fixture['actor']['session_id'], [
            'instructor_id' => $fixture['instructor']['id'], 'vehicle_id' => null, 'location_id' => null,
            'starts_at' => '2026-09-11T10:00:00+02:00', 'ends_at' => '2026-09-11T11:00:00+02:00',
        ], (string) Str::uuid7());
        $entry = $this->office($fixture['actor']['session_id'])
            ->postJson('/api/v1/calendar/waitlist', $this->withConsent(['student_id' => $fixture['student']['id']]))
            ->assertCreated()->json();
        $this->office($fixture['actor']['session_id'])
            ->postJson('/api/v1/calendar/waitlist/'.$entry['id'].'/offer', ['slot_id' => $slot['id']])
            ->assertOk();

        $offerExpiresAt = Carbon::parse((string) DB::table('calendar_waitlist_entries')
            ->where('id', $entry['id'])->value('offer_expires_at'));
        Carbon::setTestNow($offerExpiresAt->copy()->subSecond());
        $primary = DB::connection();
        $primaryName = $primary->getName();
        $primary->beginTransaction();
        try {
            $accepted = $this->office($fixture['actor']['session_id'])
                ->withHeaders(['Idempotency-Key' => (string) Str::uuid7()])
                ->postJson('/api/v1/calendar/waitlist/'.$entry['id'].'/accept')
                ->assertCreated();
            $this->assertSame('accepted', $accepted->json('entry.status'));

            Carbon::setTestNow($offerExpiresAt->copy()->addSecond());
            $raceName = 'waitlist_expiry_race';
            config(['database.connections.'.$raceName => config('database.connections.'.$primaryName)]);
            DB::purge($raceName);
            DB::connection($raceName)->statement("SET lock_timeout = '150ms'");
            DB::setDefaultConnection($raceName);
            try {
                try {
                    app(CalendarWaitlistOfferExpiryService::class)->expire(100);
                    $this->fail('Background expiry must serialize behind the uncommitted accepted transition.');
                } catch (QueryException $exception) {
                    $this->assertStringContainsString('lock timeout', strtolower($exception->getMessage()));
                }
            } finally {
                DB::setDefaultConnection($primaryName);
                DB::purge($raceName);
            }
            $primary->commit();
        } catch (\Throwable $exception) {
            if ($primary->transactionLevel() > 0) {
                $primary->rollBack();
            }
            DB::setDefaultConnection($primaryName);
            throw $exception;
        }

        $afterCommit = app(CalendarWaitlistOfferExpiryService::class)->expire(100);
        $this->assertSame(0, $afterCommit['processed']);
        $this->assertDatabaseHas('calendar_waitlist_entries', [
            'id' => $entry['id'], 'status' => 'accepted', 'position' => $entry['position'],
        ]);
        $this->assertDatabaseHas('availability_slots', [
            'id' => $slot['id'], 'status' => 'booked', 'booked_student_id' => $fixture['student']['id'],
            'version' => 2,
        ]);
        $this->assertSame(1, DB::table('calendar_waitlist_events')->where('waitlist_entry_id', $entry['id'])->where('event_type', 'accepted')->count());
        $this->assertSame(0, DB::table('calendar_waitlist_events')->where('waitlist_entry_id', $entry['id'])->where('event_type', 'expired')->count());
    }

    public function test_background_expiry_wins_a_real_postgres_lock_race_and_acceptance_cannot_book_twice(): void
    {
        $fixture = $this->fixture();
        $slot = app(AvailabilitySlotService::class)->create($fixture['actor']['session_id'], [
            'instructor_id' => $fixture['instructor']['id'], 'vehicle_id' => null, 'location_id' => null,
            'starts_at' => '2026-09-11T10:00:00+02:00', 'ends_at' => '2026-09-11T11:00:00+02:00',
        ], (string) Str::uuid7());
        $entry = $this->office($fixture['actor']['session_id'])
            ->postJson('/api/v1/calendar/waitlist', $this->withConsent(['student_id' => $fixture['student']['id']]))
            ->assertCreated()->json();
        $this->office($fixture['actor']['session_id'])
            ->postJson('/api/v1/calendar/waitlist/'.$entry['id'].'/offer', ['slot_id' => $slot['id']])
            ->assertOk();

        Carbon::setTestNow('2026-09-10T10:00:01+02:00');
        DB::table('calendar_waitlist_entries')->where('id', $entry['id'])->update(['offer_expires_at' => now()->subSecond()]);
        $primary = DB::connection();
        $primaryName = $primary->getName();
        $expiryConnectionName = 'waitlist_expiry_lock';
        $acceptanceConnectionName = 'waitlist_acceptance_lock';
        $connectionConfig = config('database.connections.'.$primaryName);
        config([
            'database.connections.'.$expiryConnectionName => $connectionConfig,
            'database.connections.'.$acceptanceConnectionName => $connectionConfig,
        ]);
        DB::purge($expiryConnectionName);
        DB::purge($acceptanceConnectionName);
        $expiryConnection = DB::connection($expiryConnectionName);
        $acceptanceConnection = DB::connection($acceptanceConnectionName);
        $expiryBackendPid = (int) $expiryConnection->selectOne('SELECT pg_backend_pid() AS pid')->pid;
        $acceptanceBackendPid = (int) $acceptanceConnection->selectOne('SELECT pg_backend_pid() AS pid')->pid;
        $this->assertNotSame(
            $expiryBackendPid,
            $acceptanceBackendPid,
            'Expiry and acceptance must use distinct PostgreSQL backend sessions.',
        );
        $expiryConnection->beginTransaction();
        try {
            DB::setDefaultConnection($expiryConnectionName);
            $expired = app(CalendarWaitlistOfferExpiryService::class)->expire(100);
            $this->assertSame(1, $expired['ordinary_expired']);

            // Route the actual HTTP request through an explicitly named second
            // PostgreSQL connection. A lock timeout on that exact session proves
            // acceptance reached and waited on the entry row held by the expiry tx.
            $acceptanceConnection->statement("SET lock_timeout = '150ms'");
            $this->assertSame('150ms', $acceptanceConnection->selectOne('SHOW lock_timeout')->lock_timeout);
            $attemptedEntryLockQueries = [];
            $acceptanceConnection->beforeExecuting(function (string $query) use (&$attemptedEntryLockQueries): void {
                $normalized = strtolower($query);
                if (str_contains($normalized, 'calendar_waitlist_entries') && str_contains($normalized, 'for update')) {
                    $attemptedEntryLockQueries[] = $query;
                }
            });
            $reportedLockTimeout = false;
            $exceptionHandler = $this->app->make(ExceptionHandlerContract::class);
            $this->assertInstanceOf(Handler::class, $exceptionHandler);
            $exceptionHandler->reportable(function (QueryException $exception) use (&$reportedLockTimeout): void {
                $reportedLockTimeout = str_contains(strtolower($exception->getMessage()), 'lock timeout');
            });
            DB::setDefaultConnection($acceptanceConnectionName);
            try {
                $response = $this->office($fixture['actor']['session_id'])
                    ->withHeaders(['Idempotency-Key' => (string) Str::uuid7()])
                    ->postJson('/api/v1/calendar/waitlist/'.$entry['id'].'/accept');
                $response->assertStatus(500)->assertJsonPath('error.code', 'INTERNAL_ERROR');
                $this->assertNotEmpty(
                    $attemptedEntryLockQueries,
                    'The HTTP acceptance request must attempt SELECT FOR UPDATE on the named acceptance session.',
                );
                $this->assertTrue(
                    $reportedLockTimeout,
                    'The API middleware must report the PostgreSQL lock-timeout QueryException it translates to HTTP 500.',
                );
            } finally {
                $acceptanceConnection->statement("SET lock_timeout = '0'");
            }
            DB::setDefaultConnection($primaryName);
            $expiryConnection->commit();
        } catch (\Throwable $exception) {
            if ($expiryConnection->transactionLevel() > 0) {
                $expiryConnection->rollBack();
            }
            DB::setDefaultConnection($primaryName);
            DB::purge($expiryConnectionName);
            DB::purge($acceptanceConnectionName);
            throw $exception;
        }
        DB::setDefaultConnection($primaryName);
        DB::purge($expiryConnectionName);
        DB::purge($acceptanceConnectionName);

        $this->office($fixture['actor']['session_id'])
            ->withHeaders(['Idempotency-Key' => (string) Str::uuid7()])
            ->postJson('/api/v1/calendar/waitlist/'.$entry['id'].'/accept')
            ->assertStatus(409);
        $again = app(CalendarWaitlistOfferExpiryService::class)->expire(100);

        $this->assertSame(0, $again['processed']);
        $this->assertDatabaseHas('calendar_waitlist_entries', [
            'id' => $entry['id'], 'status' => 'waiting', 'position' => $entry['position'],
            'assigned_slot_id' => null,
        ]);
        $this->assertDatabaseHas('availability_slots', [
            'id' => $slot['id'], 'status' => 'available', 'booked_student_id' => null, 'version' => 1,
        ]);
        $this->assertSame(1, DB::table('calendar_waitlist_events')->where('waitlist_entry_id', $entry['id'])
            ->where('event_type', 'expired')->where('actor_kind', 'system')
            ->where('actor_system_key', 'calendar_waitlist_expiry')->count());
        $this->assertSame(0, DB::table('calendar_waitlist_events')->where('waitlist_entry_id', $entry['id'])->where('event_type', 'accepted')->count());
    }
}
