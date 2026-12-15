<?php

namespace App\Modules\CalendarTraining;

use App\Modules\ResourcesCore\ResourceDomainException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class LearnerBookingController
{
    public function __construct(
        private readonly LearnerBookingScopeAuthorizer $scope,
        private readonly LearnerBookingService $booking,
    ) {}

    public function courses(Request $request): JsonResponse
    {
        $session = $this->sessionId($request);
        $input = $this->validateFields($request->query(), [
            'after' => ['sometimes', 'uuid'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        return response()->json($this->scope->listCourses(
            $session, $request->session()->getId(),
            isset($input['after']) ? (string) $input['after'] : null,
            (int) ($input['limit'] ?? 50),
        ))->header('Cache-Control', 'no-store');
    }

    public function bookings(Request $request, string $courseId): JsonResponse
    {
        $session = $this->sessionId($request);
        $input = $this->validateFields($request->query(), [
            'after' => ['sometimes', 'uuid'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        return response()->json($this->scope->listBookings(
            $session, $request->session()->getId(), $courseId,
            isset($input['after']) ? (string) $input['after'] : null,
            (int) ($input['limit'] ?? 50),
        ))->header('Cache-Control', 'no-store');
    }

    public function offers(Request $request, string $courseId): JsonResponse
    {
        $session = $this->sessionId($request);
        $this->validateFields($request->query(), []);

        return response()->json($this->scope->listPublishedSlots(
            $session, $request->session()->getId(), $courseId,
        ))->header('Cache-Control', 'no-store');
    }

    public function upcoming(Request $request, string $courseId): JsonResponse
    {
        $session = $this->sessionId($request);
        $this->validateFields($request->query(), []);

        return response()->json($this->scope->listUpcomingPracticalSessions(
            $session, $request->session()->getId(), $courseId,
        ))->header('Cache-Control', 'no-store');
    }

    public function book(Request $request, string $courseId, string $slotId): JsonResponse
    {
        $session = $this->sessionId($request);
        try {
            $actor = $this->scope->requireAuditIdentity($session, $request->session()->getId(), $courseId);
        } catch (AuthenticationException) {
            // A revoked learner session must not reveal whether the targeted course or slot exists.
            // Keep the lower-level service's authentication failure intact for non-HTTP callers.
            throw ResourceDomainException::notFound();
        }
        $input = $this->validateFields($request->all(), ['publication_id' => ['required', 'uuid']]);
        $key = trim((string) $request->header('Idempotency-Key'));
        if (! Str::isUuid($key)) {
            throw ValidationException::withMessages(['Idempotency-Key' => ['A UUID Idempotency-Key header is required.']]);
        }
        $tag = (string) $request->header('If-Match');
        if (preg_match('/^"v([1-9][0-9]{0,8})"$/D', $tag, $match) !== 1) {
            throw ValidationException::withMessages(['If-Match' => ['An exact published slot version ETag is required.']]);
        }
        $policy = app(LearnerBookingPolicy::class)->forOrganization($actor['organization_id']);
        if ($policy['mode'] !== 'instant') {
            throw ResourceDomainException::rule('This school requires office approval for learner booking requests.');
        }
        $result = $this->booking->book(
            $session, $request->session()->getId(), $courseId, (string) $input['publication_id'], $slotId,
            (int) $match[1], $key, (string) $request->attributes->get('request_id'),
        );

        return response()->json($result, 201)->header('Cache-Control', 'no-store')
            ->header('ETag', '"v'.(int) $result['slot_version'].'"');
    }

    public function reschedule(Request $request, string $courseId, string $slotId): JsonResponse
    {
        $session = $this->sessionId($request);
        $input = $this->validateFields($request->all(), [
            'publication_id' => ['required', 'uuid'],
            'new_slot_id' => ['required', 'uuid'],
            'new_slot_version' => ['required', 'integer', 'min:1', 'max:999999999'],
        ]);
        $key = trim((string) $request->header('Idempotency-Key'));
        if (! Str::isUuid($key)) {
            throw ValidationException::withMessages(['Idempotency-Key' => ['A UUID Idempotency-Key header is required.']]);
        }
        $tag = (string) $request->header('If-Match');
        if (preg_match('/^"v([1-9][0-9]{0,8})"$/D', $tag, $match) !== 1) {
            throw ValidationException::withMessages(['If-Match' => ['An exact current booking version ETag is required.']]);
        }
        $result = $this->booking->reschedule(
            $session, $request->session()->getId(), $courseId, $slotId, (int) $match[1],
            (string) $input['publication_id'], (string) $input['new_slot_id'], (int) $input['new_slot_version'],
            $key, (string) $request->attributes->get('request_id'),
        );

        return response()->json($result)->header('Cache-Control', 'no-store')
            ->header('ETag', '"v'.(int) $result['slot_version'].'"');
    }

    public function cancel(Request $request, string $courseId, string $slotId): JsonResponse
    {
        $session = $this->sessionId($request);
        $this->validateFields($request->all(), []);
        $key = trim((string) $request->header('Idempotency-Key'));
        if (! Str::isUuid($key)) {
            throw ValidationException::withMessages(['Idempotency-Key' => ['A UUID Idempotency-Key header is required.']]);
        }
        $tag = (string) $request->header('If-Match');
        if (preg_match('/^"v([1-9][0-9]{0,8})"$/D', $tag, $match) !== 1) {
            throw ValidationException::withMessages(['If-Match' => ['An exact slot version ETag is required.']]);
        }
        $result = $this->booking->cancel($session, $request->session()->getId(), $courseId, $slotId, (int) $match[1], $key, (string) $request->attributes->get('request_id'));

        return response()->json($result)->header('Cache-Control', 'no-store')->header('ETag', '"v'.(int) $result['slot_version'].'"');
    }

    private function sessionId(Request $request): string
    {
        if (config('learner_booking.enabled', true) !== true) {
            throw ResourceDomainException::notFound();
        }

        $session = $request->session()->get('auth_session_id');
        if (! is_string($session) || $session === '') {
            throw new AuthenticationException('Authenticated learner session required.');
        }

        return $session;
    }

    /**
     * @param  array<string,mixed>  $input
     * @param  array<string,mixed>  $rules
     * @return array<string,mixed>
     */
    private function validateFields(array $input, array $rules): array
    {
        if (array_diff(array_keys($input), array_keys($rules)) !== []) {
            throw ValidationException::withMessages(['request' => ['Unknown request fields.']]);
        }

        return Validator::make($input, $rules)->validate();
    }
}
