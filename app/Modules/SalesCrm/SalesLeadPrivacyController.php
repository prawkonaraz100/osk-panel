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

final class SalesLeadPrivacyController
{
    public function __construct(
        private readonly SalesLeadPrivacyService $privacy,
        private readonly ResourceIdempotency $idempotency,
        private readonly TenantAuthorizer $authorizer,
    ) {}

    public function policyGet(Request $request): JsonResponse
    {
        $body = $this->privacy->policy($this->sessionId($request));

        return response()->json($body)->header('ETag', '"v'.(int) $body['policy_version'].'"')->header('Cache-Control', 'private, no-store');
    }

    public function policyUpdate(Request $request): JsonResponse
    {
        $input = Validator::make($request->all(), [
            'retention_months' => ['present', 'nullable', 'integer', 'min:1', 'max:120'],
            'policy_reference' => ['nullable', 'string', 'max:160'],
            'effective_at' => ['nullable', 'date'],
        ])->validate();
        $expected = $this->expectedVersion($request);
        $body = $this->privacy->updatePolicy(
            $this->sessionId($request),
            [
                'retention_months' => isset($input['retention_months']) ? (int) $input['retention_months'] : null,
                'policy_reference' => $input['policy_reference'] ?? null,
                'effective_at' => $input['effective_at'] ?? null,
            ],
            $expected,
            $this->requestId($request),
        );

        return response()->json($body)->header('ETag', '"v'.(int) $body['policy_version'].'"')->header('Cache-Control', 'private, no-store');
    }

    public function archive(Request $request, string $leadId): JsonResponse
    {
        $input = Validator::make($request->all(), ['reason_code' => ['required', 'string', 'max:40']])->validate();
        $sessionId = $this->sessionId($request);
        $organizationId = $this->authorizer->activeMembershipForSession($sessionId)['organization_id'];
        $this->authorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.view');
        $this->authorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.archive');
        $result = $this->idempotency->execute(
            $organizationId,
            'sales_leads.archive',
            $this->idempotencyKey($request),
            ['lead_id' => $leadId, 'if_match' => $request->header('If-Match'), ...$input],
            function () use ($sessionId, $leadId, $input, $request): array {
                $body = $this->privacy->archive($sessionId, $leadId, $input['reason_code'], $this->requestId($request), $request->header('If-Match'));

                return ['status' => 200, 'resource_type' => 'sales_lead', 'resource_id' => $leadId, 'body' => $body];
            },
        );

        return response()->json($result['body'])->header('Cache-Control', 'private, no-store');
    }

    public function restore(Request $request, string $leadId): JsonResponse
    {
        $input = Validator::make($request->all(), ['reason_code' => ['required', 'string', 'max:40']])->validate();
        $sessionId = $this->sessionId($request);
        $organizationId = $this->authorizer->activeMembershipForSession($sessionId)['organization_id'];
        $this->authorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.view');
        $this->authorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.archive');
        $result = $this->idempotency->execute(
            $organizationId,
            'sales_leads.restore',
            $this->idempotencyKey($request),
            ['lead_id' => $leadId, 'if_match' => $request->header('If-Match'), ...$input],
            function () use ($sessionId, $leadId, $input, $request): array {
                $body = $this->privacy->restore($sessionId, $leadId, $input['reason_code'], $this->requestId($request), $request->header('If-Match'));

                return ['status' => 200, 'resource_type' => 'sales_lead', 'resource_id' => $leadId, 'body' => $body];
            },
        );

        return response()->json($result['body'])->header('Cache-Control', 'private, no-store');
    }

    public function consents(Request $request, string $leadId): JsonResponse
    {
        return response()->json($this->privacy->consentHistory($this->sessionId($request), $leadId))
            ->header('Cache-Control', 'private, no-store');
    }

    public function grantConsent(Request $request, string $leadId): JsonResponse
    {
        $input = Validator::make($request->all(), [
            'channel' => ['required', 'string', 'in:phone,email,sms'],
            'wording_version' => ['required', 'string', 'max:64'],
            'source_code' => ['required', 'string', 'max:40'],
            'purpose' => ['required', 'in:marketing'],
        ])->validate();
        $sessionId = $this->sessionId($request);
        $organizationId = $this->authorizer->activeMembershipForSession($sessionId)['organization_id'];
        $this->authorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.view');
        $this->authorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.consent.manage');
        $result = $this->idempotency->execute(
            $organizationId,
            'sales_leads.marketing_consent.grant',
            $this->idempotencyKey($request),
            ['lead_id' => $leadId, ...$input],
            function () use ($sessionId, $leadId, $input, $request): array {
                $body = $this->privacy->grantMarketingConsent($sessionId, $leadId, $input['channel'], $input['wording_version'], $input['source_code'], $this->requestId($request));

                return ['status' => 201, 'resource_type' => 'sales_lead_consent', 'resource_id' => (string) $body['id'], 'body' => $body];
            },
        );

        return response()->json($result['body'], $result['status'])->header('Cache-Control', 'private, no-store');
    }

