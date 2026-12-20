<?php

namespace App\Modules\SalesCrm;

use App\Modules\FormalDocuments\FormalTrainingDocumentService;
use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\StudentsCourses\StudentCourseScopeAuthorizer;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

final class SalesStudentAttentionQueueService
{
    private const VISIBILITY_PERMISSIONS = [
        'students.view',
        'courses.view',
        'training_sessions.view',
        'formal_documents.view',
    ];

    public function __construct(
        private readonly TenantAuthorizer $tenantAuthorizer,
        private readonly StudentCourseScopeAuthorizer $studentScope,
        private readonly FormalTrainingDocumentService $documents,
    ) {}

    /** @return array{data:list<array<string,mixed>>,meta:array<string,mixed>} */
    public function list(string $sessionId, int $page, int $perPage, string $kind): array
    {
        $membership = $this->tenantAuthorizer->activeMembershipForSession($sessionId);
        $organizationId = $membership['organization_id'];
        $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.view');

        $visibleStudentIds = null;
        foreach (self::VISIBILITY_PERMISSIONS as $permission) {
            $visibility = $this->studentScope->visibility($sessionId, $permission);
            if ($visibility['membership']['id'] !== $membership['id']) {
                throw new AuthorizationException('Office context changed.');
            }
            if (! $visibility['unrestricted']) {
                $visibleStudentIds = $visibleStudentIds === null
                    ? $visibility['student_ids']
                    : array_values(array_intersect($visibleStudentIds, $visibility['student_ids']));
            }
        }

        $timezone = (string) DB::table('organizations')->where('id', $organizationId)->value('timezone');
        $asOf = CarbonImmutable::now('UTC')->setTimezone($timezone);
        $asOfUtc = $asOf->utc()->toIso8601String();
        if ($visibleStudentIds === []) {
            return $this->emptyResult($perPage, $timezone, $asOf);
        }

        $credited = DB::table('training_hour_ledger_entries')
            ->select('organization_id', 'course_enrollment_id')
            ->selectRaw('SUM(minutes) AS credited_minutes')
            ->where('organization_id', $organizationId)
            ->groupBy('organization_id', 'course_enrollment_id')
            ->havingRaw('SUM(minutes) > 0');

        $upcomingPractical = DB::table('training_sessions')
            ->select('organization_id', 'course_enrollment_id')
            ->selectRaw('COUNT(*) AS practical_count')
            ->where('organization_id', $organizationId)
            ->where('session_type', 'practical')
            ->where('status', 'planned')
            ->where('starts_at', '>=', $asOfUtc)
            ->groupBy('organization_id', 'course_enrollment_id');

        $unfinishedPastPractical = DB::table('training_sessions')
            ->select('organization_id', 'course_enrollment_id')
            ->selectRaw('COUNT(*) AS practical_count')
            ->where('organization_id', $organizationId)
            ->where('session_type', 'practical')
            ->where('status', 'planned')
            ->where('ends_at', '<=', $asOfUtc)
            ->groupBy('organization_id', 'course_enrollment_id');

        $courses = DB::table('course_enrollments as c')
            ->join('students as s', function ($join): void {
                $join->on('s.id', '=', 'c.student_id')
                    ->on('s.organization_id', '=', 'c.organization_id');
            })
            ->join('driving_categories as d', 'd.id', '=', 'c.driving_category_id')
            ->leftJoinSub($credited, 'credit', function ($join): void {
                $join->on('credit.organization_id', '=', 'c.organization_id')
                    ->on('credit.course_enrollment_id', '=', 'c.id');
            })
            ->leftJoinSub($upcomingPractical, 'upcoming', function ($join): void {
                $join->on('upcoming.organization_id', '=', 'c.organization_id')
                    ->on('upcoming.course_enrollment_id', '=', 'c.id');
            })
            ->leftJoinSub($unfinishedPastPractical, 'past', function ($join): void {
                $join->on('past.organization_id', '=', 'c.organization_id')
                    ->on('past.course_enrollment_id', '=', 'c.id');
            })
            ->where('c.organization_id', $organizationId)
            ->whereNull('s.archived_at')
            ->whereNull('c.cancelled_at')
            ->whereNull('c.completed_at')
            ->whereNull('c.interrupted_at')
            ->when($visibleStudentIds !== null, fn ($query) => $query->whereIn('c.student_id', $visibleStudentIds))
            ->select([
                'c.*',
                's.first_name',
                's.last_name',
                'd.code as category_code',
                'credit.credited_minutes',
                'upcoming.practical_count as upcoming_practical_count',
                'past.practical_count as unfinished_past_practical_count',
            ])
            ->orderBy('s.last_name')
            ->orderBy('s.first_name')
            ->orderBy('c.started_at')
            ->orderBy('c.id');

        $items = [];
        $documentsUnavailable = 0;
        foreach ($courses->cursor() as $course) {
            $noProgress = (int) ($course->credited_minutes ?? 0) <= 0;
            $documentStates = $this->documents->dashboardFreshnessForCourse($organizationId, $course);
            $documentIssues = [];
            $hasUnavailableDocument = false;

            foreach ($documentStates as $documentType => $state) {
                if ($state === 'unavailable') {
                    $hasUnavailableDocument = true;

                    continue;
                }
                if (in_array($state, ['missing', 'regeneration_required'], true)) {
                    $documentIssues[] = [
                        'document_type' => $documentType,
                        'state' => $state,
                    ];
                }
            }

            if ($hasUnavailableDocument) {
                $documentsUnavailable++;
            }
            $upcomingPracticalCount = (int) ($course->upcoming_practical_count ?? 0);
            $unfinishedPastPracticalCount = (int) ($course->unfinished_past_practical_count ?? 0);
            $noUpcomingPractical = $upcomingPracticalCount === 0;
            $hasUnfinishedPastPractical = $unfinishedPastPracticalCount > 0;

            if (($kind === 'no_progress' && ! $noProgress)
                || ($kind === 'documents' && $documentIssues === [])
                || ($kind === 'needs_schedule' && ! $noUpcomingPractical)
                || ($kind === 'unfinished_sessions' && ! $hasUnfinishedPastPractical)
                || ($kind === 'all' && ! $noProgress && $documentIssues === [] && ! $noUpcomingPractical && ! $hasUnfinishedPastPractical)) {
                continue;
            }

            $items[] = [
                'course_id' => (string) $course->id,
                'student_id' => (string) $course->student_id,
                'student_name' => trim((string) $course->first_name.' '.(string) $course->last_name),
                'category_code' => (string) $course->category_code,
                'training_stage' => (string) $course->training_stage,
                'started_at' => (string) $course->started_at,
                'no_credited_training_minutes' => $noProgress,
                'upcoming_practical_count' => $upcomingPracticalCount,
                'no_upcoming_practical_lesson' => $noUpcomingPractical,
                'unfinished_past_practical_count' => $unfinishedPastPracticalCount,
                'document_issues' => $documentIssues,
                'documents_check_unavailable' => $hasUnavailableDocument,
            ];
        }

        usort($items, static function (array $left, array $right): int {
            $progressOrder = (int) $right['no_credited_training_minutes'] <=> (int) $left['no_credited_training_minutes'];
            if ($progressOrder !== 0) {
                return $progressOrder;
            }

            return strcmp($left['started_at'], $right['started_at'])
                ?: strcmp($left['student_name'], $right['student_name'])
                ?: strcmp($left['course_id'], $right['course_id']);
        });

        $total = count($items);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min($page, $lastPage);

        return [
            'data' => array_slice($items, ($page - 1) * $perPage, $perPage),
            'meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => $lastPage,
                'documents_check_unavailable' => $documentsUnavailable,
                'timezone' => $timezone,
                'as_of' => $asOf->toIso8601String(),
            ],
        ];
    }

    /** @return array{data:list<array<string,mixed>>,meta:array<string,mixed>} */
    private function emptyResult(int $perPage, string $timezone, CarbonImmutable $asOf): array
    {
        return [
            'data' => [],
            'meta' => [
                'page' => 1,
                'per_page' => $perPage,
                'total' => 0,
                'last_page' => 1,
                'documents_check_unavailable' => 0,
                'timezone' => $timezone,
                'as_of' => $asOf->toIso8601String(),
            ],
        ];
    }
}
