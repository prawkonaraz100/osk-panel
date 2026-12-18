<?php

namespace App\Modules\CalendarTraining;

use App\Modules\ResourcesCore\ResourceDomainException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class LearnerSlotPublicationController
{
    public function __construct(
        private readonly LearnerSlotPublicationService $publications,
        private readonly LearnerSlotPublicationPreflight $preflight,
        private readonly LearnerBookingFeatureAccess $featureAccess,
    ) {}

    public function inspect(Request $request, string $slotId): JsonResponse
    {
        $session = $this->sessionId($request);
        $this->validateFields($request->query(), []);

        return response()->json($this->publications->inspect($session, $slotId))
            ->header('Cache-Control', 'no-store');
    }

    public function preview(Request $request, string $slotId): JsonResponse
    {
        $session = $this->sessionId($request);
        $input = $this->validateFields($request->query(), [
            'driving_category_id' => ['required', 'uuid'],
            'slot_version' => ['required', 'integer', 'min:1', 'max:999999999'],
        ]);

        return response()->json($this->preflight->preview(
            $session, $slotId, (string) $input['driving_category_id'], (int) $input['slot_version'],
        ))->header('Cache-Control', 'no-store');
    }

    public function publish(Request $request, string $slotId): JsonResponse
    {
        $session = $this->sessionId($request);
        $input = $this->validateFields($request->all(), [
            'driving_category_id' => ['required', 'uuid'],
        ]);
        if (preg_match('/^"v([1-9][0-9]{0,8})"$/D', (string) $request->header('If-Match'), $match) !== 1) {
            throw ValidationException::withMessages([
                'If-Match' => ['An exact slot version ETag is required.'],
            ]);
        }

        return response()->json($this->publications->publish(
            $session, $slotId, (string) $input['driving_category_id'], (int) $match[1],
            $this->idempotencyKey($request), (string) $request->attributes->get('request_id'),
        ))->header('Cache-Control', 'no-store');
    }

    public function previewBulk(Request $request): JsonResponse
    {
        $session = $this->sessionId($request);
        $items = $this->bulkItems($request);
        $preview = array_map(
            fn (array $item): array => $this->preflight->preview(
                $session,
                $item['slot_id'],
                $item['driving_category_id'],
                $item['slot_version'],
            ),
            $items,
        );

        return response()->json(['count' => count($preview), 'items' => $preview])
            ->header('Cache-Control', 'no-store');
    }

    public function publishBulk(Request $request): JsonResponse
    {
        $session = $this->sessionId($request);
        $items = $this->bulkItems($request);

        return response()->json($this->publications->publishMany(
            $session,
            $items,
            $this->idempotencyKey($request),
            (string) $request->attributes->get('request_id'),
        ))->header('Cache-Control', 'no-store');
    }

    /**
     * @return list<array{slot_id:string,slot_version:int,driving_category_id:string}>
     */
    private function bulkItems(Request $request): array
    {
        $input = $request->all();
        if (array_diff(array_keys($input), ['items']) !== []) {
            throw ValidationException::withMessages(['request' => ['Unknown request fields.']]);
        }
        if (is_array($input['items'] ?? null)) {
            foreach ($input['items'] as $item) {
                if (! is_array($item) || array_diff(array_keys($item), ['slot_id', 'slot_version', 'driving_category_id']) !== []) {
                    throw ValidationException::withMessages(['items' => ['Each item must contain only slot_id, slot_version and driving_category_id.']]);
                }
            }
        }

        $validated = Validator::make($input, [
            'items' => ['required', 'array', 'min:1', 'max:25'],
            'items.*.slot_id' => ['required', 'uuid', 'distinct'],
            'items.*.slot_version' => ['required', 'integer', 'min:1', 'max:999999999'],
            'items.*.driving_category_id' => ['required', 'uuid'],
        ])->validate();

        /** @var list<array{slot_id:string,slot_version:int|string,driving_category_id:string}> $validatedItems */
        $validatedItems = $validated['items'];

        return array_map(
            static fn (array $item): array => [
                'slot_id' => (string) $item['slot_id'],
                'slot_version' => (int) $item['slot_version'],
                'driving_category_id' => (string) $item['driving_category_id'],
            ],
            $validatedItems,
        );
    }

    public function withdraw(Request $request, string $slotId, string $publicationId): JsonResponse
    {
        $session = $this->sessionId($request);
        $this->validateFields($request->all(), []);

        return response()->json($this->publications->withdraw(
            $session, $slotId, $publicationId, $this->idempotencyKey($request),
            (string) $request->attributes->get('request_id'),
        ))->header('Cache-Control', 'no-store');
    }

    private function sessionId(Request $request): string
    {
        if (config('learner_booking.enabled', false) !== true) {
            throw ResourceDomainException::notFound();
        }

        $session = $request->session()->get('auth_session_id');
        if (! is_string($session) || ! Str::isUuid($session)
            || ! DB::table('auth_sessions as s')
                ->join('users as u', 'u.id', '=', 's.user_id')
                ->where('s.id', $session)
                ->whereNull('s.revoked_at')
                ->where('s.token_or_framework_session_hash', hash('sha256', $request->session()->getId()))
                ->where('u.status', 'active')
                ->exists()) {
            throw new AuthenticationException('Authenticated application session required.');
        }

        if (! $this->featureAccess->isEnabledForCurrentSession($session, $request->session()->getId())) {
            throw ResourceDomainException::notFound();
        }

        return $session;
    }

    private function idempotencyKey(Request $request): string
    {
        $key = trim((string) $request->header('Idempotency-Key'));
        if (! Str::isUuid($key)) {
            throw ValidationException::withMessages([
                'Idempotency-Key' => ['A UUID Idempotency-Key header is required.'],
            ]);
        }

        return $key;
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