    public function revokeConsent(Request $request, string $leadId): JsonResponse
    {
        $input = Validator::make($request->all(), [
            'channel' => ['required', 'string', 'in:phone,email,sms'],
            'source_code' => ['required', 'string', 'max:40'],
            'purpose' => ['required', 'in:marketing'],
        ])->validate();
        $sessionId = $this->sessionId($request);
        $organizationId = $this->authorizer->activeMembershipForSession($sessionId)['organization_id'];
        $this->authorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.view');
        $this->authorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.consent.manage');
        $result = $this->idempotency->execute(
            $organizationId,
            'sales_leads.marketing_consent.revoke',
            $this->idempotencyKey($request),
            ['lead_id' => $leadId, ...$input],
            function () use ($sessionId, $leadId, $input, $request): array {
                $body = $this->privacy->revokeMarketingConsent($sessionId, $leadId, $input['channel'], $input['source_code'], $this->requestId($request));

                return ['status' => 201, 'resource_type' => 'sales_lead_consent', 'resource_id' => (string) $body['id'], 'body' => $body];
            },
        );

        return response()->json($result['body'], $result['status'])->header('Cache-Control', 'private, no-store');
    }

    public function privacyHolds(Request $request, string $leadId): JsonResponse
    {
        return response()->json($this->privacy->privacyHolds($this->sessionId($request), $leadId))
            ->header('Cache-Control', 'private, no-store');
    }

    public function addHold(Request $request, string $leadId): JsonResponse
    {
        $input = Validator::make($request->all(), [
            'hold_code' => ['required', 'in:legal_hold,dispute,investigation,other'],
            'reason' => ['required', 'string', 'min:1', 'max:500'],
        ])->validate();
        $sessionId = $this->sessionId($request);
        $organizationId = $this->authorizer->activeMembershipForSession($sessionId)['organization_id'];
        $this->authorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.view');
        $this->authorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.privacy.manage');
        $result = $this->idempotency->execute(
            $organizationId,
            'sales_leads.privacy_hold.create',
            $this->idempotencyKey($request),
            ['lead_id' => $leadId, ...$input],
            function () use ($sessionId, $leadId, $input, $request): array {
                $body = $this->privacy->addHold($sessionId, $leadId, $input['hold_code'], $input['reason'], $this->requestId($request));

                return ['status' => 201, 'resource_type' => 'sales_lead_privacy_hold', 'resource_id' => (string) $body['id'], 'body' => $body];
            },
        );

        return response()->json($result['body'], $result['status'])->header('Cache-Control', 'private, no-store');
    }

    public function releaseHold(Request $request, string $leadId, string $holdId): JsonResponse
    {
        $sessionId = $this->sessionId($request);
        $organizationId = $this->authorizer->activeMembershipForSession($sessionId)['organization_id'];
        $this->authorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.view');
        $this->authorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.privacy.manage');
        $result = $this->idempotency->execute(
            $organizationId,
            'sales_leads.privacy_hold.release',
            $this->idempotencyKey($request),
            ['lead_id' => $leadId, 'hold_id' => $holdId],
            function () use ($sessionId, $leadId, $holdId, $request): array {
                $body = $this->privacy->releaseHold($sessionId, $leadId, $holdId, $this->requestId($request));

                return ['status' => 200, 'resource_type' => 'sales_lead_privacy_hold', 'resource_id' => $holdId, 'body' => $body];
            },
        );

        return response()->json($result['body'])->header('Cache-Control', 'private, no-store');
    }

    public function archivedLeads(Request $request): JsonResponse
    {
        $input = Validator::make($request->query(), [
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'in:10,25,50'],
        ])->validate();

        return response()->json($this->privacy->archivedLeads(
            $this->sessionId($request),
            isset($input['q']) ? trim((string) $input['q']) : null,
            (int) ($input['page'] ?? 1),
            (int) ($input['per_page'] ?? 25),
        ))->header('Cache-Control', 'private, no-store');
    }

    public function retentionPreview(Request $request): JsonResponse
    {
        return response()->json($this->privacy->retentionPreview($this->sessionId($request)))
            ->header('Cache-Control', 'private, no-store');
    }

    public function anonymize(Request $request, string $leadId): JsonResponse
    {
        $input = Validator::make($request->all(), [
            'confirmation' => ['required', 'in:ANONYMIZE'],
            'reason_code' => ['required', 'string', 'max:40'],
            'expected_version' => ['required', 'integer', 'min:1'],
        ])->validate();
        $sessionId = $this->sessionId($request);
        $organizationId = $this->authorizer->activeMembershipForSession($sessionId)['organization_id'];
        $this->authorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.view');
        $this->authorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.privacy.manage');
        $result = $this->idempotency->execute(
            $organizationId,
            'sales_leads.anonymize',
            $this->idempotencyKey($request),
            ['lead_id' => $leadId, ...$input],
            function () use ($sessionId, $leadId, $input, $request): array {
                $body = $this->privacy->anonymize($sessionId, $leadId, $input['reason_code'], (int) $input['expected_version'], $this->requestId($request));

                return ['status' => 200, 'resource_type' => 'sales_lead', 'resource_id' => $leadId, 'body' => $body];
            },
        );

        return response()->json($result['body'])->header('Cache-Control', 'private, no-store');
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

    private function expectedVersion(Request $request): int
    {
        $tag = trim((string) $request->header('If-Match'), '"');
        if (preg_match('/\Av(0|[1-9][0-9]*)\z/', $tag, $matches) !== 1) {
            throw ValidationException::withMessages(['If-Match' => ['A current policy ETag is required.']]);
        }

        return (int) $matches[1];
    }
}
