<?php

namespace App\Modules\CalendarTraining;

use App\Modules\ResourcesCore\ResourceDomainException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class LearnerBookingRequestController
{
    public function __construct(
        private readonly LearnerBookingRequestService $requests,
    ) {}

    public function submit(Request $request, string $courseId, string $slotId): JsonResponse
    {
        $input = $this->fields($request->all(), ['publication_id']);
        $result = $this->requests->submit(
            $this->learnerSession($request),
            $request->session()->getId(),
            $courseId,
            (string) $input['publication_id'],
            $slotId,
            $this->ifMatch($request),
            $this->idempotencyKey($request),
            (string) $request->attributes->get('request_id'),
        );

        return response()->json($result, 201)
            ->header('Cache-Control', 'no-store')
            ->header('ETag', '"v'.(int) $result['version'].'"');
    }

    public function learnerIndex(Request $request, string $courseId): JsonResponse
    {
        return response()->json($this->requests->learnerIndex(
            $this->learnerSession($request),
            $request->session()->getId(),
            $courseId,
        ))->header('Cache-Control', 'no-store');
    }

    public function withdraw(Request $request, string $courseId, string $requestId): JsonResponse
    {
        $this->fields($request->all(), []);
        $result = $this->requests->withdraw(
            $this->learnerSession($request),
            $request->session()->getId(),
            $courseId,
            $requestId,
            $this->ifMatch($request),
            $this->idempotencyKey($request),
            (string) $request->attributes->get('request_id'),
        );

        return response()->json($result)
            ->header('Cache-Control', 'no-store')
            ->header('ETag', '"v'.(int) $result['version'].'"');
    }

    public function officeQueue(Request $request): JsonResponse
    {
        $status = $request->query('status', 'pending');
        if (! is_string($status) || ! in_array($status, ['pending', 'approved', 'rejected', 'withdrawn', 'conflict', 'all'], true)) {
            throw ValidationException::withMessages(['status' => ['Unsupported request status.']]);
        }

        return response()->json($this->requests->officeQueue($this->staffSession($request), $status === 'all' ? null : $status))
            ->header('Cache-Control', 'no-store');
    }

    public function approve(Request $request, string $requestId): JsonResponse
    {
        $this->fields($request->all(), []);
        $result = $this->requests->approve(
            $this->staffSession($request),
            $requestId,
            $this->ifMatch($request),
            $this->idempotencyKey($request),
            (string) $request->attributes->get('request_id'),
        );

        return response()->json($result)
            ->header('Cache-Control', 'no-store')
            ->header('ETag', '"v'.(int) $result['version'].'"');
    }

    public function reject(Request $request, string $requestId): JsonResponse
    {
        $input = $this->fields($request->all(), ['reason']);
        if (! is_string($input['reason']) || trim($input['reason']) === '' || mb_strlen(trim($input['reason'])) > 500) {
            throw ValidationException::withMessages(['reason' => ['A rejection reason is required.']]);
        }
        $result = $this->requests->reject(
            $this->staffSession($request),
            $requestId,
            $this->ifMatch($request),
            trim($input['reason']),
            $this->idempotencyKey($request),
            (string) $request->attributes->get('request_id'),
        );

        return response()->json($result)
            ->header('Cache-Control', 'no-store')
            ->header('ETag', '"v'.(int) $result['version'].'"');
    }

    private function learnerSession(Request $request): string
    {
        if (config('learner_booking.enabled', true) !== true) {
            throw ResourceDomainException::notFound();
        }
        $id = $request->session()->get('auth_session_id');
        if (! is_string($id) || ! Str::isUuid($id) || ! DB::table('auth_sessions as s')->join('users as u', 'u.id', '=', 's.user_id')
            ->where('s.id', $id)->whereNull('s.revoked_at')->where('s.token_or_framework_session_hash', hash('sha256', $request->session()->getId()))
            ->where('u.status', 'active')->exists()) {
            throw new AuthenticationException('Authenticated learner session required.');
        }

        return $id;
    }

    private function staffSession(Request $request): string
    {
        $id = $request->session()->get('auth_session_id');
        if (! is_string($id) || ! Str::isUuid($id) || ! DB::table('auth_sessions as s')->join('users as u', 'u.id', '=', 's.user_id')
            ->where('s.id', $id)->whereNull('s.revoked_at')->where('s.token_or_framework_session_hash', hash('sha256', $request->session()->getId()))
            ->where('u.status', 'active')->exists()) {
            throw new AuthenticationException('Authenticated application session required.');
        }

        return $id;
    }

    private function idempotencyKey(Request $request): string
    {
        $key = trim((string) $request->header('Idempotency-Key'));
        if (! Str::isUuid($key)) {
            throw ValidationException::withMessages(['Idempotency-Key' => ['A UUID Idempotency-Key header is required.']]);
        }

        return $key;
    }

    private function ifMatch(Request $request): int
    {
        if (preg_match('/^"v([1-9][0-9]{0,8})"$/D', (string) $request->header('If-Match'), $matches) !== 1) {
            throw ValidationException::withMessages(['If-Match' => ['An exact request version ETag is required.']]);
        }

        return (int) $matches[1];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<string>  $allowed
     * @return array<string, mixed>
     */
    private function fields(array $input, array $allowed): array
    {
        if (array_diff(array_keys($input), $allowed) !== []) {
            throw ValidationException::withMessages(['request' => ['Unknown request fields.']]);
        }
        foreach ($allowed as $field) {
            if (! array_key_exists($field, $input)) {
                throw ValidationException::withMessages([$field => ['This field is required.']]);
            }
        }

        return $input;
    }
}
