<?php

namespace App\Modules\CalendarTraining;

use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\ResourcesCore\ResourceIdempotency;
use App\Modules\StudentsCourses\CourseEnrollmentService;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class TrainingSessionController
{
    public function __construct(
        private readonly TenantAuthorizer $tenantAuthorizer,
        private readonly ResourceIdempotency $idempotency,
        private readonly TrainingSessionService $training,
        private readonly BulkDrivingLessonRescheduleService $bulkReschedule,
        private readonly BulkDrivingLessonAssignmentService $bulkAssignment,
    ) {}

    public function list(Request $request, string $courseEnrollmentId): JsonResponse
    {
        return response()->json($this->training->listForCourse($this->sessionId($request), $courseEnrollmentId));
    }

    public function create(Request $request, string $courseEnrollmentId): JsonResponse
    {
        /** @var array{session_type:string,starts_at:string,ends_at:string,instructor_id:string,vehicle_id?:?string,location_id?:?string,display_name?:?string,custom_meeting_place?:?string} $input */
        $input = $this->validated($request, $this->sessionRules(true));
        $sessionId = $this->sessionId($request);
        $organizationId = $this->tenantAuthorizer->activeMembershipForSession($sessionId)['organization_id'];

        $result = $this->idempotency->execute(
            $organizationId,
            'training_sessions.create',
            $this->idempotencyKey($request),
            ['course_enrollment_id' => $courseEnrollmentId, ...$input],
            function () use ($sessionId, $courseEnrollmentId, $input, $request): array {
                $body = $this->training->create($sessionId, $courseEnrollmentId, $input, $this->requestId($request));

                return ['status' => 201, 'resource_type' => 'training_session', 'resource_id' => (string) $body['id'], 'body' => $body];
            },
        );

        return response()->json($result['body'], $result['status'])
            ->header('ETag', $this->training->etag($result['body']));
    }

    public function get(Request $request, string $sessionId): JsonResponse
    {
        $body = $this->training->get($this->sessionId($request), $sessionId);

        return response()->json($body)->header('ETag', $this->training->etag($body));
    }

    public function update(Request $request, string $sessionId): JsonResponse
    {
        $body = $this->training->update(
            $this->sessionId($request),
            $sessionId,
            $this->validated($request, $this->sessionRules(false)),
            $this->requestId($request),
            $request->header('If-Match'),
            true,
        );

        return response()->json($body)->header('ETag', $this->training->etag($body));
    }

    public function bulkReschedule(Request $request): JsonResponse
    {
        $input = $this->validated($request, [
            'updates' => ['required', 'array', 'min:2', 'max:20'],
            'updates.*' => ['required', 'array:training_session_id,version,starts_at,ends_at,instructor_id,vehicle_id,location_id'],
            'updates.*.training_session_id' => ['required', 'uuid', 'distinct'],
            'updates.*.version' => ['required', 'integer', 'min:1'],
            'updates.*.starts_at' => ['required', 'date'],
            'updates.*.ends_at' => ['required', 'date'],
            'updates.*.instructor_id' => ['required', 'uuid'],
            'updates.*.vehicle_id' => ['present', 'nullable', 'uuid'],
            'updates.*.location_id' => ['present', 'nullable', 'uuid'],
        ]);
        /** @var list<array{training_session_id:string,version:int,starts_at:string,ends_at:string,instructor_id:string,vehicle_id:?string,location_id:?string}> $updates */
        $updates = $input['updates'];
        $authSessionId = $this->sessionId($request);
        $organizationId = $this->tenantAuthorizer->activeMembershipForSession($authSessionId)['organization_id'];

        $result = $this->idempotency->execute(
            $organizationId,
            'calendar.driving_lessons.bulk_reschedule',
            $this->idempotencyKey($request),
            $input,
            function () use ($authSessionId, $updates, $request): array {
                $body = $this->bulkReschedule->reschedule(
                    $authSessionId,
                    $updates,
                    $this->requestId($request),
                );

                return [
                    'status' => 200,
                    'resource_type' => 'calendar_bulk_reschedule',
                    'resource_id' => $this->requestId($request),
                    'body' => $body,
                ];
            },
        );

        return response()->json($result['body'], $result['status']);
    }

    public function bulkAssign(Request $request): JsonResponse
    {
        $input = $this->validated($request, [
            'assignments' => ['required', 'array', 'min:2', 'max:20'],
            'assignments.*' => ['required', 'array:training_session_id,version,instructor_id,vehicle_id,location_id'],
            'assignments.*.training_session_id' => ['required', 'uuid', 'distinct'],
            'assignments.*.version' => ['required', 'integer', 'min:1'],
            'assignments.*.instructor_id' => ['required', 'uuid'],
            'assignments.*.vehicle_id' => ['present', 'nullable', 'uuid'],
            'assignments.*.location_id' => ['present', 'nullable', 'uuid'],
        ]);
        /** @var list<array{training_session_id:string,version:int,instructor_id:string,vehicle_id:?string,location_id:?string}> $assignments */
        $assignments = $input['assignments'];
        $authSessionId = $this->sessionId($request);
        $organizationId = $this->tenantAuthorizer->activeMembershipForSession($authSessionId)['organization_id'];

        $result = $this->idempotency->execute(
            $organizationId,
            'calendar.driving_lessons.bulk_assign',
            $this->idempotencyKey($request),
            $input,
            function () use ($authSessionId, $assignments, $request): array {
                $body = $this->bulkAssignment->assign($authSessionId, $assignments, $this->requestId($request));

                return [
                    'status' => 200,
                    'resource_type' => 'calendar_bulk_assignment',
                    'resource_id' => $this->requestId($request),
                    'body' => $body,
                ];
            },
        );

        return response()->json($result['body'], $result['status']);
    }

    public function bulkCancel(Request $request): JsonResponse
    {
        $input = $this->validated($request, [
            'reason' => ['required', 'string', 'min:1', 'max:1000'],
            'updates' => ['required', 'array', 'min:2', 'max:20'],
            'updates.*' => ['required', 'array:training_session_id,version'],
            'updates.*.training_session_id' => ['required', 'uuid', 'distinct'],
            'updates.*.version' => ['required', 'integer', 'min:1'],
        ]);
        /** @var list<array{training_session_id:string,version:int}> $updates */
        $updates = $input['updates'];
        $authSessionId = $this->sessionId($request);
        $organizationId = $this->tenantAuthorizer->activeMembershipForSession($authSessionId)['organization_id'];

        $result = $this->idempotency->execute(
            $organizationId,
            'training_sessions.bulk_cancel',
            $this->idempotencyKey($request),
            $input,
            function () use ($authSessionId, $updates, $input, $request): array {
                $body = $this->training->bulkCancel(
                    $authSessionId,
                    $updates,
                    (string) $input['reason'],
                    $this->requestId($request),
                );

                return [
                    'status' => 200,
                    'resource_type' => 'calendar_bulk_cancellation',
                    'resource_id' => $this->requestId($request),
                    'body' => $body,
                ];
            },
        );

        return response()->json($result['body'], $result['status']);
    }

    public function bulkComplete(Request $request): JsonResponse
    {
        $input = $this->validated($request, [
            'updates' => ['required', 'array', 'min:2', 'max:20'],
            'updates.*' => ['required', 'array:training_session_id,version,attendance_status'],
            'updates.*.training_session_id' => ['required', 'uuid', 'distinct'],
            'updates.*.version' => ['required', 'integer', 'min:1'],
            'updates.*.attendance_status' => ['required', 'string', 'in:present,absent'],
        ]);
        /** @var list<array{training_session_id:string,version:int,attendance_status:string}> $updates */
        $updates = $input['updates'];
        $authSessionId = $this->sessionId($request);
        $organizationId = $this->tenantAuthorizer->activeMembershipForSession($authSessionId)['organization_id'];

        $result = $this->idempotency->execute(
            $organizationId,
            'training_sessions.bulk_complete',
            $this->idempotencyKey($request),
            $input,
            function () use ($authSessionId, $updates, $request): array {
                $body = $this->training->bulkComplete(
                    $authSessionId,
                    $updates,
                    $this->requestId($request),
                );

                return [
                    'status' => 200,
                    'resource_type' => 'calendar_bulk_completion',
                    'resource_id' => $this->requestId($request),
                    'body' => $body,
                ];
            },
        );

        return response()->json($result['body'], $result['status']);
    }

    public function attendance(Request $request, string $sessionId): JsonResponse
    {
        $input = $this->validated($request, ['status' => ['required', 'string', 'in:present,absent']]);
        $body = $this->training->recordAttendance(
            $this->sessionId($request),
            $sessionId,
            (string) $input['status'],
            $this->requestId($request),
            $request->header('If-Match'),
        );

        return response()->json($body)->header('ETag', '"v'.(int) $body['session_version'].'"');
    }

    public function complete(Request $request, string $sessionId): JsonResponse
    {
        $this->validated($request, []);
        $expectedTag = $request->header('If-Match');

        return $this->sessionCommand(
            $request,
            $sessionId,
            'training_sessions.complete',
            $expectedTag === null ? [] : ['if_match' => $expectedTag],
            fn (string $authSessionId): array => $this->training->complete($authSessionId, $sessionId, $this->requestId($request), $expectedTag),
        );
    }

    public function cancel(Request $request, string $sessionId): JsonResponse
    {
        $input = $this->validated($request, ['reason' => ['required', 'string', 'max:1000']]);

        return $this->sessionCommand(
            $request,
            $sessionId,
            'training_sessions.cancel',
            ['reason' => (string) $input['reason']],
            fn (string $authSessionId): array => $this->training->cancel(
                $authSessionId,
                $sessionId,
                (string) $input['reason'],
                $this->requestId($request),
                true,
            ),
        );
    }

    public function hours(Request $request, string $courseEnrollmentId, CourseEnrollmentService $courses): JsonResponse
    {
        if ($request->boolean('include_assessment')) {
            return response()->json($courses->assessedHours($this->sessionId($request), $courseEnrollmentId));
        }

        return response()->json($this->training->hours($this->sessionId($request), $courseEnrollmentId));
    }

    public function correctHours(Request $request, string $courseEnrollmentId): JsonResponse
    {
        $input = $this->validated($request, [
            'training_part' => ['required', 'string', 'in:theory,practical'],
            'minutes' => ['required', 'integer', 'not_in:0'],
            'reason' => ['required', 'string', 'max:1000'],
            'source_entry_id' => ['sometimes', 'nullable', 'uuid'],
        ]);
        $authSessionId = $this->sessionId($request);
        $organizationId = $this->tenantAuthorizer->activeMembershipForSession($authSessionId)['organization_id'];

        $result = $this->idempotency->execute(
            $organizationId,
            'training_hours.correct',
            $this->idempotencyKey($request),
            [
                'course_enrollment_id' => $courseEnrollmentId,
                'if_match' => $request->header('If-Match'),
                ...$input,
            ],
            function () use ($authSessionId, $courseEnrollmentId, $input, $request): array {
                $body = $this->training->correctHours(
                    $authSessionId,
                    $courseEnrollmentId,
                    (string) $input['training_part'],
                    (int) $input['minutes'],
                    (string) $input['reason'],
                    isset($input['source_entry_id']) ? (string) $input['source_entry_id'] : null,
                    $this->requestId($request),
                    $request->header('If-Match'),
                );

                return ['status' => 201, 'resource_type' => 'training_hour_ledger_entry', 'resource_id' => (string) $body['id'], 'body' => $body];
            },
        );

        return response()->json($result['body'], $result['status'])
            ->header('ETag', $this->training->courseEtag((int) $result['body']['course_version']));
    }

    /**
     * @param  array<string,mixed>  $payload
     * @param  callable(string):array<string,mixed>  $callback
     */
    private function sessionCommand(
        Request $request,
        string $trainingSessionId,
        string $operationKey,
        array $payload,
        callable $callback,
    ): JsonResponse {
        $authSessionId = $this->sessionId($request);
        $organizationId = $this->tenantAuthorizer->activeMembershipForSession($authSessionId)['organization_id'];

        $result = $this->idempotency->execute(
            $organizationId,
            $operationKey,
            $this->idempotencyKey($request),
            ['training_session_id' => $trainingSessionId, ...$payload],
            function () use ($authSessionId, $callback): array {
                $body = $callback($authSessionId);

                return ['status' => 200, 'resource_type' => 'training_session', 'resource_id' => (string) $body['id'], 'body' => $body];
            },
        );

        return response()->json($result['body'], $result['status'])
            ->header('ETag', $this->training->etag($result['body']));
    }

    /**
     * @param  array<string,mixed>  $rules
     * @return array<string,mixed>
     */
    private function validated(Request $request, array $rules): array
    {
        $input = $request->all();
        $allowedRoots = array_values(array_unique(array_map(
            static function (string $key): string {
                $dot = strpos($key, '.');

                return $dot === false ? $key : substr($key, 0, $dot);
            },
            array_keys($rules),
        )));
        $unknown = array_values(array_diff(array_keys($input), $allowedRoots));
        if ($unknown !== []) {
            throw ValidationException::withMessages([
                'request' => ['Unknown fields: '.implode(', ', $unknown)],
            ]);
        }

        return Validator::make($input, $rules)->validate();
    }

    /** @return array<string,array<int,string>> */
    private function sessionRules(bool $create): array
    {
        $required = $create ? 'required' : 'sometimes';

        return [
            'session_type' => $create ? ['required', 'string', 'in:theory,practical'] : ['prohibited'],
            'starts_at' => [$required, 'date'],
            'ends_at' => [$required, 'date'],
            'instructor_id' => [$required, 'uuid'],
            'vehicle_id' => ['sometimes', 'nullable', 'uuid'],
            'location_id' => ['sometimes', 'nullable', 'uuid'],
            'display_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'custom_meeting_place' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    private function sessionId(Request $request): string
    {
        $sessionId = $request->session()->get('auth_session_id');
        if (! is_string($sessionId) || $sessionId === '') {
            throw new AuthenticationException('Authenticated application session required.');
        }

        return $sessionId;
    }

    private function idempotencyKey(Request $request): string
    {
        $key = trim((string) $request->header('Idempotency-Key'));
        if ($key === '' || ! Str::isUuid($key)) {
            throw ValidationException::withMessages([
                'Idempotency-Key' => ['A UUID Idempotency-Key header is required.'],
            ]);
        }

        return $key;
    }

    private function requestId(Request $request): string
    {
        return (string) $request->attributes->get('request_id');
    }
}
