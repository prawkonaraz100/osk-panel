<?php

namespace Tests\Feature;

use App\Modules\CalendarTraining\CalendarDrivingLessonService;
use App\Modules\CalendarTraining\RecurringDrivingLessonSeriesService;
use App\Modules\CalendarTraining\TrainingSessionService;
use App\Modules\ResourcesCore\ResourceIdempotency;
use App\Modules\ResourcesCore\StaffService;
use App\Modules\StudentsCourses\CourseEnrollmentService;
use App\Modules\StudentsCourses\StudentService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class CalendarRecurringDrivingLessonCoreTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FoundationSchema::reset();
    }

    public function test_series_creates_all_practical_lessons_on_the_same_warsaw_weekday_and_time(): void
    {
        $fixture = $this->fixture();
        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/series', $this->payload($fixture, 3));

        $response->assertCreated()->assertJsonCount(3, 'created')->assertJsonPath('weeks', 3);
        $lessons = $response->json('created');
        $this->assertCount(3, $lessons);
        $this->assertSame(
            ['2026-09-11T08:00:00+00:00', '2026-09-18T08:00:00+00:00', '2026-09-25T08:00:00+00:00'],
            array_map(static fn (array $lesson): string => CarbonImmutable::parse($lesson['starts_at'])->utc()->toIso8601String(), $lessons),
        );
        $this->assertSame(3, DB::table('training_sessions')->where('session_type', 'practical')->count());
        $this->assertSame(6, DB::table('calendar_resource_claims')->count());

        $calendar = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->getJson('/api/v1/calendar/events?event_type[]=driving_lesson');
        $calendar->assertOk()->assertJsonCount(3);
    }

    public function test_series_preserves_the_active_organizations_local_weekday_and_clock(): void
    {
        $fixture = $this->fixture();
        DB::table('organizations')->where('id', $fixture['actor']['organization_id'])->update([
            'timezone' => 'America/Los_Angeles',
        ]);
        $payload = $this->payload($fixture, 2);
        $payload['starts_at'] = '2026-09-11T10:00:00-07:00';
        $payload['ends_at'] = '2026-09-11T11:00:00-07:00';

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/series', $payload);

        $response->assertCreated()->assertJsonCount(2, 'created');
        $this->assertSame(
            ['10:00', '10:00'],
            array_map(
                static fn (array $lesson): string => CarbonImmutable::parse($lesson['starts_at'])->setTimezone('America/Los_Angeles')->format('H:i'),
                $response->json('created'),
            ),
        );
    }

    public function test_conflict_in_later_occurrence_rolls_back_the_entire_series(): void
    {
        $fixture = $this->fixture();
        app(CalendarDrivingLessonService::class)->create($fixture['actor']['session_id'], [
            'course_enrollment_id' => $fixture['course']['id'],
            'starts_at' => '2026-09-18T10:00:00+02:00',
            'ends_at' => '2026-09-18T11:00:00+02:00',
            'instructor_id' => $fixture['instructor']['id'],
        ], (string) Str::uuid7());

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/series', $this->payload($fixture, 3));

        $response->assertStatus(409);
        $this->assertSame(1, DB::table('training_sessions')->count());
        $this->assertSame(2, DB::table('calendar_resource_claims')->count());
    }

    public function test_series_request_is_idempotent_and_does_not_duplicate_lessons(): void
    {
        $fixture = $this->fixture();
        $key = (string) Str::uuid7();
        $first = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/calendar/driving-lessons/series', $this->payload($fixture, 2));
        $first->assertCreated()->assertJsonCount(2, 'created');

        $replay = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/calendar/driving-lessons/series', $this->payload($fixture, 2));
        $replay->assertCreated()->assertExactJson($first->json());
        $this->assertSame(2, DB::table('training_sessions')->count());
    }

    public function test_series_rejects_invalid_duration_week_count_and_dst_gap_without_partial_writes(): void
    {
        $fixture = $this->fixture();
        $session = $fixture['actor']['session_id'];
        $invalidCount = $this->withSession(['auth_session_id' => $session])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/series', $this->payload($fixture, 13));
        $invalidCount->assertUnprocessable();

        $dst = $this->payload($fixture, 2);
        $dst['starts_at'] = '2027-03-21T02:30:00+01:00';
        $dst['ends_at'] = '2027-03-21T03:30:00+01:00';
        $invalidDst = $this->withSession(['auth_session_id' => $session])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/series', $dst);
        $invalidDst->assertUnprocessable();

        $autumn = $this->payload($fixture, 2);
        $autumn['starts_at'] = '2026-10-18T02:30:00+02:00';
        $autumn['ends_at'] = '2026-10-18T03:30:00+02:00';
        $invalidAutumn = $this->withSession(['auth_session_id' => $session])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/series', $autumn);
        $invalidAutumn->assertUnprocessable();
        $this->assertSame(0, DB::table('training_sessions')->count());
        $this->assertSame(0, DB::table('calendar_resource_claims')->count());
    }

    public function test_series_creates_each_selected_weekday_from_the_first_date_across_the_requested_weeks(): void
    {
        $fixture = $this->fixture();
        $payload = $this->payload($fixture, 2);
        $payload['weekdays'] = [5, 1, 3];

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/series', $payload);

        $response->assertCreated()->assertJsonCount(4, 'created')->assertJsonPath('weeks', 2);
        $this->assertSame(
            ['2026-09-11', '2026-09-14', '2026-09-16', '2026-09-18'],
            array_map(
                static fn (array $lesson): string => CarbonImmutable::parse($lesson['starts_at'])->setTimezone('Europe/Warsaw')->toDateString(),
                $response->json('created'),
            ),
        );
        $this->assertSame(4, DB::table('training_sessions')->count());
        $this->assertSame(8, DB::table('calendar_resource_claims')->count());
    }

    public function test_series_rejects_empty_duplicate_or_nonmatching_weekdays_without_partial_writes(): void
    {
        $fixture = $this->fixture();
        foreach ([[], [5, 5], [1, 3]] as $weekdays) {
            $payload = $this->payload($fixture, 2);
            $payload['weekdays'] = $weekdays;
            $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
                ->withHeader('Idempotency-Key', (string) Str::uuid7())
                ->postJson('/api/v1/calendar/driving-lessons/series', $payload);
            $response->assertUnprocessable();
        }
        $this->assertSame(0, DB::table('training_sessions')->count());
        $this->assertSame(0, DB::table('calendar_resource_claims')->count());
    }

    public function test_series_requires_training_session_create_permission(): void
    {
        $fixture = $this->fixture();
        DB::table('membership_permission_scopes')
            ->where('membership_id', $fixture['actor']['membership_id'])
            ->where('permission_code', 'training_sessions.create')->delete();
        DB::table('membership_permissions')
            ->where('membership_id', $fixture['actor']['membership_id'])
            ->where('permission_code', 'training_sessions.create')->delete();

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/series', $this->payload($fixture, 2));

        $response->assertForbidden();
        $this->assertSame(0, DB::table('training_sessions')->count());
    }

    public function test_series_preserves_local_weekly_clock_across_non_warsaw_spring_and_fall_dst_transitions(): void
    {
        $fixture = $this->fixture();
        DB::table('organizations')->where('id', $fixture['actor']['organization_id'])->update([
            'timezone' => 'America/Los_Angeles',
        ]);

        foreach ([
            [
                'starts_at' => '2026-10-30T10:00',
                'ends_at' => '2026-10-30T11:00',
                'local_starts' => ['2026-10-30 10:00', '2026-11-06 10:00', '2026-11-13 10:00'],
                'utc_starts' => ['2026-10-30T17:00:00+00:00', '2026-11-06T18:00:00+00:00', '2026-11-13T18:00:00+00:00'],
            ],
            [
                'starts_at' => '2027-03-05T10:00',
                'ends_at' => '2027-03-05T11:00',
                'local_starts' => ['2027-03-05 10:00', '2027-03-12 10:00', '2027-03-19 10:00'],
                'utc_starts' => ['2027-03-05T18:00:00+00:00', '2027-03-12T18:00:00+00:00', '2027-03-19T17:00:00+00:00'],
            ],
        ] as $case) {
            $payload = $this->payload($fixture, 3);
            $payload['starts_at'] = $case['starts_at'];
            $payload['ends_at'] = $case['ends_at'];

            $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
                ->withHeader('Idempotency-Key', (string) Str::uuid7())
                ->postJson('/api/v1/calendar/driving-lessons/series', $payload);

            $response->assertCreated()->assertJsonCount(3, 'created');
            $created = $response->json('created');
            $this->assertSame(
                $case['utc_starts'],
                array_map(
                    static fn (array $lesson): string => CarbonImmutable::parse($lesson['starts_at'])->utc()->toIso8601String(),
                    $created,
                ),
            );
            $this->assertSame(
                $case['local_starts'],
                array_map(
                    static fn (array $lesson): string => CarbonImmutable::parse($lesson['starts_at'])
                        ->setTimezone('America/Los_Angeles')
                        ->format('Y-m-d H:i'),
                    $created,
                ),
            );
        }

        $this->assertSame(6, DB::table('training_sessions')->count());
        $this->assertSame(12, DB::table('calendar_resource_claims')->count());
    }

    public function test_series_has_persistent_tenant_scoped_identity_and_canonical_occurrence_links(): void
    {
        $fixture = $this->fixture();
        $created = $this->createFutureSeries($fixture, 2);
        $seriesId = $created['series_id'];
        $this->assertSame(1, DB::table('recurring_driving_lesson_series')->where('id', $seriesId)->count());
        $this->assertSame(2, DB::table('recurring_driving_lesson_series_occurrences')->where('series_id', $seriesId)->count());
        $this->assertSame(2, DB::table('recurring_driving_lesson_series_events')->where('series_id', $seriesId)->where('event_type', 'occurrence_created')->count());
        try {
            DB::table('recurring_driving_lesson_series_events')->where('id', DB::table('recurring_driving_lesson_series_events')->where('series_id', $seriesId)->value('id'))->update(['reason' => 'tampering']);
            $this->fail('Recurring series audit events must be append-only.');
        } catch (QueryException $exception) {
            $this->assertSame('55000', $exception->errorInfo[0] ?? null);
        }

        $occurrenceId = $created['created'][0]['id'];
        try {
            DB::table('recurring_driving_lesson_series_occurrences')
                ->where('series_id', $seriesId)->where('training_session_id', $occurrenceId)
                ->update(['occurrence_date' => '2027-01-09']);
            $this->fail('Recurring series occurrence membership must be immutable.');
        } catch (QueryException $exception) {
            $this->assertSame('55000', $exception->errorInfo[0] ?? null);
        }
        try {
            DB::table('recurring_driving_lesson_series_occurrences')
                ->where('series_id', $seriesId)->where('training_session_id', $occurrenceId)->delete();
            $this->fail('Recurring series occurrence membership must not be deleted.');
        } catch (QueryException $exception) {
            $this->assertSame('55000', $exception->errorInfo[0] ?? null);
        }

        $session = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']]);
        $detail = $session->getJson('/api/v1/calendar/driving-lesson-series/'.$seriesId);
        $detail->assertOk()->assertJsonPath('id', $seriesId)->assertJsonCount(2, 'occurrences')
            ->assertJsonPath('occurrences.0.editable', true);
        $session->getJson('/api/v1/calendar/driving-lesson-series')->assertOk()->assertJsonCount(1);
        $foreign = FoundationSchema::actor();
        FoundationSchema::grant($foreign['membership_id'], 'training_sessions.view', ['organization']);
        $this->withSession(['auth_session_id' => $foreign['session_id']])
            ->getJson('/api/v1/calendar/driving-lesson-series/'.$seriesId)->assertNotFound();
    }

    public function test_series_reschedule_preview_is_read_only_then_confirmation_updates_every_selected_occurrence_once(): void
    {
        $fixture = $this->fixture();
        $created = $this->createFutureSeries($fixture, 2);
        $updates = array_map(fn (array $lesson): array => [
            'training_session_id' => $lesson['id'], 'version' => $lesson['version'],
            'starts_at' => CarbonImmutable::parse($lesson['starts_at'])->addHour()->toIso8601String(),
            'ends_at' => CarbonImmutable::parse($lesson['ends_at'])->addHour()->toIso8601String(),
            'instructor_id' => $fixture['instructor']['id'], 'vehicle_id' => null, 'location_id' => null,
        ], $created['created']);
        $before = DB::table('training_sessions')->whereIn('id', array_column($updates, 'training_session_id'))->orderBy('id')->pluck('starts_at')->all();
        $claimsBefore = DB::table('calendar_resource_claims')->where('claim_owner_kind', 'training_session')
            ->whereIn('claim_owner_id', array_column($updates, 'training_session_id'))->count();
        $session = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']]);

        $duplicateSelection = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->postJson('/api/v1/calendar/driving-lesson-series/'.$created['series_id'].'/changes/preview', [
                'operation' => 'reschedule', 'updates' => [$updates[0], $updates[0]],
            ]);
        $duplicateSelection->assertUnprocessable();
        $this->assertSame($before, DB::table('training_sessions')->whereIn('id', array_column($updates, 'training_session_id'))->orderBy('id')->pluck('starts_at')->all());

        $preview = $session->postJson('/api/v1/calendar/driving-lesson-series/'.$created['series_id'].'/changes/preview', [
            'operation' => 'reschedule', 'updates' => $updates,
        ]);
        $preview->assertOk()->assertJsonPath('can_confirm', true)->assertJsonPath('eligible_count', 2)->assertJsonPath('blocked_count', 0);
        $this->assertSame($before, DB::table('training_sessions')->whereIn('id', array_column($updates, 'training_session_id'))->orderBy('id')->pluck('starts_at')->all());
        $this->assertSame($claimsBefore, DB::table('calendar_resource_claims')->where('claim_owner_kind', 'training_session')
            ->whereIn('claim_owner_id', array_column($updates, 'training_session_id'))->count());

        $body = ['expected_series_version' => 1, 'updates' => $updates];
        $key = (string) Str::uuid7();
        $first = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/calendar/driving-lesson-series/'.$created['series_id'].'/changes', $body);
        $first->assertOk()->assertJsonPath('updated_count', 2)->assertJsonPath('series_version', 2);
        $replay = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/calendar/driving-lesson-series/'.$created['series_id'].'/changes', $body);
        $replay->assertOk()->assertExactJson($first->json());
        $differentPayload = $updates;
        $differentPayload[0]['starts_at'] = CarbonImmutable::parse($differentPayload[0]['starts_at'])->addMinutes(30)->toIso8601String();
        $differentPayload[0]['ends_at'] = CarbonImmutable::parse($differentPayload[0]['ends_at'])->addMinutes(30)->toIso8601String();
        $reusedKey = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/calendar/driving-lesson-series/'.$created['series_id'].'/changes', ['expected_series_version' => 1, 'updates' => $differentPayload]);
        $reusedKey->assertStatus(409);
        $this->assertSame(2, DB::table('training_sessions')->whereIn('id', array_column($updates, 'training_session_id'))->where('version', 2)->count());
        $this->assertSame(2, DB::table('recurring_driving_lesson_series_events')->where('series_id', $created['series_id'])->where('event_type', 'occurrence_rescheduled')->count());
        $this->assertSame(2, (int) DB::table('recurring_driving_lesson_series')->where('id', $created['series_id'])->value('version'));
    }

    public function test_series_reschedule_rolls_back_all_occurrences_when_any_resource_conflict_appears(): void
    {
        $fixture = $this->fixture();
        $created = $this->createFutureSeries($fixture, 2);
        $lessons = $created['created'];
        app(CalendarDrivingLessonService::class)->create($fixture['actor']['session_id'], [
            'course_enrollment_id' => $fixture['course']['id'],
            'starts_at' => '2027-01-15T12:00:00+01:00',
            'ends_at' => '2027-01-15T13:00:00+01:00',
            'instructor_id' => $fixture['instructor']['id'],
        ], (string) Str::uuid7());
        $updates = [
            ['training_session_id' => $lessons[0]['id'], 'version' => 1, 'starts_at' => '2027-01-08T11:00:00+01:00', 'ends_at' => '2027-01-08T12:00:00+01:00', 'instructor_id' => $fixture['instructor']['id'], 'vehicle_id' => null, 'location_id' => null],
            ['training_session_id' => $lessons[1]['id'], 'version' => 1, 'starts_at' => '2027-01-15T12:00:00+01:00', 'ends_at' => '2027-01-15T13:00:00+01:00', 'instructor_id' => $fixture['instructor']['id'], 'vehicle_id' => null, 'location_id' => null],
        ];
        $preview = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->postJson('/api/v1/calendar/driving-lesson-series/'.$created['series_id'].'/changes/preview', ['operation' => 'reschedule', 'updates' => $updates]);
        $preview->assertOk()->assertJsonPath('can_confirm', false)->assertJsonPath('results.0.eligible', true)->assertJsonPath('results.1.eligible', false);
        $before = DB::table('training_sessions')->whereIn('id', array_column($updates, 'training_session_id'))->orderBy('id')->get(['id', 'starts_at', 'version'])->toArray();
        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lesson-series/'.$created['series_id'].'/changes', ['expected_series_version' => 1, 'updates' => $updates]);
        $response->assertStatus(409);
        $conflictResults = $response->json('results');
        $this->assertCount(2, $conflictResults);
        $this->assertCount(1, array_filter($conflictResults, static fn (array $result): bool => $result['reason'] === 'resource_or_document_conflict'));
        $after = DB::table('training_sessions')->whereIn('id', array_column($updates, 'training_session_id'))->orderBy('id')->get(['id', 'starts_at', 'version'])->toArray();
        $this->assertSame(json_encode($before), json_encode($after));
        $this->assertSame(0, DB::table('recurring_driving_lesson_series_events')->where('series_id', $created['series_id'])->where('event_type', 'occurrence_rescheduled')->count());
    }

    public function test_completed_series_occurrence_is_immutable_and_rolls_back_other_selected_updates(): void
    {
        $fixture = $this->fixture();
        $created = $this->createFutureSeries($fixture, 2);
        $completed = $created['created'][0];
        $sessionId = $fixture['actor']['session_id'];
        Carbon::setTestNow('2027-01-10T12:00:00+01:00');
        try {
            $attendance = app(TrainingSessionService::class)->recordAttendance(
                $sessionId, $completed['id'], 'present', (string) Str::uuid7(), '"v1"',
            );
            app(TrainingSessionService::class)->complete(
                $sessionId, $completed['id'], (string) Str::uuid7(), '"v'.(int) $attendance['session_version'].'"',
            );
        } finally {
            Carbon::setTestNow();
        }

        $planned = $created['created'][1];
        $updates = [
            [
                'training_session_id' => $completed['id'], 'version' => 3,
                'starts_at' => '2027-01-08T11:00:00+01:00', 'ends_at' => '2027-01-08T12:00:00+01:00',
                'instructor_id' => $fixture['instructor']['id'], 'vehicle_id' => null, 'location_id' => null,
            ],
            [
                'training_session_id' => $planned['id'], 'version' => 1,
                'starts_at' => '2027-01-15T11:00:00+01:00', 'ends_at' => '2027-01-15T12:00:00+01:00',
                'instructor_id' => $fixture['instructor']['id'], 'vehicle_id' => null, 'location_id' => null,
            ],
        ];
        $preview = $this->withSession(['auth_session_id' => $sessionId])
            ->postJson('/api/v1/calendar/driving-lesson-series/'.$created['series_id'].'/changes/preview', ['operation' => 'reschedule', 'updates' => $updates]);
        $preview->assertOk()->assertJsonPath('can_confirm', false);
        $previewRows = $preview->json('results');
        $this->assertCount(1, array_filter($previewRows, static fn (array $row): bool => $row['reason'] === 'terminal_or_completed'));
        $beforePlanned = DB::table('training_sessions')->where('id', $planned['id'])->value('starts_at');
        $response = $this->withSession(['auth_session_id' => $sessionId])->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lesson-series/'.$created['series_id'].'/changes', ['expected_series_version' => 1, 'updates' => $updates]);
        $response->assertStatus(409);
        $this->assertSame('completed', DB::table('training_sessions')->where('id', $completed['id'])->value('status'));
        $this->assertSame(3, (int) DB::table('training_sessions')->where('id', $completed['id'])->value('version'));
        $this->assertSame($beforePlanned, DB::table('training_sessions')->where('id', $planned['id'])->value('starts_at'));
        $this->assertSame(1, (int) DB::table('training_sessions')->where('id', $planned['id'])->value('version'));
        $this->assertSame(1, DB::table('training_hour_ledger_entries')->where('training_session_id', $completed['id'])->where('entry_type', 'credit')->count());
    }

    public function test_series_cancellation_requires_reason_and_never_changes_terminal_occurrence_history(): void
    {
        $fixture = $this->fixture();
        $created = $this->createFutureSeries($fixture, 2);
        $first = $created['created'][0];
        $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/training-sessions/'.$first['id'].'/cancel', ['reason' => 'Zmiana planu kursanta'])->assertOk();
        $second = $created['created'][1];
        $updates = [['training_session_id' => $second['id'], 'version' => 1]];
        $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->postJson('/api/v1/calendar/driving-lesson-series/'.$created['series_id'].'/changes/preview', [
                'operation' => 'cancel', 'updates' => $updates,
            ])->assertUnprocessable();
        $preview = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->postJson('/api/v1/calendar/driving-lesson-series/'.$created['series_id'].'/changes/preview', [
                'operation' => 'cancel', 'reason' => 'Zmiana grafiku OSK', 'updates' => $updates,
            ]);
        $preview->assertOk()->assertJsonPath('can_confirm', true);
        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lesson-series/'.$created['series_id'].'/cancellations', [
                'expected_series_version' => 1, 'reason' => 'Zmiana grafiku OSK', 'updates' => $updates,
            ]);
        $response->assertOk()->assertJsonPath('cancelled_count', 1);
        $this->assertSame('cancelled', DB::table('training_sessions')->where('id', $first['id'])->value('status'));
        $this->assertSame('Zmiana planu kursanta', DB::table('training_sessions')->where('id', $first['id'])->value('cancellation_reason'));
        $this->assertSame('cancelled', DB::table('training_sessions')->where('id', $second['id'])->value('status'));
        $this->assertSame('Zmiana grafiku OSK', DB::table('training_sessions')->where('id', $second['id'])->value('cancellation_reason'));
        $this->assertSame(1, DB::table('recurring_driving_lesson_series_events')->where('series_id', $created['series_id'])->where('event_type', 'occurrence_cancelled')->count());
    }

    public function test_series_reschedule_rechecks_course_lifecycle_state_at_preview_and_confirmation(): void
    {
        $fixture = $this->fixture();
        $created = $this->createFutureSeries($fixture, 2);
        app(CourseEnrollmentService::class)->interrupt(
            $fixture['actor']['session_id'], $fixture['course']['id'], 'Przerwa w szkoleniu', (string) Str::uuid7(), '"v1"',
        );
        $lesson = $created['created'][0];
        $updates = [[
            'training_session_id' => $lesson['id'], 'version' => 1,
            'starts_at' => '2027-01-08T11:00:00+01:00', 'ends_at' => '2027-01-08T12:00:00+01:00',
            'instructor_id' => $fixture['instructor']['id'], 'vehicle_id' => null, 'location_id' => null,
        ]];
        $preview = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->postJson('/api/v1/calendar/driving-lesson-series/'.$created['series_id'].'/changes/preview', ['operation' => 'reschedule', 'updates' => $updates]);
        $preview->assertOk()->assertJsonPath('can_confirm', false)->assertJsonPath('results.0.reason', 'course_or_domain_state_conflict');
        $before = DB::table('training_sessions')->where('id', $lesson['id'])->value('starts_at');
        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lesson-series/'.$created['series_id'].'/changes', ['expected_series_version' => 1, 'updates' => $updates]);
        $response->assertStatus(409)->assertJsonPath('results.0.reason', 'course_or_domain_state_conflict');
        $this->assertSame($before, DB::table('training_sessions')->where('id', $lesson['id'])->value('starts_at'));
        $this->assertSame(1, (int) DB::table('training_sessions')->where('id', $lesson['id'])->value('version'));
        $this->assertSame(1, (int) DB::table('recurring_driving_lesson_series')->where('id', $created['series_id'])->value('version'));
    }

    public function test_series_reschedule_rechecks_expired_resource_documents_at_preview_and_confirmation(): void
    {
        $fixture = $this->fixture();
        $created = $this->createFutureSeries($fixture, 2);
        DB::table('staff_documents')->insert([
            'id' => (string) Str::uuid7(), 'organization_id' => $fixture['actor']['organization_id'],
            'staff_profile_id' => $fixture['instructor']['id'], 'document_type' => 'medical_exam',
            'valid_until' => '2027-01-01', 'created_at' => now(), 'created_by_user_id' => $fixture['actor']['user_id'],
        ]);
        $lesson = $created['created'][0];
        $updates = [[
            'training_session_id' => $lesson['id'], 'version' => 1,
            'starts_at' => CarbonImmutable::parse($lesson['starts_at'])->addHour()->toIso8601String(),
            'ends_at' => CarbonImmutable::parse($lesson['ends_at'])->addHour()->toIso8601String(),
            'instructor_id' => $fixture['instructor']['id'], 'vehicle_id' => null, 'location_id' => null,
        ]];
        $preview = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->postJson('/api/v1/calendar/driving-lesson-series/'.$created['series_id'].'/changes/preview', ['operation' => 'reschedule', 'updates' => $updates]);
        $preview->assertOk()->assertJsonPath('can_confirm', false)->assertJsonPath('results.0.document_checks.blocked', true);
        $before = DB::table('training_sessions')->where('id', $lesson['id'])->value('starts_at');
        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lesson-series/'.$created['series_id'].'/changes', ['expected_series_version' => 1, 'updates' => $updates]);
        $response->assertStatus(409)->assertJsonPath('results.0.reason', 'resource_or_document_conflict');
        $this->assertSame($before, DB::table('training_sessions')->where('id', $lesson['id'])->value('starts_at'));
    }

    public function test_series_reschedule_checks_document_expiry_against_the_organization_local_date(): void
    {
        $fixture = $this->fixture();
        DB::table('organizations')->where('id', $fixture['actor']['organization_id'])->update(['timezone' => 'America/Los_Angeles']);
        $payload = $this->payload($fixture, 2);
        $payload['starts_at'] = '2027-01-08T23:00';
        $payload['ends_at'] = '2027-01-08T23:45';
        $created = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/series', $payload)
            ->assertCreated()->json();

        DB::table('staff_documents')->insert([
            'id' => (string) Str::uuid7(), 'organization_id' => $fixture['actor']['organization_id'],
            'staff_profile_id' => $fixture['instructor']['id'], 'document_type' => 'medical_exam',
            'valid_until' => '2027-01-08', 'created_at' => now(), 'created_by_user_id' => $fixture['actor']['user_id'],
        ]);
        $lesson = $created['created'][0];
        $updates = [[
            'training_session_id' => $lesson['id'], 'version' => 1,
            'starts_at' => '2027-01-08T23:10:00-08:00', 'ends_at' => '2027-01-08T23:55:00-08:00',
            'instructor_id' => $fixture['instructor']['id'], 'vehicle_id' => null, 'location_id' => null,
        ]];

        $preview = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->postJson('/api/v1/calendar/driving-lesson-series/'.$created['series_id'].'/changes/preview', [
                'operation' => 'reschedule', 'updates' => $updates,
            ]);
        $preview->assertOk()->assertJsonPath('can_confirm', true)
            ->assertJsonPath('results.0.document_checks.blocked', false)
            ->assertJsonPath('results.0.document_checks.warnings.0.valid_until', '2027-01-08');

        $confirmed = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lesson-series/'.$created['series_id'].'/changes', [
                'expected_series_version' => 1, 'updates' => $updates,
            ]);
        $confirmed->assertOk()->assertJsonPath('updated_count', 1);
        $this->assertSame('2027-01-09T07:10:00+00:00', CarbonImmutable::parse(
            (string) DB::table('training_sessions')->where('id', $lesson['id'])->value('starts_at'),
        )->utc()->toIso8601String());
    }

    public function test_foreign_tenant_cannot_preview_or_confirm_a_series_mutation_even_with_training_session_grants(): void
    {
        $fixture = $this->fixture();
        $created = $this->createFutureSeries($fixture, 2);
        $foreign = FoundationSchema::actor();
        foreach (['training_sessions.view', 'training_sessions.edit', 'training_sessions.cancel'] as $permission) {
            FoundationSchema::grant($foreign['membership_id'], $permission, ['organization']);
        }
        $lesson = $created['created'][0];
        $updates = [[
            'training_session_id' => $lesson['id'], 'version' => 1,
            'starts_at' => '2027-01-08T11:00:00+01:00', 'ends_at' => '2027-01-08T12:00:00+01:00',
            'instructor_id' => $fixture['instructor']['id'], 'vehicle_id' => null, 'location_id' => null,
        ]];

        $preview = $this->withSession(['auth_session_id' => $foreign['session_id']])
            ->postJson('/api/v1/calendar/driving-lesson-series/'.$created['series_id'].'/changes/preview', [
                'operation' => 'reschedule', 'updates' => $updates,
            ]);
        $preview->assertNotFound();

        $confirmation = $this->withSession(['auth_session_id' => $foreign['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lesson-series/'.$created['series_id'].'/changes', [
                'expected_series_version' => 1, 'updates' => $updates,
            ]);
        $confirmation->assertNotFound();
        $this->assertSame(1, (int) DB::table('training_sessions')->where('id', $lesson['id'])->value('version'));
        $this->assertSame(1, (int) DB::table('recurring_driving_lesson_series')->where('id', $created['series_id'])->value('version'));
        $this->assertSame(0, DB::table('recurring_driving_lesson_series_events')->where('series_id', $created['series_id'])->where('event_type', 'occurrence_rescheduled')->count());
    }

    public function test_series_view_and_mutation_remain_default_deny_without_automatic_grants(): void
    {
        $fixture = $this->fixture();
        $created = $this->createFutureSeries($fixture, 2);
        DB::table('membership_permission_scopes')->where('membership_id', $fixture['actor']['membership_id'])->where('permission_code', 'training_sessions.view')->delete();
        DB::table('membership_permissions')->where('membership_id', $fixture['actor']['membership_id'])->where('permission_code', 'training_sessions.view')->delete();
        DB::table('membership_permission_scopes')->where('membership_id', $fixture['actor']['membership_id'])->where('permission_code', 'training_sessions.edit')->delete();
        DB::table('membership_permissions')->where('membership_id', $fixture['actor']['membership_id'])->where('permission_code', 'training_sessions.edit')->delete();
        DB::table('membership_permission_scopes')->where('membership_id', $fixture['actor']['membership_id'])->where('permission_code', 'training_sessions.cancel')->delete();
        DB::table('membership_permissions')->where('membership_id', $fixture['actor']['membership_id'])->where('permission_code', 'training_sessions.cancel')->delete();
        $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->getJson('/api/v1/calendar/driving-lesson-series/'.$created['series_id'])->assertForbidden();
        $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->postJson('/api/v1/calendar/driving-lesson-series/'.$created['series_id'].'/changes/preview', [
                'operation' => 'cancel', 'reason' => 'test', 'updates' => [['training_session_id' => $created['created'][0]['id'], 'version' => 1]],
            ])->assertForbidden();
        $this->assertFalse(DB::table('membership_permissions')->where('membership_id', $fixture['actor']['membership_id'])->where('permission_code', 'training_sessions.view')->exists());
        $this->assertFalse(DB::table('membership_permissions')->where('membership_id', $fixture['actor']['membership_id'])->where('permission_code', 'training_sessions.edit')->exists());
        $this->assertFalse(DB::table('membership_permission_scopes')->where('membership_id', $fixture['actor']['membership_id'])->where('permission_code', 'training_sessions.view')->exists());
        $this->assertFalse(DB::table('membership_permission_scopes')->where('membership_id', $fixture['actor']['membership_id'])->where('permission_code', 'training_sessions.edit')->exists());
        $this->assertFalse(DB::table('membership_permissions')->where('membership_id', $fixture['actor']['membership_id'])->where('permission_code', 'training_sessions.cancel')->exists());
        $this->assertFalse(DB::table('membership_permission_scopes')->where('membership_id', $fixture['actor']['membership_id'])->where('permission_code', 'training_sessions.cancel')->exists());
    }

    public function test_foundation_reset_truncates_immutable_series_membership_before_deleting_sessions(): void
    {
        $fixture = $this->fixture();
        $created = $this->createFutureSeries($fixture, 2);

        $this->assertSame(2, DB::table('recurring_driving_lesson_series_occurrences')
            ->where('organization_id', $fixture['actor']['organization_id'])
            ->where('series_id', $created['series_id'])->count());

        FoundationSchema::reset();

        $this->assertSame(0, DB::table('recurring_driving_lesson_series_occurrences')->count());
        $this->assertSame(0, DB::table('recurring_driving_lesson_series')->count());
        $this->assertSame(0, DB::table('training_sessions')->count());
    }

    public function test_parallel_series_confirmation_with_same_idempotency_key_commits_one_effect(): void
    {
        $fixture = $this->fixture();
        $created = $this->createFutureSeries($fixture, 2);
        $lesson = $created['created'][0];
        $updates = [[
            'training_session_id' => $lesson['id'], 'version' => 1,
            'starts_at' => '2027-01-08T11:00:00+01:00', 'ends_at' => '2027-01-08T12:00:00+01:00',
            'instructor_id' => $fixture['instructor']['id'], 'vehicle_id' => null, 'location_id' => null,
        ]];
        $payload = ['series_id' => $created['series_id'], 'expected_series_version' => 1, 'updates' => $updates];
        $key = (string) Str::uuid7();
        $requestId = (string) Str::uuid7();
        $childFile = tempnam(sys_get_temp_dir(), 'series-idempotency-');
        $this->assertIsString($childFile);
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertIsArray($sockets);
        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid);

        if ($pid === 0) {
            fclose($sockets[0]);
            fread($sockets[1], 1);
            try {
                DB::purge();
                DB::reconnect();
                $result = app(ResourceIdempotency::class)->execute(
                    $fixture['actor']['organization_id'],
                    'calendar.driving_lessons.series_reschedule',
                    $key,
                    $payload,
                    function () use ($fixture, $created, $updates, $requestId): array {
                        $body = app(RecurringDrivingLessonSeriesService::class)->reschedule(
                            $fixture['actor']['session_id'], $created['series_id'], 1, $updates, $requestId,
                        );

                        return ['status' => 200, 'resource_type' => 'training_session_series', 'resource_id' => $created['series_id'], 'body' => $body];
                    },
                );
                file_put_contents($childFile, json_encode(['ok' => true, 'result' => $result], JSON_THROW_ON_ERROR));
                exit(0);
            } catch (\Throwable $exception) {
                file_put_contents($childFile, json_encode(['ok' => false, 'error' => $exception::class.': '.$exception->getMessage()], JSON_THROW_ON_ERROR));
                exit(1);
            }
        }

        fclose($sockets[1]);
        // Forked PDO handles share the inherited socket; reconnect the parent before releasing the child.
        DB::purge();
        DB::reconnect();
        fwrite($sockets[0], '1');
        fclose($sockets[0]);
        $parent = app(ResourceIdempotency::class)->execute(
            $fixture['actor']['organization_id'],
            'calendar.driving_lessons.series_reschedule',
            $key,
            $payload,
            function () use ($fixture, $created, $updates, $requestId): array {
                $body = app(RecurringDrivingLessonSeriesService::class)->reschedule(
                    $fixture['actor']['session_id'], $created['series_id'], 1, $updates, $requestId,
                );

                return ['status' => 200, 'resource_type' => 'training_session_series', 'resource_id' => $created['series_id'], 'body' => $body];
            },
        );
        pcntl_waitpid($pid, $status);
        $child = json_decode((string) file_get_contents($childFile), true, 512, JSON_THROW_ON_ERROR);
        unlink($childFile);
        $this->assertTrue($child['ok'], $child['error'] ?? 'Child idempotent request failed.');
        $this->assertTrue(pcntl_wifexited($status));
        $this->assertSame(0, pcntl_wexitstatus($status));
        $this->assertJsonStringEqualsJsonString(
            json_encode($parent, JSON_THROW_ON_ERROR),
            json_encode($child['result'], JSON_THROW_ON_ERROR),
        );
        $this->assertSame(2, (int) DB::table('training_sessions')->where('id', $lesson['id'])->value('version'));
        $this->assertSame(2, (int) DB::table('recurring_driving_lesson_series')->where('id', $created['series_id'])->value('version'));
        $this->assertSame(1, DB::table('recurring_driving_lesson_series_events')->where('series_id', $created['series_id'])->where('event_type', 'occurrence_rescheduled')->count());
    }

    public function test_series_rejects_stale_series_and_occurrence_versions_before_any_write(): void
    {
        $fixture = $this->fixture();
        $created = $this->createFutureSeries($fixture, 2);
        $lesson = $created['created'][0];
        $updates = [[
            'training_session_id' => $lesson['id'], 'version' => 99,
            'starts_at' => '2027-01-08T11:00:00+01:00', 'ends_at' => '2027-01-08T12:00:00+01:00',
            'instructor_id' => $fixture['instructor']['id'], 'vehicle_id' => null, 'location_id' => null,
        ]];
        $preview = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->postJson('/api/v1/calendar/driving-lesson-series/'.$created['series_id'].'/changes/preview', ['operation' => 'reschedule', 'updates' => $updates]);
        $preview->assertOk()->assertJsonPath('can_confirm', false)->assertJsonPath('results.0.reason', 'stale_version');
        $staleOccurrence = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lesson-series/'.$created['series_id'].'/changes', ['expected_series_version' => 1, 'updates' => $updates]);
        $staleOccurrence->assertStatus(409)->assertJsonPath('results.0.reason', 'stale_version');
        $staleSeries = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lesson-series/'.$created['series_id'].'/changes', [
                'expected_series_version' => 99,
                'updates' => [[...$updates[0], 'version' => 1]],
            ]);
        $staleSeries->assertStatus(409)->assertJsonPath('results.0.reason', 'stale_series_version');
        $this->assertSame(1, (int) DB::table('training_sessions')->where('id', $lesson['id'])->value('version'));
        $this->assertSame(1, (int) DB::table('recurring_driving_lesson_series')->where('id', $created['series_id'])->value('version'));
    }

    /** @return array<string,mixed> */
    private function createFutureSeries(array $fixture, int $weeks): array
    {
        $payload = $this->payload($fixture, $weeks);
        $payload['starts_at'] = '2027-01-08T10:00:00+01:00';
        $payload['ends_at'] = '2027-01-08T11:00:00+01:00';
        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/series', $payload);
        $response->assertCreated();

        return $response->json();
    }

    /** @return array<string,mixed> */
    private function fixture(): array
    {
        $actor = FoundationSchema::actor();
        foreach ([
            'calendar.view', 'calendar.manage.organization',
            'students.view', 'students.create', 'courses.view', 'courses.create',
            'training_sessions.view', 'training_sessions.create', 'training_sessions.edit', 'training_sessions.cancel', 'courses.interrupt',
        ] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $instructor = app(StaffService::class)->create($actor['session_id'], [
            'email' => 'series.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
            'first_name' => 'Jan', 'last_name' => 'Instruktor',
            'staff_type_codes' => ['Instructor'], 'category_ids' => [], 'location_ids' => [],
        ], (string) Str::uuid7());
        $student = app(StudentService::class)->create($actor['session_id'], [
            'first_name' => 'Anna', 'last_name' => 'Nowak', 'pesel' => '02070803628', 'no_pesel' => false,
        ], (string) Str::uuid7());
        $course = app(CourseEnrollmentService::class)->create($actor['session_id'], $student['id'], [
            'training_type' => 'basic', 'driving_category_code' => 'B',
            'pkk_number' => 'PKK-'.str_replace('-', '', (string) Str::uuid7()),
            'started_at' => '2026-09-11T08:00:00+02:00',
            'declared_theory_minutes' => 0, 'declared_practical_minutes' => 0,
            'recognized_external_theory_minutes' => 0, 'recognized_external_practical_minutes' => 0,
            'lead_instructor_id' => $instructor['id'], 'location_id' => null,
        ], (string) Str::uuid7());

        return compact('actor', 'instructor', 'student', 'course');
    }

    /** @return array<string,mixed> */
    private function payload(array $fixture, int $weeks): array
    {
        return [
            'course_enrollment_id' => $fixture['course']['id'],
            'starts_at' => '2026-09-11T10:00:00+02:00',
            'ends_at' => '2026-09-11T11:00:00+02:00',
            'weeks' => $weeks,
            'instructor_id' => $fixture['instructor']['id'],
            'display_name' => 'Jazda cykliczna',
        ];
    }

    public function test_series_resolves_local_wall_time_in_non_warsaw_organization_timezone(): void
    {
        $fixture = $this->fixture();
        DB::table('organizations')->where('id', $fixture['actor']['organization_id'])->update(['timezone' => 'America/Los_Angeles']);
        $payload = $this->payload($fixture, 2);
        $payload['starts_at'] = '2026-09-11T10:00';
        $payload['ends_at'] = '2026-09-11T11:00';

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/series', $payload);
        $response->assertCreated()->assertJsonCount(2, 'created');
        $this->assertSame('2026-09-11T17:00:00+00:00', CarbonImmutable::parse($response->json('created.0.starts_at'))->utc()->toIso8601String());
        $this->assertSame('2026-09-18T17:00:00+00:00', CarbonImmutable::parse($response->json('created.1.starts_at'))->utc()->toIso8601String());
    }
}
