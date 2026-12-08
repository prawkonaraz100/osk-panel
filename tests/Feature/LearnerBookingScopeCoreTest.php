<?php

namespace Tests\Feature;

use App\Modules\CalendarTraining\LearnerBookingScopeAuthorizer;
use App\Modules\IdentityTenant\AuthSessionService;
use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\LearningAccess\LearningAccountService;
use App\Modules\ResourcesCore\ResourceDomainException;
use App\Modules\ResourcesCore\StaffService;
use App\Modules\StudentsCourses\CourseEnrollmentService;
use App\Modules\StudentsCourses\StudentService;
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
        foreach (['students.view', 'students.create', 'courses.view', 'courses.create', 'courses.cancel', 'student_access.create', 'student_access.manage_credentials'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }

        return $actor;
    }

    /**
     * @param  array{organization_id:string,user_id:string,membership_id:string,session_id:string}  $actor
     * @return array{id:string,student_id:string}
     */
    private function course(array $actor): array
    {
        $student = app(StudentService::class)->create($actor['session_id'], [
            'first_name' => 'Anna',
            'last_name' => 'Testowa',
            'no_pesel' => true,
            'birth_date' => '1990-01-01',
        ], (string) Str::uuid7());
        $instructor = app(StaffService::class)->create($actor['session_id'], [
            'email' => Str::uuid7().'@example.test',
            'first_name' => 'Jan',
            'last_name' => 'Instruktor',
            'staff_type_codes' => ['Instructor'],
            'category_ids' => [],
            'location_ids' => [],
        ], (string) Str::uuid7());
        $course = app(CourseEnrollmentService::class)->create($actor['session_id'], (string) $student['id'], [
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

        return ['id' => (string) $course['id'], 'student_id' => (string) $student['id']];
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
