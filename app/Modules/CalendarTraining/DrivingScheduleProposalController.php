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

final class DrivingScheduleProposalController
{
    public function __construct(
        private readonly TenantAuthorizer $tenantAuthorizer,
        private readonly ResourceIdempotency $idempotency,
        private readonly DrivingScheduleProposalService $proposals,
    ) {}

    public function preview(Request $request): JsonResponse
    {
        /** @var array{course_enrollment_id:string,instructor_id:string,from:string,to:string,duration_minutes:int,step_minutes:int,vehicle_id?:?string,location_id?:?string} $input */
        $input = $this->validated($request, [
            'course_enrollment_id' => ['required', 'uuid'],
            'instructor_id' => ['required', 'uuid'],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d'],
            'duration_minutes' => ['required', 'integer', 'min:30', 'max:180'],
            'step_minutes' => ['required', 'integer', 'min:15', 'max:120', 'multiple_of:15'],
            'vehicle_id' => ['sometimes', 'nullable', 'uuid'],
            'location_id' => ['sometimes', 'nullable', 'uuid'],
        ]);

        return response()->json($this->proposals->preview($this->sessionId($request), $input));
    }

    public function accept(Request $request): JsonResponse
    {
        /** @var array{proposal_token:string,candidate_ids:list<string>} $input */
        $input = $this->validated($request, [
            'proposal_token' => ['required', 'string', 'max:24000'],
            'candidate_ids' => ['required', 'array', 'min:1', 'max:12'],
            'candidate_ids.*' => ['required', 'string', 'size:24', 'distinct'],
        ]);
        $sessionId = $this->sessionId($request);
        $organizationId = $this->tenantAuthorizer->activeMembershipForSession($sessionId)['organization_id'];

        $result = $this->idempotency->execute(
            $organizationId,
            'calendar.driving_schedule_proposals.accept',
            $this->idempotencyKey($request),
            $input,
            function () use ($sessionId, $input, $request): array {
                $body = $this->proposals->accept(
                    $sessionId,
                    (string) $input['proposal_token'],
                    array_values($input['candidate_ids']),
                    $this->requestId($request),
                );

                return [
                    'status' => 201,
                    'resource_type' => 'training_session_schedule_batch',
                    'resource_id' => (string) $body['created'][0]['id'],
                    'body' => $body,
                ];
            },
        );

        return response()->json($result['body'], $result['status']);
    }

    /**
     * @param  array<string,array<int,string>>  $rules
     * @return array<string,mixed>
     */
    private function validated(Request $request, array $rules): array
    {
        $input = $request->all();
        $unknown = array_values(array_diff(array_keys($input), array_keys($rules)));
        if ($unknown !== []) {
            throw ValidationException::withMessages([
                'request' => ['Unknown fields: '.implode(', ', $unknown)],
            ]);
        }

        return Validator::make($input, $rules)->validate();
    }

    private function sessionId(Request $request): string
    {
        $sessionId = $request->session()->get('auth_session_id');
        if (is_string($sessionId) === false || $sessionId === '') {
            throw new AuthenticationException('Authenticated application session required.');
        }

        return $sessionId;
    }

    private function idempotencyKey(Request $request): string
    {
        $key = trim((string) $request->header('Idempotency-Key'));
        if ($key === '' || Str::isUuid($key) === false) {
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
