<?php

namespace App\Modules\CalendarTraining;

use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\ResourcesCore\ResourceIdempotency;
use Carbon\CarbonImmutable;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class AvailabilitySlotController
{
    public function __construct(
        private readonly TenantAuthorizer $tenantAuthorizer,
        private readonly ResourceIdempotency $idempotency,
        private readonly AvailabilitySlotService $slots,
        private readonly AvailabilityFormalizationService $formalization,
    ) {}

    public function list(Request $request): JsonResponse
    {
        /** @var array{from?:?string,to?:?string,staff_id?:?string,vehicle_id?:?string,location_id?:?string,student_id?:?string} $filters */
        $filters = $this->validatedInput($request->query(), [
            'from' => ['sometimes', 'nullable', 'date'],
            'to' => ['sometimes', 'nullable', 'date'],
            'staff_id' => ['sometimes', 'nullable', 'uuid'],
            'vehicle_id' => ['sometimes', 'nullable', 'uuid'],
            'location_id' => ['sometimes', 'nullable', 'uuid'],
            'student_id' => ['sometimes', 'nullable', 'uuid'],
        ]);

        if (($filters['from'] ?? null) !== null && ($filters['to'] ?? null) !== null) {
            $from = CarbonImmutable::parse($filters['from']);
            $to = CarbonImmutable::parse($filters['to']);
            if (! $to->greaterThan($from) || $from->diffInDays($to) > 90) {
                throw ValidationException::withMessages([
                    'to' => ['Availability search range must be after its start and no longer than 90 days.'],
                ]);
            }
        }

        return response()->json($this->slots->list($this->sessionId($request), $filters));
    }

    public function create(Request $request): JsonResponse
    {
        /** @var array{instructor_id?:?string,vehicle_id?:?string,location_id?:?string,starts_at:string,ends_at:string} $input */
        $input = $this->validatedInput($request->all(), $this->slotRules(true));
        $authSessionId = $this->sessionId($request);
        $organizationId = $this->tenantAuthorizer->activeMembershipForSession($authSessionId)['organization_id'];

        $result = $this->idempotency->execute(
            $organizationId,
            'availability.create',
            $this->idempotencyKey($request),
            $input,
            function () use ($authSessionId, $input, $request): array {
                $body = $this->slots->create($authSessionId, $input, $this->requestId($request));

                return ['status' => 201, 'resource_type' => 'availability_slot', 'resource_id' => (string) $body['id'], 'body' => $body];
            },
        );

        return response()->json($result['body'], $result['status'])
            ->header('ETag', $this->slots->etag($result['body']));
    }

    public function instructorAbsences(Request $request, string $instructorId, InstructorAbsenceService $absences): JsonResponse
    {
        if ($request->query('preview') === '1') {
            $input = $this->validatedInput($request->query(), [
                'preview' => ['required', 'in:1'],
                'from' => ['required', 'date'],
                'to' => ['required', 'date', 'after:from'],
            ]);

            return response()->json($absences->previewConflicts(
                $this->sessionId($request),
                $instructorId,
                (string) $input['from'],
                (string) $input['to'],
            ));
        }

        $this->validatedInput($request->query(), []);

        return response()->json($absences->read($this->sessionId($request), $instructorId));
    }

    public function replaceInstructorAbsences(Request $request, string $instructorId, InstructorAbsenceService $absences): JsonResponse
    {
        /** @var array{intervals:list<array{starts_at:string,ends_at:string}>} $input */
        $input = $this->validatedInput($request->all(), [
            'intervals' => ['present', 'array', 'list', 'max:100'],
            'intervals.*' => ['required', 'array:starts_at,ends_at'],
            'intervals.*.starts_at' => ['required', 'date_format:Y-m-d\\TH:i:sP'],
            'intervals.*.ends_at' => ['required', 'date_format:Y-m-d\\TH:i:sP'],
        ]);

        return response()->json($absences->replace($this->sessionId($request), $instructorId, $input['intervals'], $this->requestId($request)));
    }

    public function resolveInstructorAbsences(Request $request, string $instructorId, InstructorAbsenceService $absences): JsonResponse
    {
        $input = $this->validatedInput($request->all(), [
            'intervals' => ['present', 'array', 'list', 'max:100'],
            'intervals.*' => ['required', 'array:starts_at,ends_at'],
            'intervals.*.starts_at' => ['required', 'date_format:Y-m-d\\TH:i:sP'],
            'intervals.*.ends_at' => ['required', 'date_format:Y-m-d\\TH:i:sP'],
            'updates' => ['present', 'array', 'list', 'max:20'],
            'updates.*' => ['required', 'array:training_session_id,version,starts_at,ends_at,instructor_id,vehicle_id,location_id'],
            'updates.*.training_session_id' => ['required', 'uuid', 'distinct'],
            'updates.*.version' => ['required', 'integer', 'min:1'],
            'updates.*.starts_at' => ['required', 'date'],
            'updates.*.ends_at' => ['required', 'date'],
            'updates.*.instructor_id' => ['required', 'uuid'],
            'updates.*.vehicle_id' => ['present', 'nullable', 'uuid'],
            'updates.*.location_id' => ['present', 'nullable', 'uuid'],
        ]);
        $sessionId = $this->sessionId($request);
        $organizationId = $this->tenantAuthorizer->activeMembershipForSession($sessionId)['organization_id'];

        $result = $this->idempotency->execute(
            $organizationId,
            'calendar.instructor_absence.resolve',
            $this->idempotencyKey($request),
            ['instructor_id' => $instructorId, ...$input],
            function () use ($sessionId, $instructorId, $input, $request, $absences): array {
                $body = $absences->resolveAndReplace(
                    $sessionId,
                    $instructorId,
                    $input['intervals'],
                    $input['updates'],
                    $this->requestId($request),
                );

                return [
                    'status' => 200,
                    'resource_type' => 'instructor_absence_resolution',
                    'resource_id' => $instructorId,
                    'body' => $body,
                ];
            },
        );

        return response()->json($result['body'], $result['status']);
    }

    public function weeklyTemplate(Request $request, string $instructorId, InstructorWeeklyTemplateService $templates): JsonResponse
    {
        return response()->json($templates->read($this->sessionId($request), $instructorId));
    }

    public function replaceWeeklyTemplate(Request $request, string $instructorId, InstructorWeeklyTemplateService $templates): JsonResponse
    {
        /** @var array{intervals:list<array{day:int,start:string,end:string}>} $input */
        $input = $this->validatedInput($request->all(), [
            'intervals' => ['present', 'array', 'list', 'max:28'],
            'intervals.*' => ['required', 'array:day,start,end'],
            'intervals.*.day' => ['required', 'integer', 'min:1', 'max:7'],
            'intervals.*.start' => ['required', 'date_format:H:i'],
            'intervals.*.end' => ['required', 'date_format:H:i'],
        ]);
        $intervals = array_map(static fn (array $interval): array => [
            'day' => (int) $interval['day'],
            'start' => $interval['start'],
            'end' => $interval['end'],
        ], $input['intervals']);

        return response()->json($templates->replace($this->sessionId($request), $instructorId, $intervals, $this->requestId($request)));
    }

    public function generateFromTemplate(Request $request, string $instructorId, TemplateAvailabilityGenerator $generator): JsonResponse
    {
        /** @var array{from:string,to:string,duration_minutes:int,vehicle_id?:?string,location_id?:?string} $input */
        $input = $this->validatedInput($request->all(), [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d'],
            'duration_minutes' => ['required', 'integer', 'min:30', 'max:180'],
            'vehicle_id' => ['sometimes', 'nullable', 'uuid'],
            'location_id' => ['sometimes', 'nullable', 'uuid'],
        ]);
        $sessionId = $this->sessionId($request);
        $actor = $this->tenantAuthorizer->activeMembershipForSession($sessionId);
        $result = $this->idempotency->execute(
            $actor['organization_id'],
            'availability.generate_from_template',
            $this->idempotencyKey($request),
            ['membership_id' => $actor['id'], 'instructor_id' => $instructorId, ...$input],
            function () use ($sessionId, $instructorId, $input, $request, $generator, $actor): array {
                $body = $generator->generate($sessionId, $instructorId, $input, $this->requestId($request));

                return ['status' => 201, 'resource_type' => 'organization', 'resource_id' => $actor['organization_id'], 'body' => $body];
            },
        );

        return response()->json($result['body'], $result['status']);
    }

    public function generateWeekly(Request $request, WeeklyAvailabilityService $weekly): JsonResponse
    {
        /** @var array{instructor_id:string,vehicle_id?:?string,location_id?:?string,starts_at:string,ends_at:string,weeks:int} $input */
        $input = $this->validatedInput($request->all(), [
            'instructor_id' => ['required', 'uuid'],
            'vehicle_id' => ['sometimes', 'nullable', 'uuid'],
            'location_id' => ['sometimes', 'nullable', 'uuid'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date'],
            'weeks' => ['required', 'integer', 'min:1', 'max:12'],
        ]);
        $sessionId = $this->sessionId($request);
        $actor = $this->tenantAuthorizer->activeMembershipForSession($sessionId);
        $result = $this->idempotency->execute(
            $actor['organization_id'],
            'availability.generate_weekly',
            $this->idempotencyKey($request),
            ['membership_id' => $actor['id'], ...$input],
            function () use ($sessionId, $input, $request, $weekly, $actor): array {
                $body = $weekly->generate($sessionId, $input, $this->requestId($request));

                return ['status' => 201, 'resource_type' => 'organization', 'resource_id' => $actor['organization_id'], 'body' => $body];
            },
        );

        return response()->json($result['body'], $result['status']);
    }

    public function update(Request $request, string $slotId): JsonResponse
    {
        /** @var array{instructor_id?:?string,vehicle_id?:?string,location_id?:?string,starts_at?:string,ends_at?:string} $input */
        $input = $this->validatedInput($request->all(), $this->slotRules(false));
        $body = $this->slots->update(
            $this->sessionId($request),
            $slotId,
            $input,
            $this->requestId($request),
            $request->header('If-Match'),
        );

        return response()->json($body)->header('ETag', $this->slots->etag($body));
    }

    public function book(Request $request, string $slotId): JsonResponse
    {
        /** @var array{student_id:string} $input */
        $input = $this->validatedInput($request->all(), ['student_id' => ['required', 'uuid']]);

        return $this->idempotentCommand(
            $request,
            $slotId,
            'availability.book',
            ['student_id' => $input['student_id'], 'if_match' => $request->header('If-Match')],
            fn (string $authSessionId): array => $this->slots->book(
                $authSessionId,
                $slotId,
                $input['student_id'],
                $this->requestId($request),
                $request->header('If-Match'),
            ),
        );
    }

    public function formalize(Request $request, string $slotId): JsonResponse
    {
        /** @var array{course_enrollment_id?:?string,display_name?:?string,custom_meeting_place?:?string} $input */
        $input = $this->validatedInput($request->all(), [
            'course_enrollment_id' => ['sometimes', 'nullable', 'uuid'],
            'display_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'custom_meeting_place' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);
        $authSessionId = $this->sessionId($request);
        $organizationId = $this->tenantAuthorizer->activeMembershipForSession($authSessionId)['organization_id'];

        $result = $this->idempotency->execute(
            $organizationId,
            'availability.formalize',
            $this->idempotencyKey($request),
            ['slot_id' => $slotId, 'if_match' => $request->header('If-Match'), ...$input],
            function () use ($authSessionId, $slotId, $input, $request): array {
                $body = $this->formalization->formalize(
                    $authSessionId,
                    $slotId,
                    $input,
                    $this->requestId($request),
                    $request->header('If-Match'),
                );

                return [
                    'status' => 201,
                    'resource_type' => 'training_session',
                    'resource_id' => (string) $body['training_session']['id'],
                    'body' => $body,
                ];
            },
        );

        /** @var array{availability_slot:array<string,mixed>,training_session:array<string,mixed>} $body */
        $body = $result['body'];

        return response()->json($body, $result['status'])
            ->header('ETag', '"v'.(int) $body['availability_slot']['version'].'"');
    }

    public function cancel(Request $request, string $slotId): JsonResponse
    {
        /** @var array{reason?:?string} $input */
        $input = $this->validatedInput($request->all(), [
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        return $this->idempotentCommand(
            $request,
            $slotId,
            'availability.cancel',
            ['reason' => $input['reason'] ?? null, 'if_match' => $request->header('If-Match')],
            fn (string $authSessionId): array => $this->slots->cancel(
                $authSessionId,
                $slotId,
                $input['reason'] ?? null,
                $this->requestId($request),
                $request->header('If-Match'),
            ),
        );
    }

    /**
     * @param  array<string,mixed>  $payload
     * @param  callable(string):array<string,mixed>  $callback
     */
    private function idempotentCommand(
        Request $request,
        string $slotId,
        string $operation,
        array $payload,
        callable $callback,
    ): JsonResponse {
        $authSessionId = $this->sessionId($request);
        $organizationId = $this->tenantAuthorizer->activeMembershipForSession($authSessionId)['organization_id'];

        $result = $this->idempotency->execute(
            $organizationId,
            $operation,
            $this->idempotencyKey($request),
            ['slot_id' => $slotId, ...$payload],
            function () use ($authSessionId, $callback): array {
                $body = $callback($authSessionId);

                return ['status' => 200, 'resource_type' => 'availability_slot', 'resource_id' => (string) $body['id'], 'body' => $body];
            },
        );

        return response()->json($result['body'], $result['status'])
            ->header('ETag', $this->slots->etag($result['body']));
    }

    /** @return array<string,array<int,string>> */
    private function slotRules(bool $create): array
    {
        $required = $create ? 'required' : 'sometimes';

        return [
            'instructor_id' => ['sometimes', 'nullable', 'uuid'],
            'vehicle_id' => ['sometimes', 'nullable', 'uuid'],
            'location_id' => ['sometimes', 'nullable', 'uuid'],
            'starts_at' => [$required, 'date'],
            'ends_at' => [$required, 'date'],
        ];
    }

    /**
     * @param  array<string,mixed>  $input
     * @param  array<string,mixed>  $rules
     * @return array<string,mixed>
     */
    private function validatedInput(array $input, array $rules): array
    {
        $unknown = array_values(array_diff(array_keys($input), array_keys($rules)));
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
            throw ValidationException::withMessages([
                'Idempotency-Key' => ['A UUID Idempotency-Key header is required.'],
            ]);
        }

        return $key;
    }

    private function requestId(Request $request): string
    {
        return (string) $request->attributes->get('request_id');
    }
}
