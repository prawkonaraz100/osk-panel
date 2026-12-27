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

final class RecurringDrivingLessonSeriesController
{
    public function __construct(
        private readonly TenantAuthorizer $tenantAuthorizer,
        private readonly ResourceIdempotency $idempotency,
        private readonly RecurringDrivingLessonSeriesService $series,
    ) {}

    public function create(Request $request): JsonResponse
    {
        $input = $this->validated($request, [
            'course_enrollment_id' => ['required', 'uuid'], 'starts_at' => ['required', 'date'], 'ends_at' => ['required', 'date'],
            'weeks' => ['required', 'integer', 'min:2', 'max:12'], 'weekdays' => ['sometimes', 'array', 'min:1', 'max:7'],
            'weekdays.*' => ['required', 'integer', 'min:1', 'max:7', 'distinct'], 'instructor_id' => ['required', 'uuid'],
            'vehicle_id' => ['sometimes', 'nullable', 'uuid'], 'location_id' => ['sometimes', 'nullable', 'uuid'],
            'display_name' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);
        $sessionId = $this->sessionId($request);
        $organizationId = $this->tenantAuthorizer->activeMembershipForSession($sessionId)['organization_id'];
        $result = $this->idempotency->execute($organizationId, 'calendar.driving_lessons.create_series', $this->idempotencyKey($request), $input,
            function () use ($sessionId, $input, $request): array {
                $body = $this->series->create($sessionId, $input, $this->requestId($request));

                return ['status' => 201, 'resource_type' => 'training_session_series', 'resource_id' => $body['series_id'], 'body' => $body];
            });

        return response()->json($result['body'], $result['status']);
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->series->list($this->sessionId($request)));
    }

    public function show(Request $request, string $seriesId): JsonResponse
    {
        return response()->json($this->series->show($this->sessionId($request), $seriesId));
    }

    public function preview(Request $request, string $seriesId): JsonResponse
    {
        $input = $this->validated($request, [
            'operation' => ['required', 'string', 'in:reschedule,cancel'],
            'reason' => ['required_if:operation,cancel', 'nullable', 'string', 'max:1000'],
            'updates' => ['required', 'array', 'min:1', 'max:24'],
            'updates.*' => ['required', 'array'],
            'updates.*.training_session_id' => ['required', 'uuid', 'distinct'],
            'updates.*.version' => ['required', 'integer', 'min:1'],
            'updates.*.starts_at' => ['required_if:operation,reschedule', 'date'],
            'updates.*.ends_at' => ['required_if:operation,reschedule', 'date'],
            'updates.*.instructor_id' => ['required_if:operation,reschedule', 'uuid'],
            'updates.*.vehicle_id' => ['sometimes', 'nullable', 'uuid'],
            'updates.*.location_id' => ['sometimes', 'nullable', 'uuid'],
        ]);
        $allowedUpdateFields = $input['operation'] === 'reschedule'
            ? ['training_session_id', 'version', 'starts_at', 'ends_at', 'instructor_id', 'vehicle_id', 'location_id']
            : ['training_session_id', 'version'];
        foreach ($input['updates'] as $index => $update) {
            $unknown = array_diff(array_keys($update), $allowedUpdateFields);
            if ($unknown !== []) {
                throw ValidationException::withMessages(["updates.{$index}" => ['Unknown fields: '.implode(', ', $unknown)]]);
            }
        }

        return response()->json($this->series->preview($this->sessionId($request), $seriesId, $input['operation'], $input['updates'], $input['reason'] ?? null));
    }

    public function reschedule(Request $request, string $seriesId): JsonResponse
    {
        $input = $this->validated($request, [
            'expected_series_version' => ['required', 'integer', 'min:1'],
            'updates' => ['required', 'array', 'min:1', 'max:24'],
            'updates.*' => ['required', 'array:training_session_id,version,starts_at,ends_at,instructor_id,vehicle_id,location_id'],
            'updates.*.training_session_id' => ['required', 'uuid', 'distinct'],
            'updates.*.version' => ['required', 'integer', 'min:1'],
            'updates.*.starts_at' => ['required', 'date'], 'updates.*.ends_at' => ['required', 'date'],
            'updates.*.instructor_id' => ['required', 'uuid'], 'updates.*.vehicle_id' => ['present', 'nullable', 'uuid'],
            'updates.*.location_id' => ['present', 'nullable', 'uuid'],
        ]);
        try {
            return $this->execute($request, $seriesId, 'calendar.driving_lessons.series_reschedule', $input,
                fn (string $sessionId): array => $this->series->reschedule($sessionId, $seriesId, (int) $input['expected_series_version'], $input['updates'], $this->requestId($request)));
        } catch (RecurringLessonSeriesConflictException $exception) {
            return response()->json(['code' => 'RECURRING_SERIES_CONFLICT', 'message' => $exception->getMessage(), 'results' => $exception->results], 409);
        }
    }

    public function cancel(Request $request, string $seriesId): JsonResponse
    {
        $input = $this->validated($request, [
            'expected_series_version' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'min:1', 'max:1000'],
            'updates' => ['required', 'array', 'min:1', 'max:24'], 'updates.*' => ['required', 'array:training_session_id,version'],
            'updates.*.training_session_id' => ['required', 'uuid', 'distinct'], 'updates.*.version' => ['required', 'integer', 'min:1'],
        ]);
        try {
            return $this->execute($request, $seriesId, 'calendar.driving_lessons.series_cancel', $input,
                fn (string $sessionId): array => $this->series->cancelOccurrences($sessionId, $seriesId, (int) $input['expected_series_version'], $input['updates'], (string) $input['reason'], $this->requestId($request)));
        } catch (RecurringLessonSeriesConflictException $exception) {
            return response()->json(['code' => 'RECURRING_SERIES_CONFLICT', 'message' => $exception->getMessage(), 'results' => $exception->results], 409);
        }
    }

    /** @param array<string,mixed> $input */
    private function execute(Request $request, string $seriesId, string $operation, array $input, callable $callback): JsonResponse
    {
        $sessionId = $this->sessionId($request);
        $organizationId = $this->tenantAuthorizer->activeMembershipForSession($sessionId)['organization_id'];
        $result = $this->idempotency->execute($organizationId, $operation, $this->idempotencyKey($request),
            ['series_id' => $seriesId, ...$input],
            function () use ($sessionId, $callback, $seriesId): array {
                $body = $callback($sessionId);

                return ['status' => 200, 'resource_type' => 'training_session_series', 'resource_id' => $seriesId, 'body' => $body];
            });

        return response()->json($result['body'], $result['status']);
    }

    /**
     * @param  array<string,array<int,string>>  $rules
     * @return array<string,mixed>
     */
    private function validated(Request $request, array $rules): array
    {
        $input = $request->all();
        $allowedRoots = array_values(array_unique(array_map(static function (string $key): string {
            $dot = strpos($key, '.');

            return $dot === false ? $key : substr($key, 0, $dot);
        }, array_keys($rules))));
        $unknown = array_values(array_diff(array_keys($input), $allowedRoots));
        if ($unknown !== []) {
            throw ValidationException::withMessages(['request' => ['Unknown fields: '.implode(', ', $unknown)]]);
        }

        return Validator::make($input, $rules)->validate();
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
            throw ValidationException::withMessages(['Idempotency-Key' => ['A UUID Idempotency-Key header is required.']]);
        }

        return $key;
    }

    private function requestId(Request $request): string
    {
        return (string) $request->attributes->get('request_id');
    }
}
