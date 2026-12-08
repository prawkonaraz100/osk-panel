<?php

namespace App\Modules\CalendarTraining;

use App\Modules\ResourcesCore\ResourceDomainException;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class LearnerBookingScopeAuthorizer
{
    private const MAX_PAGE_SIZE = 50;

    /**
     * Resolve a learner's own active course without granting staff membership.
     * Read-only authority: a future booking command must revalidate under its
     * transaction locks, including on idempotent replay.
     *
     * @return array{user_id:string,organization_id:string,student_id:string,course_enrollment_id:string}
     */
    public function requireCourse(string $sessionId, string $frameworkSessionId, string $courseId): array
    {
        $userId = $this->requireLearnerUser($sessionId, $frameworkSessionId);
        if (! Str::isUuid($courseId)) {
            throw ResourceDomainException::notFound();
        }

        $course = $this->eligibleCourses($userId)
            ->where('c.id', $courseId)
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

    /**
     * Minimal course picker. The cursor is only a sort boundary, never an
     * authorization credential or a tenant selector.
     *
     * @return array{items:list<array{id:string,school_name:string,driving_category_code:string,training_type:string,started_at:string}>,next_cursor:?string}
     */
    public function listCourses(string $sessionId, string $frameworkSessionId, ?string $after = null, int $limit = self::MAX_PAGE_SIZE): array
    {
        $userId = $this->requireLearnerUser($sessionId, $frameworkSessionId);
        if ($limit < 1 || $limit > self::MAX_PAGE_SIZE || ($after !== null && ! Str::isUuid($after))) {
            throw ResourceDomainException::rule('Invalid course page boundary.');
        }

        $query = $this->eligibleCourses($userId)
            ->join('driving_categories as d', 'd.id', '=', 'c.driving_category_id')
            ->select(['c.id', 'o.name as school_name', 'd.code as driving_category_code', 'c.training_type', 'c.started_at'])
            ->distinct();
        if ($after !== null) {
            $query->where('c.id', '>', $after);
        }

        $rows = $query->orderBy('c.id')->limit($limit + 1)->get();
        $items = array_values($rows->take($limit)->map(static fn (\stdClass $row): array => [
            'id' => (string) $row->id,
            'school_name' => (string) $row->school_name,
            'driving_category_code' => (string) $row->driving_category_code,
            'training_type' => (string) $row->training_type,
            'started_at' => CarbonImmutable::parse((string) $row->started_at)->setTimezone('Europe/Warsaw')->toIso8601String(),
        ])->all());

        return [
            'items' => $items,
            'next_cursor' => $rows->count() > $limit ? $items[$limit - 1]['id'] : null,
        ];
    }

    /**
     * Upcoming formal practical sessions only. Staff-only availability and
     * unformalized bookings have no course binding and must not be exposed.
     *
     * @return array{items:list<array{id:string,starts_at:string,ends_at:string,duration_minutes:int}>,truncated:bool}
     */
    public function listUpcomingPracticalSessions(string $sessionId, string $frameworkSessionId, string $courseId): array
    {
        $actor = $this->requireCourse($sessionId, $frameworkSessionId, $courseId);
        $from = CarbonImmutable::now('Europe/Warsaw');
        $to = $from->addDays(30);

        // Repeat current ownership and lifecycle predicates in the projection,
        // rather than querying training sessions solely by a caller-supplied ID.
        $rows = $this->eligibleCourses($actor['user_id'])
            ->join('training_sessions as t', function ($join): void {
                $join->on('t.course_enrollment_id', '=', 'c.id')
                    ->on('t.organization_id', '=', 'c.organization_id');
            })
            ->where('c.id', $actor['course_enrollment_id'])
            ->where('c.organization_id', $actor['organization_id'])
            ->where('c.student_id', $actor['student_id'])
            ->where('t.session_type', 'practical')
            ->where('t.status', 'planned')
            ->where('t.starts_at', '>=', $from->toIso8601String())
            ->where('t.starts_at', '<', $to->toIso8601String())
            ->select(['t.id', 't.starts_at', 't.ends_at', 't.duration_minutes'])
            ->distinct()
            ->orderBy('t.starts_at')
            ->orderBy('t.id')
            ->limit(101)
            ->get();

        return [
            'items' => array_values($rows->take(100)->map(static fn (\stdClass $row): array => [
                'id' => (string) $row->id,
                'starts_at' => CarbonImmutable::parse((string) $row->starts_at)->setTimezone('Europe/Warsaw')->toIso8601String(),
                'ends_at' => CarbonImmutable::parse((string) $row->ends_at)->setTimezone('Europe/Warsaw')->toIso8601String(),
                'duration_minutes' => (int) $row->duration_minutes,
            ])->all()),
            'truncated' => $rows->count() > 100,
        ];
    }

    private function requireLearnerUser(string $sessionId, string $frameworkSessionId): string
    {
        if (! Str::isUuid($sessionId)) {
            throw new AuthenticationException('Authenticated learner session required.');
        }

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

        return $userId;
    }

    private function eligibleCourses(string $userId): Builder
    {
        return DB::table('course_enrollments as c')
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
            ->where('a.user_id', $userId)
            ->where('a.status', 'active')
            ->where('o.status', 'active')
            ->whereNull('i.revoked_at')
            ->whereNull('s.archived_at')
            ->whereNull('c.completed_at')
            ->whereNull('c.interrupted_at')
            ->whereNull('c.cancelled_at');
    }
}
