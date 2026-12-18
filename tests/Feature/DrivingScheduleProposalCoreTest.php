<?php

namespace Tests\Feature;

use App\Modules\CalendarTraining\CalendarDrivingLessonService;
use App\Modules\ResourcesCore\StaffService;
use App\Modules\StudentsCourses\CourseEnrollmentService;
use App\Modules\StudentsCourses\StudentService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class DrivingScheduleProposalCoreTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FoundationSchema::reset();
    }

    public function test_preview_returns_free_and_conflicted_options_without_writing_lessons_or_claims(): void
    {
        $fixture = $this->fixture();
        $this->saveTemplate($fixture, [[
            'day' => 5, 'start' => '08:00', 'end' => '12:00',
        ]]);
        app(CalendarDrivingLessonService::class)->create($fixture['actor']['session_id'], [
            'course_enrollment_id' => $fixture['course']['id'],
            'starts_at' => '2026-09-11T09:00:00+02:00',
            'ends_at' => '2026-09-11T10:00:00+02:00',
            'instructor_id' => $fixture['instructor']['id'],
        ], (string) Str::uuid7());

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->postJson('/api/v1/calendar/driving-schedule-proposals/preview', $this->payload($fixture));

        $response->assertOk()
            ->assertJsonPath('available_count', 3)
            ->assertJsonPath('conflict_count', 1);
        $candidates = $response->json('candidates');
        $this->assertCount(4, $candidates);
        $this->assertFalse($candidates[1]['available']);
        $this->assertContains('student', array_column($candidates[1]['conflicts'], 'resource'));
        $this->assertContains('instructor', array_column($candidates[1]['conflicts'], 'resource'));
        $this->assertSame(1, DB::table('training_sessions')->count());
        $this->assertSame(2, DB::table('calendar_resource_claims')->count());
        $this->assertNotEmpty($response->json('proposal_token'));
    }

    public function test_preview_uses_the_non_warsaw_organizations_local_weekly_window(): void
    {
        $fixture = $this->fixture();
        DB::table('organizations')->where('id', $fixture['actor']['organization_id'])->update([
            'timezone' => 'America/Los_Angeles',
        ]);
        $this->saveTemplate($fixture, [[
            'day' => 5, 'start' => '08:00', 'end' => '12:00',
        ]]);

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->postJson('/api/v1/calendar/driving-schedule-proposals/preview', $this->payload($fixture));

        $response->assertOk()->assertJsonPath('available_count', 4);
        $candidate = $response->json('candidates.0');
        $this->assertSame('2026-09-11T08:00:00-07:00', $candidate['starts_at']);
        $this->assertSame('2026-09-11T09:00:00-07:00', $candidate['ends_at']);
    }

    public function test_only_explicit_acceptance_saves_selected_proposals_atomically(): void
    {
        $fixture = $this->fixture();
        $this->saveTemplate($fixture, [[
            'day' => 5, 'start' => '08:00', 'end' => '12:00',
        ]]);
        $preview = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->postJson('/api/v1/calendar/driving-schedule-proposals/preview', $this->payload($fixture));
        $preview->assertOk();
        $candidates = $preview->json('candidates');
        $this->assertSame(0, DB::table('training_sessions')->count());

        $accepted = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-schedule-proposals/accept', [
                'proposal_token' => $preview->json('proposal_token'),
                'candidate_ids' => [$candidates[0]['id'], $candidates[2]['id']],
            ]);

        $accepted->assertCreated()->assertJsonPath('created_count', 2)->assertJsonCount(2, 'created');
        $this->assertSame(2, DB::table('training_sessions')->count());
        $this->assertSame(4, DB::table('calendar_resource_claims')->count());
    }

    public function test_acceptance_revalidates_conflicts_and_rolls_back_every_selected_lesson(): void
    {
        $fixture = $this->fixture();
        $this->saveTemplate($fixture, [[
            'day' => 5, 'start' => '08:00', 'end' => '12:00',
        ]]);
        $preview = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->postJson('/api/v1/calendar/driving-schedule-proposals/preview', $this->payload($fixture));
        $preview->assertOk();
        $candidates = $preview->json('candidates');

        app(CalendarDrivingLessonService::class)->create($fixture['actor']['session_id'], [
            'course_enrollment_id' => $fixture['course']['id'],
            'starts_at' => $candidates[0]['starts_at'],
            'ends_at' => $candidates[0]['ends_at'],
            'instructor_id' => $fixture['instructor']['id'],
        ], (string) Str::uuid7());

        $accepted = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-schedule-proposals/accept', [
                'proposal_token' => $preview->json('proposal_token'),
                'candidate_ids' => [$candidates[0]['id'], $candidates[2]['id']],
            ]);

        $accepted->assertStatus(409);
        $this->assertSame(1, DB::table('training_sessions')->count());
        $this->assertSame(2, DB::table('calendar_resource_claims')->count());
    }

    public function test_proposal_preview_requires_training_session_create_permission(): void
    {
        $fixture = $this->fixture();
        $this->saveTemplate($fixture, [['day' => 5, 'start' => '08:00', 'end' => '12:00']]);
        DB::table('membership_permission_scopes')
            ->where('membership_id', $fixture['actor']['membership_id'])
            ->where('permission_code', 'training_sessions.create')->delete();
        DB::table('membership_permissions')
            ->where('membership_id', $fixture['actor']['membership_id'])
            ->where('permission_code', 'training_sessions.create')->delete();

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->postJson('/api/v1/calendar/driving-schedule-proposals/preview', $this->payload($fixture));

        $response->assertForbidden();
        $this->assertSame(0, DB::table('training_sessions')->count());
    }

    public function test_acceptance_rejects_overlapping_selected_candidates_and_invalid_tokens(): void
    {
        $fixture = $this->fixture();
        $this->saveTemplate($fixture, [['day' => 5, 'start' => '08:00', 'end' => '12:00']]);
        $payload = $this->payload($fixture);
        $payload['step_minutes'] = 30;
        $preview = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->postJson('/api/v1/calendar/driving-schedule-proposals/preview', $payload);
        $preview->assertOk();
        $candidates = $preview->json('candidates');

        $overlap = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-schedule-proposals/accept', [
                'proposal_token' => $preview->json('proposal_token'),
                'candidate_ids' => [$candidates[0]['id'], $candidates[1]['id']],
            ]);
        $overlap->assertUnprocessable();
        $invalid = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-schedule-proposals/accept', [
                'proposal_token' => 'not-a-valid-token',
                'candidate_ids' => [$candidates[0]['id']],
            ]);
        $invalid->assertUnprocessable();
        $this->assertSame(0, DB::table('training_sessions')->count());
    }

    /** @return array<string,mixed> */
    private function fixture(): array
    {
        $actor = FoundationSchema::actor();
        foreach ([
            'students.view', 'students.create', 'courses.view', 'courses.create',
            'training_sessions.view', 'training_sessions.create', 'training_sessions.edit', 'training_sessions.cancel',
        ] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $instructor = app(StaffService::class)->create($actor['session_id'], [
            'email' => 'proposal.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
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

    private function saveTemplate(array $fixture, array $intervals): void
    {
        DB::table('organization_settings')->where('organization_id', $fixture['actor']['organization_id'])
            ->update([
                'preferences' => json_encode([
                    'instructor_weekly_templates' => [
                        $fixture['instructor']['id'] => $intervals,
                    ],
                ], JSON_THROW_ON_ERROR),
            ]);
    }

    /** @return array<string,mixed> */
    private function payload(array $fixture): array
    {
        return [
            'course_enrollment_id' => $fixture['course']['id'],
            'instructor_id' => $fixture['instructor']['id'],
            'from' => '2026-09-11',
            'to' => '2026-09-11',
            'duration_minutes' => 60,
            'step_minutes' => 60,
        ];
    }


    public function test_proposal_generator_skips_dst_transition_windows_and_keeps_following_local_sunday_slots(): void
    {
        $fixture = $this->fixture();
        DB::table('organizations')->where('id', $fixture['actor']['organization_id'])->update([
            'timezone' => 'America/Los_Angeles',
        ]);
        $this->saveTemplate($fixture, [[
            'day' => 7, 'start' => '01:00', 'end' => '04:00',
        ]]);

        foreach ([
            [
                'from' => '2026-11-01',
                'to' => '2026-11-08',
                'local_date' => '2026-11-08',
                'utc_starts' => [
                    '2026-11-08T09:00:00+00:00',
                    '2026-11-08T10:00:00+00:00',
                    '2026-11-08T11:00:00+00:00',
                ],
            ],
            [
                'from' => '2027-03-14',
                'to' => '2027-03-21',
                'local_date' => '2027-03-21',
                'utc_starts' => [
                    '2027-03-21T08:00:00+00:00',
                    '2027-03-21T09:00:00+00:00',
                    '2027-03-21T10:00:00+00:00',
                ],
            ],
        ] as $case) {
            $payload = $this->payload($fixture);
            $payload['from'] = $case['from'];
            $payload['to'] = $case['to'];

            $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
                ->postJson('/api/v1/calendar/driving-schedule-proposals/preview', $payload);

            $response->assertOk()->assertJsonPath('available_count', 3)->assertJsonPath('conflict_count', 0);
            $candidates = $response->json('candidates');
            $this->assertCount(3, $candidates);
            $this->assertSame(
                $case['utc_starts'],
                array_map(
                    static fn (array $candidate): string => CarbonImmutable::parse($candidate['starts_at'])->utc()->toIso8601String(),
                    $candidates,
                ),
            );
            $this->assertSame(
                [$case['local_date'], $case['local_date'], $case['local_date']],
                array_map(
                    static fn (array $candidate): string => CarbonImmutable::parse($candidate['starts_at'])
                        ->setTimezone('America/Los_Angeles')
                        ->format('Y-m-d'),
                    $candidates,
                ),
            );
            $this->assertSame(0, DB::table('training_sessions')->count());
            $this->assertSame(0, DB::table('calendar_resource_claims')->count());
        }
    }

    public function test_proposal_candidates_follow_non_warsaw_organization_wall_time(): void
    {
        $fixture = $this->fixture();
        DB::table('organizations')->where('id', $fixture['actor']['organization_id'])->update(['timezone' => 'America/Los_Angeles']);
        $this->saveTemplate($fixture, [['day' => 5, 'start' => '08:00', 'end' => '10:00']]);
        $preview = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->postJson('/api/v1/calendar/driving-schedule-proposals/preview', $this->payload($fixture));
        $preview->assertOk();
        $this->assertSame('2026-09-11T15:00:00+00:00', CarbonImmutable::parse($preview->json('candidates.0.starts_at'))->utc()->toIso8601String());
    }
}
