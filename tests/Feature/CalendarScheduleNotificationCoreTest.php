<?php

namespace Tests\Feature;

use App\Modules\CalendarTraining\CalendarScheduleNotificationProjector;
use App\Modules\CalendarTraining\TrainingSessionService;
use App\Modules\ResourcesCore\StaffService;
use App\Modules\StudentsCourses\CourseEnrollmentService;
use App\Modules\StudentsCourses\StudentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class CalendarScheduleNotificationCoreTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FoundationSchema::reset();
        config(['calendar_schedule_notifications.enabled' => true]);
    }

    public function test_office_reschedule_reassignment_and_cancellation_notify_only_opted_in_active_instructors(): void
    {
        $fixture = $this->fixture();
        $firstMembership = $this->linkInstructor($fixture['actor'], $fixture['instructor']['id']);
        $secondInstructor = $this->createInstructor($fixture['actor'], 'Maria', 'Nowak');
        $secondMembership = $this->linkInstructor($fixture['actor'], $secondInstructor['id']);
        $this->setSchedulePreference($fixture['actor']['organization_id'], $firstMembership, true);
        $this->setSchedulePreference($fixture['actor']['organization_id'], $secondMembership, true);
        $foreign = FoundationSchema::actor();
        $foreignInstructor = $this->createInstructor($foreign, 'Obcy', 'Instruktor');
        $foreignMembership = $this->linkInstructor($foreign, $foreignInstructor['id']);
        $this->setSchedulePreference($foreign['organization_id'], $foreignMembership, true);

        $session = $this->training()->create(
            $fixture['actor']['session_id'],
            $fixture['course']['id'],
            $this->practicalPayload($fixture['instructor']['id']),
            (string) Str::uuid7(),
        );

        // New sessions are visible in the calendar; this notice slice is only
        // for office changes to an existing planned practical lesson.
        $this->assertSame(0, $this->scheduleNoticeCount($fixture['actor']['organization_id']));

        $firstRequestId = (string) Str::uuid7();
        $rescheduled = $this->training()->update(
            $fixture['actor']['session_id'],
            $session['id'],
            ['starts_at' => '2026-09-11T11:00:00+02:00', 'ends_at' => '2026-09-11T12:00:00+02:00'],
            $firstRequestId,
            '"v1"',
            true,
        );

        $this->assertSame(2, $rescheduled['version']);
        $this->assertSame(1, $this->scheduleNoticeCount($fixture['actor']['organization_id']));
        $firstNotice = DB::table('notifications')
            ->where('organization_id', $fixture['actor']['organization_id'])
            ->where('type', CalendarScheduleNotificationProjector::TYPE)
            ->firstOrFail();
        $this->assertSame($firstMembership, (string) $firstNotice->organization_membership_id);
        $firstPayload = json_decode((string) $firstNotice->payload, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('updated', $firstPayload['change_kind']);
        $this->assertSame($session['id'], $firstPayload['training_session_id']);
        $this->assertSame(['message', 'training_session_id', 'starts_at', 'ends_at', 'change_kind'], array_keys($firstPayload));
        $this->assertArrayNotHasKey('student_id', $firstPayload);
        $this->assertArrayNotHasKey('course_enrollment_id', $firstPayload);
        $sourceEvent = DB::table('domain_events')->where('request_id', $firstRequestId)->firstOrFail();
        $currentSession = DB::table('training_sessions')->where('id', $session['id'])->firstOrFail();
        DB::transaction(fn () => app(CalendarScheduleNotificationProjector::class)->project(
            $fixture['actor']['organization_id'],
            (string) $sourceEvent->id,
            $firstRequestId,
            $session['id'],
            $currentSession,
            $currentSession,
            ['starts_at'],
        ));
        $this->assertSame(1, $this->scheduleNoticeCount($fixture['actor']['organization_id']));
        $this->assertSame(0, DB::table('notifications')->where('organization_membership_id', $foreignMembership)->count());

        $reassignmentRequestId = (string) Str::uuid7();
        $reassigned = $this->training()->update(
            $fixture['actor']['session_id'],
            $session['id'],
            ['instructor_id' => $secondInstructor['id']],
            $reassignmentRequestId,
            '"v2"',
            true,
        );
        $this->assertSame(3, $reassigned['version']);
        $this->assertSame(3, $this->scheduleNoticeCount($fixture['actor']['organization_id']));

        $notices = DB::table('notifications')
            ->where('organization_id', $fixture['actor']['organization_id'])
            ->where('type', CalendarScheduleNotificationProjector::TYPE)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
        $reassignmentEvent = DB::table('domain_events')->where('request_id', $reassignmentRequestId)->firstOrFail();
        $reassignmentNotices = DB::table('notifications')
            ->where('organization_id', $fixture['actor']['organization_id'])
            ->where('type', CalendarScheduleNotificationProjector::TYPE)
            ->where('source_event_id', $reassignmentEvent->id)
            ->get();
        $reassignmentKinds = $reassignmentNotices->mapWithKeys(fn ($row): array => [
            (string) $row->organization_membership_id => (string) json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['change_kind'],
        ])->all();
        $this->assertSame([
            $firstMembership => 'reassigned_from',
            $secondMembership => 'reassigned_to',
        ], $reassignmentKinds);

        $cancelRequestId = (string) Str::uuid7();
        $this->training()->cancel(
            $fixture['actor']['session_id'],
            $session['id'],
            'Zmiana planu jazd',
            $cancelRequestId,
            true,
        );

        $this->assertSame(4, $this->scheduleNoticeCount($fixture['actor']['organization_id']));
        $cancelEvent = DB::table('domain_events')->where('request_id', $cancelRequestId)->firstOrFail();
        $lastNotice = DB::table('notifications')
            ->where('organization_id', $fixture['actor']['organization_id'])
            ->where('type', CalendarScheduleNotificationProjector::TYPE)
            ->where('source_event_id', $cancelEvent->id)
            ->firstOrFail();
        $this->assertSame($secondMembership, (string) $lastNotice->organization_membership_id);
        $this->assertSame('cancelled', json_decode((string) $lastNotice->payload, true, 512, JSON_THROW_ON_ERROR)['change_kind']);
        $this->assertSame(
            4,
            DB::table('notifications')
                ->where('type', CalendarScheduleNotificationProjector::TYPE)
                ->where('organization_id', $fixture['actor']['organization_id'])
                ->whereNotNull('source_event_id')
                ->count(),
        );
    }

    public function test_schedule_notices_require_global_enablement_and_explicit_membership_opt_in(): void
    {
        $fixture = $this->fixture();
        $membership = $this->linkInstructor($fixture['actor'], $fixture['instructor']['id']);
        $this->setSchedulePreference($fixture['actor']['organization_id'], $membership, true);
        $session = $this->training()->create(
            $fixture['actor']['session_id'],
            $fixture['course']['id'],
            $this->practicalPayload($fixture['instructor']['id']),
            (string) Str::uuid7(),
        );

        config(['calendar_schedule_notifications.enabled' => false]);
        $this->training()->update(
            $fixture['actor']['session_id'],
            $session['id'],
            ['starts_at' => '2026-09-11T11:00:00+02:00', 'ends_at' => '2026-09-11T12:00:00+02:00'],
            (string) Str::uuid7(),
            '"v1"',
            true,
        );
        $this->assertSame(0, $this->scheduleNoticeCount($fixture['actor']['organization_id']));

        config(['calendar_schedule_notifications.enabled' => true]);
        $this->setSchedulePreference($fixture['actor']['organization_id'], $membership, false);
        $this->training()->update(
            $fixture['actor']['session_id'],
            $session['id'],
            ['starts_at' => '2026-09-11T12:00:00+02:00', 'ends_at' => '2026-09-11T13:00:00+02:00'],
            (string) Str::uuid7(),
            '"v2"',
            true,
        );
        $this->assertSame(0, $this->scheduleNoticeCount($fixture['actor']['organization_id']));
    }

    public function test_theory_sessions_do_not_create_schedule_notices(): void
    {
        $fixture = $this->fixture();
        $membership = $this->linkInstructor($fixture['actor'], $fixture['instructor']['id']);
        $this->setSchedulePreference($fixture['actor']['organization_id'], $membership, true);

        $theory = $this->training()->create(
            $fixture['actor']['session_id'],
            $fixture['course']['id'],
            [
                ...$this->practicalPayload($fixture['instructor']['id']),
                'session_type' => 'theory',
            ],
            (string) Str::uuid7(),
        );

        $this->training()->update(
            $fixture['actor']['session_id'],
            $theory['id'],
            ['starts_at' => '2026-09-11T11:00:00+02:00', 'ends_at' => '2026-09-11T12:00:00+02:00'],
            (string) Str::uuid7(),
            '"v1"',
            true,
        );

        $this->assertSame(0, $this->scheduleNoticeCount($fixture['actor']['organization_id']));
    }

    /**
     * @return array{actor:array{organization_id:string,user_id:string,membership_id:string,session_id:string},instructor:array<string,mixed>,student:array<string,mixed>,course:array<string,mixed>}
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

        $instructor = $this->createInstructor($actor, 'Jan', 'Instruktor');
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

    /** @param array{organization_id:string,user_id:string,membership_id:string,session_id:string} $actor */
    private function createInstructor(array $actor, string $firstName, string $lastName): array
    {
        return app(StaffService::class)->create(
            $actor['session_id'],
            [
                'email' => 'training.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
                'first_name' => $firstName,
                'last_name' => $lastName,
                'staff_type_codes' => ['Instructor'],
                'category_ids' => [],
                'location_ids' => [],
            ],
            (string) Str::uuid7(),
        );
    }

    /** @param array{organization_id:string,user_id:string,membership_id:string,session_id:string} $actor */
    private function linkInstructor(array $actor, string $staffProfileId): string
    {
        $membershipId = FoundationSchema::member($actor['organization_id']);
        DB::table('staff_membership_links')->insert([
            'id' => (string) Str::uuid7(),
            'organization_id' => $actor['organization_id'],
            'staff_profile_id' => $staffProfileId,
            'organization_membership_id' => $membershipId,
            'linked_at' => now(),
            'linked_by_user_id' => $actor['user_id'],
        ]);

        return $membershipId;
    }

    private function setSchedulePreference(string $organizationId, string $membershipId, bool $enabled): void
    {
        $settings = DB::table('organization_settings')->where('organization_id', $organizationId)->firstOrFail();
        $preferences = json_decode((string) ($settings->preferences ?? '{}'), true, 512, JSON_THROW_ON_ERROR);
        $preferences['instructor_notifications'][$membershipId] = [
            'booked' => true,
            'cancelled' => true,
            'reminder' => true,
            'schedule_changed' => $enabled,
        ];
        DB::table('organization_settings')->where('organization_id', $organizationId)->update([
            'preferences' => json_encode($preferences, JSON_THROW_ON_ERROR),
        ]);
    }

    /** @return array<string,mixed> */
    private function practicalPayload(string $instructorId): array
    {
        return [
            'session_type' => 'practical',
            'starts_at' => '2026-09-11T10:00:00+02:00',
            'ends_at' => '2026-09-11T11:00:00+02:00',
            'instructor_id' => $instructorId,
            'vehicle_id' => null,
            'location_id' => null,
        ];
    }

    private function scheduleNoticeCount(string $organizationId): int
    {
        return (int) DB::table('notifications')
            ->where('organization_id', $organizationId)
            ->where('type', CalendarScheduleNotificationProjector::TYPE)
            ->count();
    }

    private function training(): TrainingSessionService
    {
        return app(TrainingSessionService::class);
    }
}
