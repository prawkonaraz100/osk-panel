<?php

namespace App\Modules\CalendarTraining;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class FreeDrivingLessonWindowSearchController
{
    public function __construct(private readonly FreeDrivingLessonWindowSearchService $search) {}

    public function __invoke(Request $request): JsonResponse
    {
        $allowed = ['from', 'to', 'duration_minutes', 'instructor_id', 'vehicle_id', 'location_id', 'student_id'];
        if (array_diff(array_keys($request->query()), $allowed) !== []) {
            throw ValidationException::withMessages(['request' => ['Unknown query fields are not supported.']]);
        }

        /** @var array{from:string,to:string,duration_minutes:string|int,instructor_id?:?string,vehicle_id?:?string,location_id?:?string,student_id?:?string} $input */
        $input = Validator::make($request->query(), [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d'],
            'duration_minutes' => ['required', 'integer', 'in:30,45,60,90,120'],
            'instructor_id' => ['sometimes', 'nullable', 'uuid'],
            'vehicle_id' => ['sometimes', 'nullable', 'uuid'],
            'location_id' => ['sometimes', 'nullable', 'uuid'],
            'student_id' => ['sometimes', 'nullable', 'uuid'],
        ])->validate();

        $sessionId = $request->session()->get('auth_session_id');
        if (! is_string($sessionId) || $sessionId === '') {
            throw new AuthenticationException('Authenticated application session required.');
        }

        return response()->json($this->search->search($sessionId, $input))
            ->header('Cache-Control', 'private, no-store');
    }
}
