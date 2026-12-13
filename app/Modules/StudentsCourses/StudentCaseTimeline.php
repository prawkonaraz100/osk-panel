<?php

namespace App\Modules\StudentsCourses;

use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\ResourcesCore\ResourceDomainException;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class StudentCaseTimeline
{
    public function __construct(
        private readonly StudentCourseScopeAuthorizer $scope,
        private readonly TenantAuthorizer $tenant,
        private readonly CourseEnrollmentService $courses,
    ) {}

    /** @return array<string,mixed> */
    public function read(string $sessionId, string $studentId, ?string $courseId): array
    {
        $actor = $this->scope->requireStudentTarget($sessionId, 'students.view', $studentId);
        $organization = $actor['organization_id'];
        $this->scope->requireStudentTarget($sessionId, 'courses.view', $studentId);
        $events = [];
        $stage = null;
        $state = null;
        $owner = null;
        $blockers = null;
        if ($courseId !== null) {
            $course = DB::table('course_enrollments')->where('organization_id', $organization)
                ->where('student_id', $studentId)->where('id', $courseId)->first();
            if ($course === null) {
                throw ResourceDomainException::notFound();
            }
            $owner = $course->lead_instructor_id;
            $stage = $course->training_stage;
            $state = match (true) {
                $course->completed_at !== null => 'completed',
                $course->interrupted_at !== null => 'interrupted',
                $course->cancelled_at !== null => 'cancelled',
                default => 'active',
            };
            foreach (DB::table('course_enrollment_lifecycle_events')->where('organization_id', $organization)
                ->where('course_enrollment_id', $courseId)->get() as $event) {
                $events[] = $this->event('training', $event->id, $event->occurred_at, $event->event_type,
                    $event->from_training_stage, $event->to_training_stage, $event->actor_user_id, $event->reason,
                    $event->from_lifecycle_state, $event->to_lifecycle_state);
            }
            if ($state === 'active') {
                try {
                    $blockers = $this->courses->assessedHours($sessionId, $courseId)['assessment']['blockers'];
                } catch (AuthorizationException) {
                    // Stage visibility does not grant hours or exam access.
                } catch (ResourceDomainException $error) {
                    if ($error->machineCode !== 'RESOURCE_VERSION_CONFLICT') {
                        throw $error;
                    }
                }
            }
        } elseif (DB::table('course_enrollments')->where('organization_id', $organization)->where('student_id', $studentId)->exists()) {
            throw ResourceDomainException::conflict('Select a course to read its timeline.');
        }

        $salesVisible = false;
        try {
            $this->tenant->requireOrganizationPermission($sessionId, $organization, 'sales_leads.view');
            if (Schema::hasTable('sales_leads') && Schema::hasTable('sales_lead_lifecycle_events')) {
                $salesVisible = true;
                $sales = DB::table('sales_lead_lifecycle_events as e')
                    ->join('sales_leads as l', function ($join): void {
                        $join->on('l.id', '=', 'e.sales_lead_id')->on('l.organization_id', '=', 'e.organization_id');
                    })
                    ->where('l.organization_id', $organization)->where('l.converted_student_id', $studentId)
                    ->whereNull('l.archived_at')->select('e.*')->get();
                foreach ($sales as $event) {
                    $events[] = $this->event('sales', $event->id, $event->occurred_at, $event->event_type,
                        $event->from_status, $event->to_status, $event->actor_membership_id, $event->reason_code);
                }
            }
        } catch (AuthorizationException) {
            // Sales history is independent of access to the student.
        }

        $outstanding = null;
        try {
            $this->scope->requireStudentTarget($sessionId, 'student_finance.view', $studentId);
            $outstanding = 0;
            $charges = DB::table('student_charges')->where('organization_id', $organization)
                ->where('student_id', $studentId)->where('course_enrollment_id', $courseId)
                ->get(['id', 'amount_minor', 'created_at', 'created_by_user_id', 'cancelled_at', 'cancelled_by_user_id']);
            $payments = DB::table('student_payments')->where('organization_id', $organization)
                ->where('student_id', $studentId)->whereIn('charge_id', $charges->pluck('id'))
                ->get(['id', 'charge_id', 'amount_minor', 'paid_at', 'received_by_user_id', 'reversed_at', 'reversed_by_user_id'])
                ->groupBy('charge_id');
            foreach ($charges as $charge) {
                $events[] = $this->event('finance', $charge->id, $charge->created_at, 'charged', null, 'open', $charge->created_by_user_id);
                $paid = 0;
                foreach ($payments->get($charge->id, []) as $payment) {
                    $events[] = $this->event('finance', $payment->id, $payment->paid_at, 'payment', null, 'recorded', $payment->received_by_user_id);
                    if ($payment->reversed_at !== null) {
                        $events[] = $this->event('finance', $payment->id, $payment->reversed_at, 'reversal', 'recorded', 'reversed', $payment->reversed_by_user_id);
                    } else {
                        $paid += (int) $payment->amount_minor;
                    }
                }
                if ($charge->cancelled_at !== null) {
                    $events[] = $this->event('finance', $charge->id, $charge->cancelled_at, 'charge_cancelled', null, 'cancelled', $charge->cancelled_by_user_id);
                } elseif ($paid < (int) $charge->amount_minor) {
                    $outstanding++;
                }
            }
        } catch (AuthorizationException) {
            // Unknown is not a zero balance.
        }

        usort($events, static fn (array $a, array $b): int => [$b['at'], $b['id']] <=> [$a['at'], $a['id']]);

        return [
            'course_id' => $courseId,
            'stage' => $stage,
            'state' => $state,
            'instructor_id' => $owner,
            'blockers' => $blockers,
            'sales_visible' => $salesVisible,
            'open_charges' => $outstanding,
            'events' => $events,
        ];
    }

    /** @return array<string,mixed> */
    private function event(
        string $department,
        string $id,
        string $at,
        string $type,
        ?string $from,
        ?string $to,
        ?string $actor,
        ?string $reason = null,
        ?string $fromState = null,
        ?string $toState = null,
    ): array {
        return [
            'id' => $department.':'.$type.':'.$id,
            'at' => CarbonImmutable::parse($at)->utc()->format('Y-m-d\TH:i:s.u\Z'),
            'department' => $department,
            'type' => $type,
            'from' => $from,
            'to' => $to,
            'from_state' => $fromState,
            'to_state' => $toState,
            'operator_id' => $actor,
            'reason' => $reason,
        ];
    }
}
