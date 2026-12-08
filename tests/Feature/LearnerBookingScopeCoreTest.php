<?php

namespace Tests\Feature;

use App\Modules\CalendarTraining\AvailabilitySlotService;
use App\Modules\CalendarTraining\LearnerBookingScopeAuthorizer;
use App\Modules\CalendarTraining\TrainingSessionService;
use App\Modules\IdentityTenant\AuthSessionService;
use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\LearningAccess\LearningAccountService;
use App\Modules\ResourcesCore\ResourceDomainException;
use App\Modules\ResourcesCore\StaffService;
use App\Modules\StudentsCourses\CourseEnrollmentService;
use App\Modules\StudentsCourses\StudentService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class LearnerBookingScopeCoreTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FoundationSchema::reset();
    }

    public function test_real_learner_credentials_resolve_own_course_without_staff_access(): void
    {
        $actor = $this->actor();
        $own = $this->course($actor);
        $learner = $this->login($actor, $own['student_id']);

        $this->assertSame([
            'user_id' => $learner['user_id'],
            'organization_id' => $actor['organization_id'],
            'student_id' => $own['student_id'],
            'course_enrollment_id' => $own['id'],
        ], app(LearnerBookingScopeAuthorizer::class)->requireCourse($learner['session_id'], $learner['framework_id'], $own['id']));
        $this->assertFalse(DB::table('organization_memberships')->where('user_id', $learner['user_id'])->exists());
        $this->expectException(AuthorizationException::class);
        app(TenantAuthorizer::class)->activeMembershipForSession($learner['session_id']);
    }

    public function test_foreign_courses_and_unknown_ids_are_indistinguishable(): void
    {
        $actor = $this->actor();
        $own = $this->course($actor);
        $sameSchool = $this->course($actor);
        $otherSchool = $this->course($this->actor());
        $learner = $this->login($actor, $own['student_id']);

        foreach ([$sameSchool['id'], $otherSchool['id'], (string) Str::uuid7()] as $id) {
            $this->assertCourseHidden($learner, $id);
        }

        $this->assertSame($own['id'], app(LearnerBookingScopeAuthorizer::class)
            ->requireCourse($learner['session_id'], $learner['framework_id'], $own['id'])['course_enrollment_id']);
    }

    public function test_course_cancel_immediately_removes_learner_eligibility(): void
    {
        $actor = $this->actor();
        $own = $this->course($actor);
        $learner = $this->login($actor, $own['student_id']);

        app(CourseEnrollmentService::class)->cancel($actor['session_id'], $own['id'], 'Synthetic cancellation', (string) Str::uuid7(), '"v1"');
        $this->assertCourseHidden($learner, $own['id']);
    }

    public function test_staff_session_is_not_learner_context(): void
    {
        $actor = $this->actor();
        $own = $this->course($actor);

        $this->expectException(AuthorizationException::class);
        app(LearnerBookingScopeAuthorizer::class)->requireCourse($actor['session_id'], $actor['session_id'], $own['id']);
    }

    public function test_wrong_framework_session_is_rejected(): void
    {
        $actor = $this->actor();
        $own = $this->course($actor);
        $learner = $this->login($actor, $own['student_id']);

        $this->expectException(AuthenticationException::class);
        app(LearnerBookingScopeAuthorizer::class)->requireCourse($learner['session_id'], 'different-framework-session', $own['id']);
    }

    public function test_revoked_session_is_rejected(): void
    {
        $actor = $this->actor();
        $own = $this->course($actor);
        $learner = $this->login($actor, $own['student_id']);
        app(AuthSessionService::class)->revokeCurrent($learner['session_id']);

        $this->expectException(AuthenticationException::class);
        app(LearnerBookingScopeAuthorizer::class)->requireCourse($learner['session_id'], $learner['framework_id'], $own['id']);
    }

    public function test_course_picker_is_minimal_paginated_and_never_lists_foreign_or_cancelled_courses(): void
    {
        $actor = $this->actor();
        $own = $this->course($actor);
        $second = $this->course($actor, $own['student_id']);
        $cancelled = $this->course($actor, $own['student_id']);
        $this->course($actor);
        $this->course($this->actor());
        $learner = $this->login($actor, $own['student_id']);
        app(CourseEnrollmentService::class)->cancel($actor['session_id'], $cancelled['id'], 'Synthetic cancellation', (string) Str::uuid7(), '"v1"');
        $scope = app(LearnerBookingScopeAuthorizer::class);

        $ids = [$own['id'], $second['id']];
        sort($ids, SORT_STRING);
        $page = $scope->listCourses($learner['session_id'], $learner['framework_id'], null, 1);
        $this->assertSame([$ids[0]], array_column($page['items'], 'id'));
        $this->assertSame($ids[0], $page['next_cursor']);
        $this->assertSame(['id', 'school_name', 'driving_category_code', 'training_type', 'started_at'], array_keys($page['items'][0]));
        $this->assertSame('Synthetic OSK', $page['items'][0]['school_name']);
        $this->assertSame('B', $page['items'][0]['driving_category_code']);
        $this->assertSame('2026-09-11T08:00:00+02:00', $page['items'][0]['started_at']);

        $next = $scope->listCourses($learner['session_id'], $learner['framework_id'], $page['next_cursor'], 1);
        $this->assertSame([$ids[1]], array_column($next['items'], 'id'));
        $this->assertNull($next['next_cursor']);
        $this->assertSame($ids, array_column($scope->listCourses($learner['session_id'], $learner['framework_id'])['items'], 'id'));
    }

    public function test_course_picker_rejects_invalid_page_boundary_and_staff_context(): void
    {
        $actor = $this->actor();
        $own = $this->course($actor);
        $learner = $this->login($actor, $own['student_id']);
        $scope = app(LearnerBookingScopeAuthorizer::class);

        foreach ([[null, 0], [null, 51], ['not-a-uuid', 1]] as [$cursor, $limit]) {
            try {
                $scope->listCourses($learner['session_id'], $learner['framework_id'], $cursor, $limit);
                $this->fail('Invalid page boundary must be rejected.');
            } catch (ResourceDomainException $exception) {
                $this->assertSame(422, $exception->httpStatus);
            }
        }

        $this->expectException(AuthorizationException::class);
        $scope->listCourses($actor['session_id'], $actor['session_id']);
    }

    public function test_revoked_session_cannot_list_courses(): void
    {
        $actor = $this->actor();
        $own = $this->course($actor);
        $learner = $this->login($actor, $own['student_id']);
        app(AuthSessionService::class)->revokeCurrent($learner['session_id']);

        $this->expectException(AuthenticationException::class);
        app(LearnerBookingScopeAuthorizer::class)->listCourses($learner['session_id'], $learner['framework_id']);
    }

    public function test_upcoming_driving_projection_uses_selected_course_current_session_and_warsaw_time(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-24T10:00:00+02:00'));
        try {
            $actor = $this->actor();
            $own = $this->course($actor);
            $second = $this->course($actor, $own['student_id']);
            $foreign = $this->course($actor);
            $learner = $this->login($actor, $own['student_id']);

            $later = $this->planned($actor, $own, '2026-10-26T10:00:00+01:00');
            $first = $this->planned($actor, $own, '2026-10-25T10:00:00+01:00');
            $this->planned($actor, $own, '2026-10-23T10:00:00+02:00');
            $this->planned($actor, $own, '2026-11-25T10:00:00+01:00');
            $this->planned($actor, $own, '2026-10-27T10:00:00+01:00', 'theory');
            $cancelled = $this->planned($actor, $own, '2026-10-28T10:00:00+01:00');
            app(TrainingSessionService::class)->cancel($actor['session_id'], $cancelled, 'Synthetic cancellation', (string) Str::uuid7());
            $otherCourse = $this->planned($actor, $second, '2026-10-29T10:00:00+01:00');
            $this->planned($actor, $foreign, '2026-10-30T10:00:00+01:00');

            app(AvailabilitySlotService::class)->create($actor['session_id'], [
                'instructor_id' => $own['instructor_id'],
                'starts_at' => '2026-10-31T10:00:00+01:00',
                'ends_at' => '2026-10-31T11:00:00+01:00',
            ], (string) Str::uuid7());

            $scope = app(LearnerBookingScopeAuthorizer::class);
            $result = $scope->listUpcomingPracticalSessions($learner['session_id'], $learner['framework_id'], $own['id']);
            $this->assertSame([$first, $later], array_column($result['items'], 'id'));
            $this->assertSame([
                'id' => $first,
                'starts_at' => '2026-10-25T10:00:00+01:00',
                'ends_at' => '2026-10-25T11:00:00+01:00',
                'duration_minutes' => 60,
            ], $result['items'][0]);
            $this->assertFalse($result['truncated']);
            $this->assertSame([$otherCourse], array_column($scope->listUpcomingPracticalSessions($learner['session_id'], $learner['framework_id'], $second['id'])['items'], 'id'));
            $this->assertSame(0, DB::table('training_hour_ledger_entries')->count());

            try {
                $scope->listUpcomingPracticalSessions($learner['session_id'], $learner['framework_id'], $foreign['id']);
                $this->fail('Foreign course schedule must be hidden.');
            } catch (ResourceDomainException $exception) {
                $this->assertSame(404, $exception->httpStatus);
            }
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    /**
     * @param  array{organization_id:string,user_id:string,membership_id:string,session_id:string}  $actor
     * @param  array{id:string,student_id:string,instructor_id:string}  $course
     */
    private function planned(array $actor, array $course, string $start, string $type = 'practical'): string
    {
        $session = app(TrainingSessionService::class)->create($actor['session_id'], $course['id'], [
            'session_type' => $type,
            'instructor_id' => $course['instructor_id'],
            'starts_at' => $start,
            'ends_at' => CarbonImmutable::parse($start)->addHour()->toIso8601String(),
        ], (string) Str::uuid7());

        return (string) $session['id'];
    }

    /** @param array{user_id:string,session_id:string,framework_id:string} $learner */
    private function assertCourseHidden(array $learner, string $courseId): void
    {
        try {
            app(LearnerBookingScopeAuthorizer::class)->requireCourse($learner['session_id'], $learner['framework_id'], $courseId);
        } catch (ResourceDomainException $exception) {
            $this->assertSame('RESOURCE_NOT_FOUND', $exception->machineCode);
            $this->assertSame(404, $exception->httpStatus);

            return;
        }

        $this->fail('Course must be hidden from this learner.');
    }

    /** @return array{organization_id:string,user_id:string,membership_id:string,session_id:string} */
    private function actor(): array
    {
        $actor = FoundationSchema::actor();
        foreach (['students.view', 'students.create', 'courses.view', 'courses.create', 'courses.cancel', 'student_access.create', 'student_access.manage_credentials', 'training_sessions.create', 'training_sessions.cancel', 'calendar.publish_student_slots'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }

        return $actor;
    }

    /**
     * @param  array{organization_id:string,user_id:string,membership_id:string,session_id:string}  $actor
     * @return array{id:string,student_id:string,instructor_id:string}
     */
    private function course(array $actor, ?string $studentId = null): array
    {
        if ($studentId === null) {
            $student = app(StudentService::class)->create($actor['session_id'], [
                'first_name' => 'Anna',
                'last_name' => 'Testowa',
                'no_pesel' => true,
                'birth_date' => '1990-01-01',
            ], (string) Str::uuid7());
            $studentId = (string) $student['id'];
        }
        $instructor = app(StaffService::class)->create($actor['session_id'], [
            'email' => Str::uuid7().'@example.test',
            'first_name' => 'Jan',
            'last_name' => 'Instruktor',
            'staff_type_codes' => ['Instructor'],
            'category_ids' => [],
            'location_ids' => [],
        ], (string) Str::uuid7());
        $course = app(CourseEnrollmentService::class)->create($actor['session_id'], $studentId, [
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
        ], (string) Str::uuid7());

        return ['id' => (string) $course['id'], 'student_id' => $studentId, 'instructor_id' => (string) $instructor['id']];
    }

    /**
     * @param  array{organization_id:string,user_id:string,membership_id:string,session_id:string}  $actor
     * @return array{user_id:string,session_id:string,framework_id:string}
     */
    private function login(array $actor, string $studentId): array
    {
        $identifier = Str::uuid7().'@example.test';
        $password = str_repeat('x', 16);
        app(LearningAccountService::class)->create($actor['session_id'], $studentId, [
            'login_identifier' => $identifier,
            'language_code' => 'pl',
            'initial_password' => $password,
        ], (string) Str::uuid7());
        $auth = app(AuthSessionService::class);
        $credentials = $auth->verifyCredentials($identifier, $password, null);
        $this->assertNull($credentials['organization_membership_id']);
        $frameworkId = (string) Str::uuid7();
        $session = $auth->startSession($credentials['user_id'], null, $frameworkId, null, null);

        return ['user_id' => $credentials['user_id'], 'session_id' => $session['id'], 'framework_id' => $frameworkId];
    }
}
