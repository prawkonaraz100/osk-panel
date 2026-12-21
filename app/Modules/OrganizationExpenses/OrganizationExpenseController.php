<?php

namespace App\Modules\OrganizationExpenses;

use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\ResourcesCore\ResourceIdempotency;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class OrganizationExpenseController
{
    public function __construct(
        private readonly OrganizationExpenseService $expenses,
        private readonly ResourceIdempotency $idempotency,
        private readonly TenantAuthorizer $authorizer,
    ) {}

    public function courseOptions(Request $request): JsonResponse
    {
        return response()->json($this->expenses->courseOptions($this->sessionId($request)))
            ->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'category' => ['sometimes', 'in:fuel,vehicle_service,payroll,leasing,insurance,rent,marketing,other'],
            'course_enrollment_id' => ['sometimes', 'uuid'],
        ]);

        return response()->json($this->expenses->list(
            $this->sessionId($request),
            $input['from'] ?? null,
            $input['to'] ?? null,
            $input['category'] ?? null,
            $input['course_enrollment_id'] ?? null,
        ))->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'category' => ['required', 'in:fuel,vehicle_service,payroll,leasing,insurance,rent,marketing,other'],
            'description' => ['required', 'string', 'max:255'],
            'amount_minor' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'incurred_on' => ['required', 'date_format:Y-m-d'],
            'course_enrollment_id' => ['sometimes', 'nullable', 'uuid'],
        ]);

        return $this->command(
            $request,
            'organization_expenses.create',
            $input,
            201,
            fn (string $session): array => $this->expenses->create(
                $session,
                $input,
                $this->requestId($request),
            ),
        );
    }

    public function cancel(Request $request, string $expenseId): JsonResponse
    {
        $input = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        return $this->command(
            $request,
            'organization_expenses.cancel',
            ['expense_id' => $expenseId, ...$input],
            200,
            fn (string $session): array => $this->expenses->cancel(
                $session,
                $expenseId,
                (string) $input['reason'],
                $this->requestId($request),
            ),
        );
    }

    /**
     * @param  array<string,mixed>  $payload
     * @param  callable(string):array<string,mixed>  $callback
     */
    private function command(
        Request $request,
        string $operation,
        array $payload,
        int $status,
        callable $callback,
    ): JsonResponse {
        $session = $this->sessionId($request);
        $organization = $this->authorizer->activeMembershipForSession($session)['organization_id'];
        $key = trim((string) $request->header('Idempotency-Key'));

        if (! Str::isUuid($key)) {
            throw ValidationException::withMessages([
                'Idempotency-Key' => ['A UUID Idempotency-Key header is required.'],
            ]);
        }

        $result = $this->idempotency->execute(
            $organization,
            $operation,
            $key,
            $payload,
            function () use ($callback, $session, $status): array {
                $body = $callback($session);

                return [
                    'status' => $status,
                    'resource_type' => 'organization_expense',
                    'resource_id' => (string) $body['id'],
                    'body' => $body,
                ];
            },
        );

        return response()->json($result['body'], $result['status']);
    }

    private function sessionId(Request $request): string
    {
        $session = $request->session()->get('auth_session_id');

        if (! is_string($session) || $session === '') {
            throw new AuthenticationException('Authenticated application session required.');
        }

        return $session;
    }

    private function requestId(Request $request): string
    {
        return (string) $request->attributes->get('request_id');
    }
}
