<?php

namespace App\Modules\CommerceDashboard;

use App\Modules\CalendarTraining\TrainingSessionScopeAuthorizer;
use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\StudentsCourses\StudentCourseScopeAuthorizer;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class CourseAttentionProjection
{
    private const PERMISSIONS = ['students.view', 'courses.view', 'exams.view', 'training_sessions.view'];

    public function __construct(
        private readonly TenantAuthorizer $tenantAuthorizer,
        private readonly StudentCourseScopeAuthorizer $studentScope,
        private readonly TrainingSessionScopeAuthorizer $trainingScope,
    ) {}

    /** @return array<string,mixed>|null Null means the complete domain is not authorized. */
    public function get(string $sessionId, string $organizationId, CarbonImmutable $asOf): ?array
    {
        $membership = $this->tenantAuthorizer->activeMembershipForSession($sessionId);
        if (! hash_equals($organizationId, $membership['organization_id'])) {
            throw new AuthorizationException('Dashboard organization context changed.');
        }

        foreach (self::PERMISSIONS as $permission) {
            if ($this->tenantAuthorizer->grantedScopes($membership['id'], $permission) === []) {
                return null;
            }
        }

        try {
            $studentVisibility = $this->studentScope->visibility($sessionId, 'students.view');
            $courseVisibility = $this->studentScope->visibility($sessionId, 'courses.view');
            $examVisibility = $this->studentScope->visibility($sessionId, 'exams.view');
            $sessionStudentIds = $this->trainingScope->reportStudentIds($sessionId);
        } catch (AuthorizationException) {
            return null;
        }

        $scopes = [];
        foreach ([$studentVisibility, $courseVisibility, $examVisibility] as $visibility) {
            if (! $visibility['unrestricted']) {
                $scopes[] = $visibility['student_ids'];
            }
        }
        if ($sessionStudentIds !== null) {
            $scopes[] = $sessionStudentIds;
        }

        $studentIds = $scopes === [] ? null : array_values(array_intersect(...$scopes));
        $timezone = (string) DB::table('organizations')->where('id', $organizationId)->value('timezone');
        $unavailable = [
            'no_upcoming_practical_lesson' => $this->unavailableMetric(),
            'unfinished_past_sessions' => $this->unavailableMetric(),
            'no_confirmed_attendance' => $this->unavailableMetric(),
            'exam_requirements_outstanding' => $this->unavailableMetric(),
            'exam_evidence_unavailable' => $this->unavailableMetric(),
            'requirements_profile_needs_review' => $this->unavailableMetric(),
        ];

        $requiredColumns = [
            'course_enrollments' => ['id', 'organization_id', 'student_id', 'completed_at', 'interrupted_at', 'cancelled_at', 'requirements_revision'],
            'students' => ['id', 'organization_id', 'archived_at'],
            'training_sessions' => ['id', 'organization_id', 'course_enrollment_id', 'session_type', 'starts_at', 'ends_at', 'status', 'cancelled_at'],
            'training_session_attendance' => ['organization_id', 'training_session_id', 'course_enrollment_id', 'student_id', 'status', 'confirmed_at', 'confirmed_by_user_id'],
            'training_requirement_profiles' => ['organization_id', 'course_enrollment_id', 'requirements_revision', 'rule_set_version', 'superseded_at', 'internal_theory_exam_required', 'internal_practical_exam_required'],
            'training_requirement_rule_sets' => ['version'],
            'internal_exam_attempts' => ['id', 'organization_id', 'course_enrollment_id', 'exam_part', 'status', 'invalidated_at', 'technical_aborted_at'],
            'internal_exam_results' => ['organization_id', 'internal_exam_attempt_id', 'passed'],
        ];

        foreach ($requiredColumns as $table => $columns) {
            if (! Schema::hasColumns($table, $columns)) {
                return [
                    'available' => false,
                    'as_of' => $asOf->toIso8601String(),
                    'timezone' => $timezone,
                    'metrics' => $unavailable,
                ];
            }
        }

        try {
            $active = $this->activeCourses($organizationId, $studentIds);
            $futurePractical = DB::table('training_sessions as ts')
                ->whereColumn('ts.course_enrollment_id', 'c.id')
                ->whereColumn('ts.organization_id', 'c.organization_id')
                ->where('ts.session_type', 'practical')
                ->where('ts.status', 'planned')
                ->whereNull('ts.cancelled_at')
                ->where('ts.starts_at', '>=', $asOf->toIso8601String());

            $pastPlanned = DB::table('training_sessions as ts')
                ->whereColumn('ts.course_enrollment_id', 'c.id')
                ->whereColumn('ts.organization_id', 'c.organization_id')
                ->where('ts.status', 'planned')
                ->whereNull('ts.cancelled_at')
                ->where('ts.ends_at', '<=', $asOf->toDateTimeString());

            $confirmedAttendance = DB::table('training_sessions as ts')
                ->join('training_session_attendance as a', function ($join): void {
                    $join->on('a.organization_id', '=', 'ts.organization_id')
                        ->on('a.training_session_id', '=', 'ts.id')
                        ->on('a.course_enrollment_id', '=', 'ts.course_enrollment_id');
                })
                ->whereColumn('ts.course_enrollment_id', 'c.id')
                ->whereColumn('ts.organization_id', 'c.organization_id')
                ->where('ts.status', 'completed')
                ->whereNotNull('ts.completed_at')
                ->where('ts.completed_at', '<=', $asOf->toIso8601String())
                ->whereColumn('a.student_id', 'c.student_id')
                ->where('a.status', 'present')
                ->whereNotNull('a.confirmed_at')
                ->whereNotNull('a.confirmed_by_user_id');

            $metrics = [
                'no_upcoming_practical_lesson' => $this->availableMetric(
                    (clone $active)->whereNotExists($futurePractical)->count('c.id'),
                ),
                'unfinished_past_sessions' => $this->availableMetric(
                    (clone $active)->whereExists($pastPlanned)->count('c.id'),
                ),
                'no_confirmed_attendance' => $this->availableMetric(
                    (clone $active)->whereNotExists($confirmedAttendance)->count('c.id'),
                ),
            ];

            $profileCounts = DB::table('training_requirement_profiles as p')
                ->whereColumn('p.course_enrollment_id', 'c.id')
                ->whereColumn('p.organization_id', 'c.organization_id')
                ->whereNull('p.superseded_at')
                ->selectRaw('COUNT(*)');
            $currentProfile = DB::table('training_requirement_profiles as p')
                ->whereColumn('p.course_enrollment_id', 'c.id')
                ->whereColumn('p.organization_id', 'c.organization_id')
                ->whereNull('p.superseded_at')
                ->limit(1);
            $profiles = (clone $active)
                ->select(['c.id', 'c.requirements_revision'])
                ->selectSub($profileCounts, 'current_profile_count')
                ->selectSub((clone $currentProfile)->select('p.requirements_revision'), 'profile_revision')
                ->selectSub((clone $currentProfile)->select('p.rule_set_version'), 'rule_set_version')
                ->get();

            $needsReview = 0;
            $outstanding = 0;
            $unavailableEvidence = 0;
            foreach ($profiles as $course) {
                $profileCount = (int) $course->current_profile_count;
                if ($profileCount !== 1
                    || $course->profile_revision === null
                    || (int) $course->profile_revision !== (int) $course->requirements_revision
                    || ! DB::table('training_requirement_rule_sets')->where('version', $course->rule_set_version)->exists()) {
                    $needsReview++;

                    continue;
                }

                $profile = DB::table('training_requirement_profiles')
                    ->where('organization_id', $organizationId)
                    ->where('course_enrollment_id', $course->id)
                    ->whereNull('superseded_at')
                    ->first();
                if ($profile === null) {
                    $needsReview++;

                    continue;
                }

                $courseOutstanding = false;
                $courseEvidenceUnavailable = false;
                foreach (['theory', 'practical'] as $part) {
                    if (! (bool) $profile->{'internal_'.$part.'_exam_required'}) {
                        continue;
                    }

                    $attempts = DB::table('internal_exam_attempts as a')
                        ->leftJoin('internal_exam_results as r', function ($join): void {
                            $join->on('r.organization_id', '=', 'a.organization_id')
                                ->on('r.internal_exam_attempt_id', '=', 'a.id');
                        })
                        ->where('a.organization_id', $organizationId)
                        ->where('a.course_enrollment_id', $course->id)
                        ->where('a.exam_part', $part)
                        ->whereNull('a.invalidated_at')
                        ->whereNull('a.technical_aborted_at')
                        ->get(['a.status', 'r.passed']);

                    $hasPass = $attempts->contains(static fn (object $attempt): bool => $attempt->status === 'passed' && $attempt->passed !== null && (bool) $attempt->passed
                    );
                    $hasInconsistentTerminal = $attempts->contains(static fn (object $attempt): bool => in_array($attempt->status, ['passed', 'failed'], true)
                        && ($attempt->passed === null
                            || ($attempt->status === 'passed' && ! (bool) $attempt->passed)
                            || ($attempt->status === 'failed' && (bool) $attempt->passed))
                    );

                    if (! $hasPass && $hasInconsistentTerminal) {
                        $courseEvidenceUnavailable = true;
                    } elseif (! $hasPass) {
                        $courseOutstanding = true;
                    }
                }

                if ($courseEvidenceUnavailable) {
                    $unavailableEvidence++;
                } elseif ($courseOutstanding) {
                    $outstanding++;
                }
            }

            $metrics['exam_requirements_outstanding'] = $this->availableMetric($outstanding);
            $metrics['exam_evidence_unavailable'] = $this->availableMetric($unavailableEvidence);
            $metrics['requirements_profile_needs_review'] = $this->availableMetric($needsReview);

            return [
                'available' => true,
                'as_of' => $asOf->toIso8601String(),
                'timezone' => $timezone,
                'metrics' => $metrics,
            ];
        } catch (Throwable) {
            return [
                'available' => false,
                'as_of' => $asOf->toIso8601String(),
                'timezone' => $timezone,
                'metrics' => $unavailable,
            ];
        }
    }

    /** @param list<string>|null $studentIds */
    private function activeCourses(string $organizationId, ?array $studentIds): Builder
    {
        $query = DB::table('course_enrollments as c')
            ->join('students as s', function ($join): void {
                $join->on('s.id', '=', 'c.student_id')
                    ->on('s.organization_id', '=', 'c.organization_id');
            })
            ->where('c.organization_id', $organizationId)
            ->whereNull('s.archived_at')
            ->whereNull('c.cancelled_at')
            ->whereNull('c.completed_at')
            ->whereNull('c.interrupted_at');

        if ($studentIds !== null) {
            $query->whereIn('c.student_id', $studentIds);
        }

        return $query;
    }

    /** @return array{state:string,count:int|null} */
    private function availableMetric(int $count): array
    {
        return ['state' => 'available', 'count' => $count];
    }

    /** @return array{state:string,count:null} */
    private function unavailableMetric(): array
    {
        return ['state' => 'unavailable', 'count' => null];
    }
}
