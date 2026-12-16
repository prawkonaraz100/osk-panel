<?php

namespace App\Modules\CalendarTraining;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class GroupTrainingSessionController
{
    public function __construct(private readonly GroupTrainingSessionService $groups) {}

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

        return response()->json($this->groups->create($this->sessionId($request), $input), 201);
    }

    public function show(Request $request, string $groupSessionId): JsonResponse
    {

        return response()->json($this->groups->show($this->sessionId($request), $groupSessionId));
    }

    public function attendance(Request $request, string $groupSessionId, string $participantId): JsonResponse
    {
        $input = $this->validate($request, ['status' => ['required', 'in:present,absent,excused'], 'reason' => ['sometimes', 'string', 'max:1000']]);

        return response()->json($this->groups->attendance($this->sessionId($request), $groupSessionId, $participantId, $input['status'], $input['reason'] ?? '', false));
    }

    public function correctAttendance(Request $request, string $groupSessionId, string $participantId): JsonResponse
    {
        $input = $this->validate($request, ['status' => ['required', 'in:present,absent,excused'], 'reason' => ['required', 'string', 'min:3', 'max:1000']]);

        return response()->json($this->groups->attendance($this->sessionId($request), $groupSessionId, $participantId, $input['status'], $input['reason'], true));
    }

    public function complete(Request $request, string $groupSessionId): JsonResponse
    {
        $this->validate($request, []);

        return response()->json($this->groups->complete($this->sessionId($request), $groupSessionId));
    }

    public function debt(Request $request): JsonResponse
    {

        return response()->json($this->groups->debt($this->sessionId($request)));
    }

    private function validate(Request $request, array $rules): array
    {
        $unknown = array_diff(array_keys($request->all()), array_keys($rules));
        if ($unknown !== []) {
            throw ValidationException::withMessages(['request' => ['Unknown fields: '.implode(', ', $unknown)]]);
        }

        return Validator::make($request->all(), $rules)->validate();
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
