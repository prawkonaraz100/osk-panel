<?php

namespace App\Modules\CalendarTraining;

use App\Modules\ResourcesCore\ResourceDomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\DB;

final class LearnerBookingScopeAuthorizer
{
    /**
     * Resolve a learner's own active course without granting staff membership.
     * Read-only authority: a future booking command must revalidate under its
     * transaction locks, including on idempotent replay.
     *
     * @return array{user_id:string,organization_id:string,student_id:string,course_enrollment_id:string}
     */
    public function requireCourse(string $sessionId, string $frameworkSessionId, string $courseId): array
    {
        $session = DB::table('auth_sessions as s')
            ->join('users as u', 'u.id', '=', 's.user_id')
            ->where('s.id', $sessionId)
            ->whereNull('s.revoked_at')
            ->where('u.status', 'active')
            ->first(['s.user_id', 's.organization_membership_id', 's.token_or_framework_session_hash']);

        if ($session === null || $frameworkSessionId === ''
            || ! hash_equals((string) $session->token_or_framework_session_hash, hash('sha256', $frameworkSessionId))) {
            throw new AuthenticationException('Authenticated learner session required.');
        }

        $userId = (string) $session->user_id;
        if ($session->organization_membership_id !== null
            || DB::table('organization_memberships')->where('user_id', $userId)->where('status', 'active')->exists()) {
            throw new AuthorizationException('Dedicated learner context required.');
        }

        $course = DB::table('course_enrollments as c')
            ->join('students as s', function ($join): void {
                $join->on('s.id', '=', 'c.student_id')
                    ->on('s.organization_id', '=', 'c.organization_id');
            })
            ->join('organizations as o', 'o.id', '=', 'c.organization_id')
            ->join('student_learning_accounts as a', function ($join): void {
                $join->on('a.student_id', '=', 's.id')
                    ->on('a.organization_id', '=', 's.organization_id');
            })
            ->join('auth_login_identifiers as i', function ($join): void {
                $join->on('i.id', '=', 'a.auth_login_identifier_id')
                    ->on('i.user_id', '=', 'a.user_id');
            })
            ->where('c.id', $courseId)
            ->where('a.user_id', $userId)
            ->where('a.status', 'active')
            ->where('o.status', 'active')
            ->whereNull('i.revoked_at')
            ->whereNull('s.archived_at')
            ->whereNull('c.completed_at')
            ->whereNull('c.interrupted_at')
            ->whereNull('c.cancelled_at')
            ->first(['c.id as course_enrollment_id', 'c.organization_id', 'c.student_id']);

        if ($course === null) {
            throw ResourceDomainException::notFound();
        }

        return [
            'user_id' => $userId,
            'organization_id' => (string) $course->organization_id,
            'student_id' => (string) $course->student_id,
            'course_enrollment_id' => (string) $course->course_enrollment_id,
        ];
    }
}
