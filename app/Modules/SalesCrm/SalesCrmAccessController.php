<?php

namespace App\Modules\SalesCrm;

use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\ResourcesCore\ResourceIdempotency;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class SalesCrmAccessController
{
    public function __construct(
        private readonly SalesCrmAccessService $access,
        private readonly TenantAuthorizer $authorizer,
        private readonly ResourceIdempotency $idempotency,
    ) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json($this->access->show($this->sessionId($request)))
            ->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request): JsonResponse
    {
        $input = Validator::make($request->all(), [
            'enabled' => ['required', 'boolean'],
        ])->validate();
        $sessionId = $this->sessionId($request);
        $membership = $this->authorizer->activeMembershipForSession($sessionId);
        $tag = trim((string) $request->header('If-Match'), '"');
        if (preg_match('/\\Av(0|[1-9][0-9]*)\\z/', $tag, $matches) !== 1) {
            throw ValidationException::withMessages(['If-Match' => ['A valid organization settings version is required.']]);
        }
        $key = trim((string) $request->header('Idempotency-Key'));
        if (! Str::isUuid($key)) {
            throw ValidationException::withMessages(['Idempotency-Key' => ['A UUID Idempotency-Key header is required.']]);
        }

        $result = $this->idempotency->execute(
            $membership['organization_id'],
            'organization.sales_crm_access.update',
            $key,
            ['expected_version' => (int) $matches[1], 'enabled' => (bool) $input['enabled']],
            function () use ($sessionId, $matches, $input, $request, $membership): array {
                $body = $this->access->update(
                    $sessionId,
                    (int) $matches[1],
                    (bool) $input['enabled'],
                    (string) $request->attributes->get('request_id'),
                );

                return [
                    'status' => 200,
                    'resource_type' => 'organization_settings',
                    'resource_id' => $membership['organization_id'],
                    'body' => $body,
                ];
            },
        );

        return response()->json($result['body'], $result['status'])->header('Cache-Control', 'private, no-store');
    }

    private function sessionId(Request $request): string
    {
        $sessionId = $request->session()->get('auth_session_id');
        if (! is_string($sessionId) || $sessionId === '') {
            throw new AuthenticationException('Authenticated application session required.');
        }

        return $sessionId;
    }
}
