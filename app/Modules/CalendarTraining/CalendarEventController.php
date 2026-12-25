<?php

namespace App\Modules\CalendarTraining;

use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\ResourcesCore\ResourceIdempotency;
use Carbon\CarbonImmutable;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class CalendarEventController
{
    public function __construct(
        private readonly TenantAuthorizer $tenantAuthorizer,
        private readonly ResourceIdempotency $idempotency,
        private readonly CalendarEventService $calendar,
    ) {}

    public function context(Request $request): JsonResponse
    {
        $this->validatedInput($request->query(), []);

        return response()->json($this->calendar->context($this->sessionId($request)))
            ->header('Cache-Control', 'private, no-store');
    }

    public function list(Request $request): JsonResponse
    {
        /** @var array{from?:?string,to?:?string,student_id?:?string,staff_id?:?string,vehicle_id?:?string,location_id?:?string,event_type?:list<string>} $filters */
        $filters = $this->validatedInput($request->query(), [
            'from' => ['sometimes', 'nullable', 'date'],
            'to' => ['sometimes', 'nullable', 'date'],
            'student_id' => ['sometimes', 'nullable', 'uuid'],
            'staff_id' => ['sometimes', 'nullable', 'uuid'],
            'vehicle_id' => ['sometimes', 'nullable', 'uuid'],
            'location_id' => ['sometimes', 'nullable', 'uuid'],
            'event_type' => ['sometimes', 'array'],
            'event_type.*' => ['string'],
        ]);
        $hasFrom = ($filters['from'] ?? null) !== null;
        $hasTo = ($filters['to'] ?? null) !== null;
        if ($hasFrom !== $hasTo) {
            throw ValidationException::withMessages([
                'date_range' => ['Both from and to are required when filtering the calendar by date.'],
            ]);
        }
        if ($hasFrom) {
            $from = CarbonImmutable::parse((string) $filters['from']);
            $to = CarbonImmutable::parse((string) $filters['to']);
            if ($to <= $from || $from->diffInDays($to) > 93) {
                throw ValidationException::withMessages([
                    'date_range' => ['Choose a positive calendar range of no more than 93 days.'],
                ]);
            }
        }

        return response()->json($this->calendar->list($this->sessionId($request), $filters))
            ->header('Cache-Control', 'private, no-store');
    }

    public function subscriptionStatus(Request $request, string $instructorId, CalendarSubscriptionService $subscriptions): JsonResponse
    {
        $this->validatedInput($request->query(), []);

        return response()->json($subscriptions->status($this->sessionId($request), $instructorId))->header('Cache-Control', 'private, no-store');
    }

    public function changeSubscription(Request $request, string $instructorId, CalendarSubscriptionService $subscriptions): JsonResponse
    {
        /** @var array{enabled:bool} $input */
        $input = $this->validatedInput($request->all(), ['enabled' => ['required', 'boolean']]);

        return response()->json($subscriptions->change($this->sessionId($request), $instructorId, (bool) $input['enabled'], $this->requestId($request)))->header('Cache-Control', 'private, no-store');
    }

    public function exportDailyPlanPdf(Request $request, CalendarDailyPlanPdfService $pdf): StreamedResponse
    {
        /** @var array{date:string} $input */
        $input = $this->validatedInput($request->query(), [
            'date' => ['required', 'date_format:Y-m-d'],
        ]);
        $result = $pdf->download($this->sessionId($request), $input['date']);

        return response()->streamDownload(
            static function () use ($result): void {
                echo $result['bytes'];
            },
            $result['filename'],
            [
                'Content-Type' => 'application/pdf',
                'Cache-Control' => 'private, no-store',
                'X-Calendar-Timezone' => $result['timezone'],
                'X-Calendar-Row-Count' => (string) $result['row_count'],
            ],
        );
    }

    public function exportWeeklyDispatchPdf(Request $request, CalendarWeeklyDispatchPdfService $pdf): StreamedResponse
    {
        /** @var array{week_start:string} $input */
        $input = $this->validatedInput($request->query(), [
            'week_start' => ['required', 'date_format:Y-m-d'],
        ]);
        if (CarbonImmutable::createFromFormat('!Y-m-d', $input['week_start'])->isoWeekday() !== 1) {
            throw ValidationException::withMessages(['week_start' => ['Choose a Monday in the organization calendar timezone.']]);
        }
        $result = $pdf->download($this->sessionId($request), $input['week_start']);

        return response()->streamDownload(
            static function () use ($result): void {
                echo $result['bytes'];
            },
            $result['filename'],
            [
                'Content-Type' => 'application/pdf',
                'Cache-Control' => 'private, no-store',
                'X-Calendar-Timezone' => $result['timezone'],
                'X-Calendar-Row-Count' => (string) $result['row_count'],
            ],
        );
    }

    public function exportIcs(Request $request, CalendarIcsExporter $exporter): Response
    {
        /** @var array{from:string,to:string,staff_id?:?string} $input */
        $input = $this->validatedInput($request->query(), [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d'],
            'staff_id' => ['sometimes', 'nullable', 'uuid'],
        ]);

        return response($exporter->export($this->sessionId($request), $input['from'], $input['to'], $input['staff_id'] ?? null), 200, [
            'Content-Type' => 'text/calendar; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="osk-calendar.ics"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function create(Request $request): JsonResponse
    {
        /** @var array{event_type:string,name?:?string,starts_at:string,ends_at:string,student_id?:?string,instructor_id?:?string,vehicle_id?:?string,location_id?:?string,custom_meeting_place?:?string} $input */
        $input = $this->validatedInput($request->all(), $this->eventRules(true));
        $authSessionId = $this->sessionId($request);
        $organizationId = $this->tenantAuthorizer->activeMembershipForSession($authSessionId)['organization_id'];

        $result = $this->idempotency->execute(
            $organizationId,
            'calendar.events.create',
            $this->idempotencyKey($request),
            $input,
            function () use ($authSessionId, $input, $request): array {
                $body = $this->calendar->create($authSessionId, $input, $this->requestId($request));

                return ['status' => 201, 'resource_type' => 'calendar_event', 'resource_id' => (string) $body['id'], 'body' => $body];
            },
        );

        return response()->json($result['body'], $result['status'])
            ->header('ETag', $this->calendar->etag($result['body']));
    }

    public function get(Request $request, string $eventId): JsonResponse
    {
        $body = $this->calendar->get($this->sessionId($request), $eventId);

        return response()->json($body)->header('ETag', $this->calendar->etag($body));
    }

    public function update(Request $request, string $eventId): JsonResponse
    {
        /** @var array{event_type?:string,name?:?string,starts_at?:string,ends_at?:string,student_id?:?string,instructor_id?:?string,vehicle_id?:?string,location_id?:?string,custom_meeting_place?:?string} $input */
        $input = $this->validatedInput($request->all(), $this->eventRules(false));
        $body = $this->calendar->update(
            $this->sessionId($request),
            $eventId,
            $input,
            $this->requestId($request),
            $request->header('If-Match'),
        );

        return response()->json($body)->header('ETag', $this->calendar->etag($body));
    }

    public function cancel(Request $request, string $eventId): JsonResponse
    {
        /** @var array{reason?:?string} $input */
        $input = $this->validatedInput($request->all(), ['reason' => ['sometimes', 'nullable', 'string', 'max:1000']]);

        return $this->terminal(
            $request,
            $eventId,
            'calendar.events.cancel',
            ['reason' => $input['reason'] ?? null, 'if_match' => $request->header('If-Match')],
            fn (string $authSessionId): array => $this->calendar->cancel(
                $authSessionId,
                $eventId,
                $input['reason'] ?? null,
                $this->requestId($request),
                $request->header('If-Match'),
            ),
        );
    }

    public function complete(Request $request, string $eventId): JsonResponse
    {
        $this->validatedInput($request->all(), []);

        return $this->terminal(
            $request,
            $eventId,
            'calendar.events.complete',
            ['if_match' => $request->header('If-Match')],
            fn (string $authSessionId): array => $this->calendar->complete(
                $authSessionId,
                $eventId,
                $this->requestId($request),
                $request->header('If-Match'),
            ),
        );
    }

    /**
     * @param  array<string,mixed>  $payload
     * @param  callable(string):array<string,mixed>  $callback
     */
    private function terminal(Request $request, string $eventId, string $operation, array $payload, callable $callback): JsonResponse
    {
        $authSessionId = $this->sessionId($request);
        $organizationId = $this->tenantAuthorizer->activeMembershipForSession($authSessionId)['organization_id'];

        $result = $this->idempotency->execute(
            $organizationId,
            $operation,
            $this->idempotencyKey($request),
            ['event_id' => $eventId, ...$payload],
            function () use ($authSessionId, $callback): array {
                $body = $callback($authSessionId);

                return ['status' => 200, 'resource_type' => 'calendar_event', 'resource_id' => (string) $body['id'], 'body' => $body];
            },
        );

        return response()->json($result['body'], $result['status'])
            ->header('ETag', $this->calendar->etag($result['body']));
    }

    /** @return array<string,array<int,string>> */
    private function eventRules(bool $create): array
    {
        $required = $create ? 'required' : 'sometimes';

        return [
            'event_type' => [$required, 'string', 'in:general_event'],
            'name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'starts_at' => [$required, 'date'],
            'ends_at' => [$required, 'date'],
            'student_id' => ['sometimes', 'nullable', 'uuid'],
            'instructor_id' => ['sometimes', 'nullable', 'uuid'],
            'vehicle_id' => ['sometimes', 'nullable', 'uuid'],
            'location_id' => ['sometimes', 'nullable', 'uuid'],
            'custom_meeting_place' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @param  array<string,mixed>  $input
     * @param  array<string,mixed>  $rules
     * @return array<string,mixed>
     */
    private function validatedInput(array $input, array $rules): array
    {
        $allowedRoots = array_values(array_unique(array_map(
            static function (string $key): string {
                $dot = strpos($key, '.');

                return $dot === false ? $key : substr($key, 0, $dot);
            },
            array_keys($rules),
        )));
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
