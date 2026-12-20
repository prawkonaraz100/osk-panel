<?php

namespace App\Modules\StudentsCourses;

use App\Modules\CalendarTraining\CalendarOrganizationTimezone;
use App\Modules\CalendarTraining\TrainingSessionScopeAuthorizer;
use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\InternalExams\InternalExamScopeAuthorizer;
use App\Modules\ResourcesCore\ResourceDomainException;
use App\Modules\ResourcesCore\ResourceScopeAuthorizer;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class StudentCaseTimeline
{
    public function __construct(
        private readonly StudentCourseScopeAuthorizer $scope,
        private readonly ResourceScopeAuthorizer $resources,
        private readonly TenantAuthorizer $tenant,
        private readonly CourseEnrollmentService $courses,
        private readonly TrainingSessionScopeAuthorizer $trainingScope,
        private readonly InternalExamScopeAuthorizer $examScope,
    ) {}

    /** @return array<string,mixed> */
    public function read(string $sessionId, string $studentId, ?string $courseId): array
    {
        $actor = $this->scope->requireStudentTarget($sessionId, 'students.view', $studentId);
        $organization = $actor['organization_id'];
        $this->scope->requireStudentTarget($sessionId, 'courses.view', $studentId);
        $events = [];
        $documentsVisible = false;
        $staff = $this->visibleStaff($sessionId, $organization);
        $members = [];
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
            $trainingLifecycleVisible = true;
            try {
                // Stage/lifecycle history is training data; instructor assignment is
                // course ownership metadata already covered by courses.view. Keep the
                // two projections independent so a training grant is not required to
                // understand who owns the course, while training details stay hidden.
                $this->trainingScope->requireCourseProjectionTarget($sessionId, 'training_sessions.view', $courseId);
            } catch (AuthorizationException|ResourceDomainException) {
                $trainingLifecycleVisible = false;
            }
            foreach (DB::table('course_enrollment_lifecycle_events')->where('organization_id', $organization)
                ->where('course_enrollment_id', $courseId)->get() as $event) {
                $payload = json_decode((string) $event->event_payload_redacted, true);
                $instructorChange = is_array($payload) && isset($payload['instructor_to']);
                if ($instructorChange) {
                    // Instructor assignment is course ownership metadata, not training
                    // history. Project it as its own department so courses.view never
                    // accidentally exposes training lifecycle details.
                    $from = $payload['instructor_from'] ?? null;
                    $to = $payload['instructor_to'];
                    $events[] = $this->event('courses', $event->id, $event->occurred_at, $event->event_type,
                        null, null, $event->actor_user_id) + [
                            'assignment_from' => is_string($from) ? ($staff['profiles'][$from] ?? 'restricted') : null,
                            'assignment_to' => $staff['profiles'][$to] ?? 'restricted',
                        ];

                    continue;
                }
                if (! $trainingLifecycleVisible) {
                    continue;
                }
                $events[] = $this->event('training', $event->id, $event->occurred_at, $event->event_type,
                    $event->from_training_stage, $event->to_training_stage, $event->actor_user_id, $event->reason,
                    $event->from_lifecycle_state, $event->to_lifecycle_state);
            }
            try {
                $visibility = $this->scope->visibility($sessionId, 'formal_documents.view');
                if (($visibility['unrestricted'] || in_array($studentId, $visibility['student_ids'], true))
                    && Schema::hasTable('formal_training_documents') && Schema::hasTable('formal_training_document_events')) {
                    $documentsVisible = true;
                    $history = DB::table('formal_training_document_events as e')
                        ->join('formal_training_documents as d', function ($join): void {
                            $join->on('d.id', '=', 'e.formal_training_document_id')->on('d.organization_id', '=', 'e.organization_id');
                        })
                        ->where('d.organization_id', $organization)->where('d.course_enrollment_id', $courseId)
                        ->get(['e.id', 'e.event_type', 'e.occurred_at', 'e.actor_user_id', 'd.document_type', 'd.revision']);
                    foreach ($history as $document) {
                        $events[] = $this->event('documents', $document->id, $document->occurred_at, $document->event_type,
                            null, null, $document->actor_user_id) + [
                                'document_type' => $document->document_type,
                                'revision' => (int) $document->revision,
                            ];
                    }
                }
            } catch (AuthorizationException) {
                // Course access alone never reveals document activity.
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

        $trainingVisible = false;
        $examsVisible = false;
        $examResultsVisible = false;
        if ($courseId !== null) {
            try {
                $this->trainingScope->requireCourseProjectionTarget($sessionId, 'training_sessions.view', $courseId);
                $trainingVisible = true;
                $sessions = DB::table('training_sessions')
                    ->where('organization_id', $organization)
                    ->where('course_enrollment_id', $courseId)
                    ->orderBy('starts_at')
                    ->orderBy('id')
                    ->get([
                        'id', 'session_type', 'duration_minutes', 'created_at', 'created_by_user_id',
                        'completed_at', 'completed_by_user_id', 'cancelled_at', 'cancelled_by_user_id', 'cancellation_reason',
                    ]);
                foreach ($sessions as $session) {
                    try {
                        $this->trainingScope->requireSessionTarget($sessionId, 'training_sessions.view', (string) $session->id);
                    } catch (AuthorizationException|ResourceDomainException) {
                        continue;
                    }
                    $events[] = $this->event('training', $session->id, $session->created_at, 'session_scheduled',
                        null, null, $session->created_by_user_id) + [
                            'session_type' => $session->session_type,
                            'duration_minutes' => (int) $session->duration_minutes,
                        ];
                    if (Schema::hasTable('training_session_attendance')) {
                        $attendance = DB::table('training_session_attendance')
                            ->where('organization_id', $organization)
                            ->where('training_session_id', $session->id)
                            ->first(['status', 'confirmed_at', 'confirmed_by_user_id']);
                        if ($attendance !== null && $attendance->confirmed_at !== null) {
                            $events[] = $this->event('training', $session->id, $attendance->confirmed_at,
                                'attendance_confirmed', null, $attendance->status, $attendance->confirmed_by_user_id);
                        }
                    }
                    if ($session->completed_at !== null) {
                        $events[] = $this->event('training', $session->id, $session->completed_at,
                            'session_completed', null, null, $session->completed_by_user_id);
                    }
                    if ($session->cancelled_at !== null) {
                        $events[] = $this->event('training', $session->id, $session->cancelled_at,
                            'session_cancelled', null, null, $session->cancelled_by_user_id, $session->cancellation_reason);
                    }
                }
            } catch (AuthorizationException|ResourceDomainException) {
                // Course visibility does not grant training-session visibility.
            }

            try {
                $this->examScope->requireCourse($sessionId, 'exams.view', $courseId);
                $examsVisible = true;
                try {
                    $this->examScope->requireCourse($sessionId, 'exams.results.view', $courseId);
                    $examResultsVisible = true;
                } catch (AuthorizationException|ResourceDomainException) {
                    // Attempt visibility never grants result visibility.
                }
                $attempts = DB::table('internal_exam_attempts')
                    ->where('organization_id', $organization)
                    ->where('course_enrollment_id', $courseId)
                    ->orderBy('course_attempt_sequence')
                    ->get([
                        'id', 'exam_part', 'course_attempt_sequence', 'status', 'created_at',
                        'started_at', 'finished_at', 'technical_aborted_at', 'invalidated_at',
                    ]);
                foreach ($attempts as $attempt) {
                    $events[] = $this->event('exams', $attempt->id, $attempt->created_at,
                        'exam_attempt_created', null, null, null) + [
                            'exam_part' => $attempt->exam_part,
                            'attempt_sequence' => (int) $attempt->course_attempt_sequence,
                        ];
                    if ($attempt->started_at !== null) {
                        $events[] = $this->event('exams', $attempt->id, $attempt->started_at,
                            'exam_attempt_started', null, null, null) + [
                                'exam_part' => $attempt->exam_part,
                                'attempt_sequence' => (int) $attempt->course_attempt_sequence,
                            ];
                    }
                    if ($attempt->finished_at !== null) {
                        $events[] = $this->event('exams', $attempt->id, $attempt->finished_at,
                            'exam_attempt_finished', null, $attempt->status, null) + [
                                'exam_part' => $attempt->exam_part,
                                'attempt_sequence' => (int) $attempt->course_attempt_sequence,
                            ];
                    }
                    if ($attempt->technical_aborted_at !== null) {
                        $events[] = $this->event('exams', $attempt->id, $attempt->technical_aborted_at,
                            'exam_technical_abort', null, 'technical_abort', null) + [
                                'exam_part' => $attempt->exam_part,
                                'attempt_sequence' => (int) $attempt->course_attempt_sequence,
                            ];
                    }
                    if ($attempt->invalidated_at !== null) {
                        $events[] = $this->event('exams', $attempt->id, $attempt->invalidated_at,
                            'exam_invalidated', null, 'invalidated', null) + [
                                'exam_part' => $attempt->exam_part,
                                'attempt_sequence' => (int) $attempt->course_attempt_sequence,
                            ];
                    }
                    if ($examResultsVisible && Schema::hasTable('internal_exam_results')) {
                        $result = DB::table('internal_exam_results')
                            ->where('organization_id', $organization)
                            ->where('internal_exam_attempt_id', $attempt->id)
                            ->first(['id', 'passed', 'score', 'max_score', 'created_at']);
                        if ($result !== null) {
                            $events[] = $this->event('exams', $result->id, $result->created_at,
                                'exam_result', null, null, null) + [
                                    'exam_part' => $attempt->exam_part,
                                    'attempt_sequence' => (int) $attempt->course_attempt_sequence,
                                    'exam_passed' => (bool) $result->passed,
                                    'exam_score' => $result->score === null ? null : (int) $result->score,
                                    'exam_max_score' => $result->max_score === null ? null : (int) $result->max_score,
                                ];
                        }
                    }
                }
            } catch (AuthorizationException|ResourceDomainException) {
                // Student/course access does not grant internal-exam visibility.
            }
        }

        $salesVisible = false;
        try {
            $this->tenant->requireOrganizationPermission($sessionId, $organization, 'sales_leads.view');
            if (Schema::hasTable('sales_leads') && Schema::hasTable('sales_lead_lifecycle_events')) {
                $salesVisible = true;
                $members = $this->salesMembers($sessionId, $organization);
                $sales = DB::table('sales_lead_lifecycle_events as e')
                    ->join('sales_leads as l', function ($join): void {
                        $join->on('l.id', '=', 'e.sales_lead_id')->on('l.organization_id', '=', 'e.organization_id');
                    })
                    ->where('l.organization_id', $organization)->where('l.converted_student_id', $studentId)
                    ->whereNull('l.archived_at')->select('e.*')->get();
                $assignments = [];
                if ($members !== [] && $sales->isNotEmpty()) {
                    $changes = DB::table('audit_logs')->where('organization_id', $organization)
                        ->where('action', 'sales_lead.assigned')->where('entity_type', 'sales_lead')
                        ->whereIn('entity_id', $sales->pluck('sales_lead_id')->unique())
                        ->get(['entity_id', 'request_id', 'before_redacted_json', 'after_redacted_json']);
                    foreach ($changes as $change) {
                        $before = json_decode((string) $change->before_redacted_json, true);
                        $after = json_decode((string) $change->after_redacted_json, true);
                        $from = $before['fields']['assigned_membership_id'] ?? null;
                        $to = $after['fields']['assigned_membership_id'] ?? null;
                        if (is_string($to)) {
                            $assignments[$change->entity_id.':'.$change->request_id] = [
                                'assignment_from' => $from === null ? null : ($members[$from] ?? 'restricted'),
                                'assignment_to' => $members[$to] ?? 'restricted',
                            ];
                        }
                    }
                }
                if (Schema::hasTable('sales_lead_contacts')) {
                    $contacts = DB::table('sales_lead_contacts as h')->join('sales_leads as lead', function ($join): void {
                        $join->on('lead.organization_id', 'h.organization_id')->on('lead.id', 'h.sales_lead_id');
                    })->where('h.organization_id', $organization)->where('lead.converted_student_id', $studentId)
                        ->whereNull('lead.archived_at')
                        ->whereNotExists(DB::table('sales_lead_contacts as newer')->whereColumn('newer.corrects_id', 'h.id')
                            ->whereColumn('newer.sales_lead_id', 'h.sales_lead_id')->whereColumn('newer.organization_id', 'h.organization_id'))
                        ->get(['h.*']);
                    foreach ($contacts as $contact) {
                        $events[] = $this->event('sales', $contact->id, $contact->occurred_at,
                            $contact->corrects_id === null ? 'contact_recorded' : 'contact_corrected',
                            null, null, $contact->actor_membership_id) + [
                                'contact_channel' => $contact->channel,
                                'contact_direction' => $contact->direction,
                                'contact_outcome' => $contact->outcome,
                                'contact_follow_up' => $contact->follow_up_at,
                            ];
                    }
                }
                foreach ($sales as $event) {
                    $entry = $this->event('sales', $event->id, $event->occurred_at, $event->event_type,
                        $event->from_status, $event->to_status, $event->actor_membership_id, $event->reason_code);
                    $events[] = $event->event_type === 'assigned'
                        ? $entry + ($assignments[$event->sales_lead_id.':'.$event->request_id] ?? [])
                        : $entry;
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

        foreach ($events as $index => $entry) {
            $id = $entry['operator_id'];
            $isSales = $entry['department'] === 'sales';
            $self = $isSales ? $actor['id'] : $actor['user_id'];
            $name = $isSales ? ($members[$id] ?? $staff['members'][$id] ?? null) : ($staff['users'][$id] ?? null);
            $events[$index]['operator_name'] = $name;
            $events[$index]['is_self'] = $id !== null && $id === $self;
        }
        usort($events, static fn (array $a, array $b): int => [$b['at'], $b['id']] <=> [$a['at'], $a['id']]);

        return [
            'organization_timezone' => CalendarOrganizationTimezone::forOrganization($organization),
            'course_id' => $courseId,
            'stage' => $stage,
            'state' => $state,
            'instructor_id' => $owner,
            'blockers' => $blockers,
            'documents_visible' => $documentsVisible,
            'training_visible' => $trainingVisible,
            'exams_visible' => $examsVisible,
            'exam_results_visible' => $examResultsVisible,
            'sales_visible' => $salesVisible,
            'open_charges' => $outstanding,
            'events' => $events,
        ];
    }

    /** @return array<string,string> */
    private function salesMembers(string $sessionId, string $organization): array
    {
        try {
            $this->tenant->requireOrganizationPermission($sessionId, $organization, 'sales_leads.assign');
        } catch (AuthorizationException) {
            try {
                $this->tenant->requireOrganizationPermission($sessionId, $organization, 'sales_lead_tasks.manage');
            } catch (AuthorizationException) {
                return [];
            }
        }
        $names = [];
        foreach (DB::table('organization_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.organization_id', $organization)->where('m.status', 'active')
            ->get(['m.id', 'u.first_name', 'u.last_name']) as $row) {
            $names[$row->id] = trim($row->first_name.' '.$row->last_name);
        }

        return $names;
    }

    /** @return array{profiles:array<string,string>,users:array<string,string>,members:array<string,string>} */
    private function visibleStaff(string $sessionId, string $organization): array
    {
        $names = ['profiles' => [], 'users' => [], 'members' => []];
        try {
            $scope = $this->resources->visibility($sessionId, 'staff.view');
        } catch (AuthorizationException) {
            return $names;
        }
        $query = DB::table('staff_profiles as s')
            ->leftJoin('staff_membership_links as l', function ($join): void {
                $join->on('l.staff_profile_id', '=', 's.id')->on('l.organization_id', '=', 's.organization_id')->whereNull('l.unlinked_at');
            })
            ->leftJoin('organization_memberships as m', function ($join): void {
                $join->on('m.id', '=', 'l.organization_membership_id')->on('m.organization_id', '=', 's.organization_id')->where('m.status', 'active');
            })
            ->where('s.organization_id', $organization)->whereNull('s.archived_at');
        if (! $scope['unrestricted']) {
            $query->whereIn('s.id', DB::table('staff_location_assignments')->where('organization_id', $organization)
                ->whereIn('location_id', $scope['location_ids'])->select('staff_profile_id'));
        }
        foreach ($query->get(['s.id', 's.first_name', 's.last_name', 'm.id as membership_id', 'm.user_id']) as $row) {
            $name = trim($row->first_name.' '.$row->last_name);
            $names['profiles'][$row->id] = $name;
            if ($row->membership_id !== null) {
                $names['members'][$row->membership_id] = $name;
                $names['users'][$row->user_id] = $name;
            }
        }

        return $names;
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
