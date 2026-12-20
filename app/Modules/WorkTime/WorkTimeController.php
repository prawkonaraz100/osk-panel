<?php

namespace App\Modules\WorkTime;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class WorkTimeController
{
    public function __construct(private readonly WorkTimeService $service) {}

    public function start(Request $request): JsonResponse
    {
        $this->validated($request, []);
        return response()->json($this->service->start($this->sessionId($request), $this->requestId($request)), 201);
    }

    public function breakStart(Request $request, string $entryId): JsonResponse
    {
        $this->validated($request, []);
        return response()->json($this->service->breakStart($this->sessionId($request), $entryId, $this->requestId($request)));
    }

    public function breakEnd(Request $request, string $entryId): JsonResponse
    {
        $this->validated($request, []);
        return response()->json($this->service->breakEnd($this->sessionId($request), $entryId, $this->requestId($request)));
    }

    public function stop(Request $request, string $entryId): JsonResponse
    {
        $this->validated($request, []);
        return response()->json($this->service->stop($this->sessionId($request), $entryId, $this->requestId($request)));
    }

    public function weekly(Request $request): JsonResponse
    {
        $input = $this->validated($request, [
            'week_start' => ['required', 'date_format:Y-m-d'],
            'staff_id' => ['sometimes', 'uuid'],
        ]);
        return response()->json($this->service->weekly($this->sessionId($request), $input['week_start'], $input['staff_id'] ?? null));
    }

    public function correct(Request $request, string $entryId): JsonResponse
    {
        $input = $this->validated($request, [
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);
        return response()->json($this->service->correct($this->sessionId($request), $entryId, $input, $this->requestId($request)));
    }

    public function history(Request $request, string $entryId): JsonResponse
    {
        return response()->json($this->service->history($this->sessionId($request), $entryId));
    }

    private function sessionId(Request $request): string
    {
        $sessionId = $request->attributes->get('auth_session_id');
        abort_unless(is_string($sessionId) && $sessionId !== '', 401);
        return $sessionId;
    }

    private function requestId(Request $request): string
    {
        $value = $request->header('X-Request-Id');
        return is_string($value) && Str::isUuid($value) ? $value : (string) Str::uuid7();
    }

    /** @param array<string,list<string>> $rules
     *  @return array<string,mixed>
     */
    private function validated(Request $request, array $rules): array
    {
        return Validator::make($request->all(), $rules)->validate();
    }
}
