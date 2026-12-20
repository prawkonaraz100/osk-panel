<?php

namespace App\Modules\CalendarTraining;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class CalendarWorktimeController
{
    public function __construct(private readonly WorkTimeEntryService $worktime) {}

    public function access(Request $request): JsonResponse
    {
        return response()->json($this->worktime->access($this->sessionId($request)))
            ->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $request): JsonResponse
    {
        $input = $this->validated($request->query(), [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d'],
            'staff_id' => ['sometimes', 'nullable', 'uuid'],
            'status' => ['sometimes', 'in:all,recorded,voided'],
        ]);

        return response()->json($this->worktime->index(
            $this->sessionId($request), $input['from'], $input['to'], $input['staff_id'] ?? null, $input['status'] ?? 'all',
        ))->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request): JsonResponse
    {
        $input = $this->validated($request->all(), [
            'staff_profile_id' => ['required', 'uuid'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'break_minutes' => ['required', 'integer', 'min:0'],
        ]);
        /** @var array{staff_profile_id:string,starts_at:string,ends_at:string,break_minutes:int} $input */
        $body = $this->worktime->create($this->sessionId($request), $input, $this->requestId($request));

        return response()->json($body, 201)->header('ETag', $this->etag($body));
    }

    public function update(Request $request, string $entryId): JsonResponse
    {
        $input = $this->validated($request->all(), [
            'staff_profile_id' => ['sometimes', 'uuid'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'break_minutes' => ['required', 'integer', 'min:0'],
            'reason_code' => ['required', 'string', 'in:operator_error,source_document,supervisor_review'],
        ]);
        $body = $this->worktime->update(
            $this->sessionId($request), $entryId, $this->expectedVersion($request),
            array_diff_key($input, ['reason_code' => true]), $this->requestId($request), $input['reason_code'],
        );

        return response()->json($body)->header('ETag', $this->etag($body));
    }

    public function void(Request $request, string $entryId): JsonResponse
    {
        $input = $this->validated($request->all(), [
            'reason_code' => ['required', 'string', 'in:duplicate,entered_in_error,source_invalid,supervisor_review'],
        ]);
        $body = $this->worktime->void(
            $this->sessionId($request), $entryId, $this->expectedVersion($request), $this->requestId($request), $input['reason_code'],
        );

        return response()->json($body)->header('ETag', $this->etag($body));
    }

    public function history(Request $request, string $entryId): JsonResponse
    {
        return response()->json($this->worktime->history($this->sessionId($request), $entryId))
            ->header('Cache-Control', 'private, no-store');
    }

    private function sessionId(Request $request): string
    {
        $sessionId = $request->session()->get('auth_session_id');
        if (! is_string($sessionId) || $sessionId === '') {
            throw new AuthenticationException('Authenticated application session required.');
        }

        return $sessionId;
    }

    private function requestId(Request $request): string
    {
        $requestId = $request->attributes->get('request_id');

        return is_string($requestId) && Str::isUuid($requestId) ? $requestId : (string) Str::uuid7();
    }

    private function expectedVersion(Request $request): int
    {
        $header = trim((string) $request->header('If-Match'));
        if (! preg_match('/^"v([1-9][0-9]*)"$/', $header, $matches)) {
            throw ValidationException::withMessages(['If-Match' => ['A current work-time ETag is required.']]);
        }

        return (int) $matches[1];
    }

    /** @param array<string,mixed> $input
     * @param  array<string,list<string>>  $rules
     * @return array<string,mixed>
     */
    private function validated(array $input, array $rules): array
    {
        $allowed = array_keys($rules);
        $unknown = array_diff(array_keys($input), $allowed);
        if ($unknown !== []) {
            throw ValidationException::withMessages(['request' => ['Unknown fields: '.implode(', ', $unknown)]]);
        }

        return Validator::make($input, $rules)->validate();
    }

    /** @param array<string,mixed> $body */
    private function etag(array $body): string
    {
        return '"v'.(int) $body['version'].'"';
    }
}
