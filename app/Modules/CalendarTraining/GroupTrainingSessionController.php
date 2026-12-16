<?php

namespace App\Modules\CalendarTraining;

use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\ResourcesCore\ResourceIdempotency;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class GroupTrainingSessionController
{
    public function __construct(
        private readonly TenantAuthorizer $tenants,
        private readonly ResourceIdempotency $idempotency,
        private readonly GroupTrainingSessionService $groups,
    ) {}

    public function eligibleCourses(Request $request): JsonResponse
    {
        return response()->json($this->groups->eligibleCourses($this->sessionId($request)));
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->groups->list($this->sessionId($request)));
    }

    public function create(Request $request): JsonResponse
    {
        $input = $this->validate($request, [
            'starts_at' => ['required', 'date'], 'ends_at' => ['required', 'date'],
            'instructor_id' => ['required', 'uuid'], 'course_enrollment_ids' => ['required', 'array', 'min:1', 'max:100'],
            'course_enrollment_ids.*' => ['required', 'uuid', 'distinct'],
        ]);

        $sessionId = $this->sessionId($request);
        $organizationId = $this->tenants->activeMembershipForSession($sessionId)['organization_id'];
        $result = $this->idempotency->execute(
            $organizationId,
            'group_training_sessions.create',
            $this->idempotencyKey($request),
            $input,
            function () use ($sessionId, $input): array {
                $body = $this->groups->create($sessionId, $input);

                return ['status' => 201, 'resource_type' => 'group_training_session', 'resource_id' => (string) $body['id'], 'body' => $body];
            },
        );

        return response()->json($result['body'], $result['status']);
    }

    public function show(Request $request, string $groupSessionId): JsonResponse
    {

        return response()->json($this->groups->show($this->sessionId($request), $groupSessionId));
    }

    public function attendance(Request $request, string $groupSessionId, string $participantId): JsonResponse
    {
        $input = $this->validate($request, ['status' => ['required', 'in:present,absent,excused'], 'reason' => ['sometimes', 'string', 'max:1000']]);

        $sessionId = $this->sessionId($request);
        $organizationId = $this->tenants->activeMembershipForSession($sessionId)['organization_id'];
        $payload = ['group_session_id' => $groupSessionId, 'participant_id' => $participantId, ...$input];
        $result = $this->idempotency->execute(
            $organizationId,
            'group_training_sessions.attendance',
            $this->idempotencyKey($request),
            $payload,
            function () use ($sessionId, $groupSessionId, $participantId, $input): array {
                $body = $this->groups->attendance($sessionId, $groupSessionId, $participantId, $input['status'], $input['reason'] ?? '', false);

                return ['status' => 200, 'resource_type' => 'group_training_session', 'resource_id' => $groupSessionId, 'body' => $body];
            },
        );

        return response()->json($result['body'], $result['status']);
    }

    public function correctAttendance(Request $request, string $groupSessionId, string $participantId): JsonResponse
    {
        $input = $this->validate($request, ['status' => ['required', 'in:present,absent,excused'], 'reason' => ['required', 'string', 'min:3', 'max:1000']]);

        $sessionId = $this->sessionId($request);
        $organizationId = $this->tenants->activeMembershipForSession($sessionId)['organization_id'];
        $payload = ['group_session_id' => $groupSessionId, 'participant_id' => $participantId, ...$input];
        $result = $this->idempotency->execute(
            $organizationId,
            'group_training_sessions.attendance.correct',
            $this->idempotencyKey($request),
            $payload,
            function () use ($sessionId, $groupSessionId, $participantId, $input): array {
                $body = $this->groups->attendance($sessionId, $groupSessionId, $participantId, $input['status'], $input['reason'], true);

                return ['status' => 200, 'resource_type' => 'group_training_session', 'resource_id' => $groupSessionId, 'body' => $body];
            },
        );

        return response()->json($result['body'], $result['status']);
    }

    public function complete(Request $request, string $groupSessionId): JsonResponse
    {
        $this->validate($request, []);

        $sessionId = $this->sessionId($request);
        $organizationId = $this->tenants->activeMembershipForSession($sessionId)['organization_id'];
        $result = $this->idempotency->execute(
            $organizationId,
            'group_training_sessions.complete',
            $this->idempotencyKey($request),
            ['group_session_id' => $groupSessionId],
            function () use ($sessionId, $groupSessionId): array {
                $body = $this->groups->complete($sessionId, $groupSessionId);

                return ['status' => 200, 'resource_type' => 'group_training_session', 'resource_id' => $groupSessionId, 'body' => $body];
            },
        );

        return response()->json($result['body'], $result['status']);
    }

    public function debt(Request $request): JsonResponse
    {

        return response()->json($this->groups->debt($this->sessionId($request)));
    }

    /**
     * @param  array<string,list<string>>  $rules
     * @return array<string,mixed>
     */
    private function validate(Request $request, array $rules): array
    {
        $unknown = array_diff(array_keys($request->all()), array_keys($rules));
        if ($unknown !== []) {
            throw ValidationException::withMessages(['request' => ['Unknown fields: '.implode(', ', $unknown)]]);
        }

        return Validator::make($request->all(), $rules)->validate();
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

    private function sessionId(Request $request): string
    {
        $id = $request->session()->get('auth_session_id');
        if (! is_string($id) || $id === '') {
            throw new AuthenticationException('Authenticated application session required.');
        }

        return $id;
    }
}
