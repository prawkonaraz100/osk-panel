<?php

namespace App\Modules\CalendarTraining;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class CalendarResourceUtilizationController
{
    public function __construct(private readonly CalendarResourceUtilizationService $utilization) {}

    public function access(Request $request): JsonResponse
    {
        $sessionId = $request->session()->get('auth_session_id');
        if (! is_string($sessionId) || $sessionId === '') {
            throw new AuthenticationException('Authenticated application session required.');
        }

        return response()->json(['can_view' => $this->utilization->canView($sessionId)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $request): JsonResponse
    {
        $input = Validator::make($request->query(), [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d'],
            'resource_type' => ['sometimes', 'in:all,instructor,vehicle'],
            'location_id' => ['sometimes', 'nullable', 'uuid'],
        ])->validate();

        if (array_diff(array_keys($request->query()), ['from', 'to', 'resource_type', 'location_id']) !== []) {
            throw ValidationException::withMessages(['request' => ['Unknown query fields are not supported.']]);
        }

        $sessionId = $request->session()->get('auth_session_id');
        if (! is_string($sessionId) || $sessionId === '') {
            throw new AuthenticationException('Authenticated application session required.');
        }

        try {
            $result = $this->utilization->report(
                $sessionId,
                (string) $input['from'],
                (string) $input['to'],
                (string) ($input['resource_type'] ?? 'all'),
                isset($input['location_id']) && $input['location_id'] !== '' ? (string) $input['location_id'] : null,
            );
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['to' => [$exception->getMessage()]]);
        }

        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }
}
