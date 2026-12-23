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

final class SalesCrmSegmentsController
{
    public function __construct(
        private readonly TenantAuthorizer $tenant,
        private readonly ResourceIdempotency $idempotency,
        private readonly SalesCrmSegmentsService $segments,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->segments->index($this->sessionId($request)))
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request): JsonResponse
    {
        $sessionId = $this->sessionId($request);
        $input = Validator::make($request->all(), [
            'name' => ['required', 'string', 'min:1', 'max:80'],
            'criteria' => ['required', 'array'],
        ])->validate();
        $actor = $this->tenant->activeMembershipForSession($sessionId);
        $key = $this->idempotencyKey($request);
        $payload = ['name' => trim($input['name']), 'criteria' => $input['criteria']];
        $result = $this->idempotency->execute(
            $actor['organization_id'],
            'sales_segments.create',
            $key,
            $payload,
            function () use ($sessionId, $payload, $request): array {
                $body = $this->segments->createDynamic($sessionId, $payload['name'], $payload['criteria'], $this->requestId($request));

                return ['status' => 201, 'resource_type' => 'sales_crm_segment', 'resource_id' => $body['id'], 'body' => $body];
            },
        );

        return response()->json($result['body'], $result['status'])
            ->header('ETag', '"v'.(int) $result['body']['version'].'"')
            ->header('Cache-Control', 'private, no-store');
    }

    public function snapshot(Request $request, string $segmentId): JsonResponse
    {
        $sessionId = $this->sessionId($request);
        $input = Validator::make($request->all(), [
            'name' => ['required', 'string', 'min:1', 'max:80'],
            'lead_ids' => ['required', 'array', 'min:1', 'max:50'],
            'lead_ids.*' => ['required', 'uuid', 'distinct'],
        ])->validate();
        $actor = $this->tenant->activeMembershipForSession($sessionId);
        $key = $this->idempotencyKey($request);
        $payload = ['segment_id' => $segmentId, 'name' => trim($input['name']), 'lead_ids' => array_values($input['lead_ids'])];
        $result = $this->idempotency->execute(
            $actor['organization_id'],
            'sales_segments.snapshot',
            $key,
            $payload,
            function () use ($sessionId, $segmentId, $payload, $request): array {
                $body = $this->segments->createSnapshot($sessionId, $segmentId, $payload['name'], $payload['lead_ids'], $this->requestId($request));

                return ['status' => 201, 'resource_type' => 'sales_crm_segment', 'resource_id' => $body['id'], 'body' => $body];
            },
        );

        return response()->json($result['body'], $result['status'])
            ->header('ETag', '"v'.(int) $result['body']['version'].'"')
            ->header('Cache-Control', 'private, no-store');
    }

    public function leads(Request $request, string $segmentId): JsonResponse
    {
        $input = Validator::make($request->query(), [
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ])->validate();

        return response()->json($this->segments->leads(
            $this->sessionId($request),
            $segmentId,
            (int) ($input['page'] ?? 1),
            (int) ($input['per_page'] ?? 25),
        ))->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, string $segmentId): JsonResponse
    {
        $sessionId = $this->sessionId($request);
        $input = Validator::make($request->all(), [
            'name' => ['required', 'string', 'min:1', 'max:80'],
        ])->validate();
        $version = $this->expectedVersion($request);
        $actor = $this->tenant->activeMembershipForSession($sessionId);
        $key = $this->idempotencyKey($request);
        $payload = ['segment_id' => $segmentId, 'name' => trim($input['name']), 'expected_version' => $version];
        $result = $this->idempotency->execute(
            $actor['organization_id'],
            'sales_segments.rename',
            $key,
            $payload,
            function () use ($sessionId, $segmentId, $payload, $request): array {
                $body = $this->segments->rename($sessionId, $segmentId, $payload['name'], $payload['expected_version'], $this->requestId($request));

                return ['status' => 200, 'resource_type' => 'sales_crm_segment', 'resource_id' => $segmentId, 'body' => $body];
            },
        );

        return response()->json($result['body'])
            ->header('ETag', '"v'.(int) $result['body']['version'].'"')
            ->header('Cache-Control', 'private, no-store');
    }

    public function archive(Request $request, string $segmentId): JsonResponse
    {
        $sessionId = $this->sessionId($request);
        $version = $this->expectedVersion($request);
        $actor = $this->tenant->activeMembershipForSession($sessionId);
        $key = $this->idempotencyKey($request);
        $payload = ['segment_id' => $segmentId, 'expected_version' => $version];
        $result = $this->idempotency->execute(
            $actor['organization_id'],
            'sales_segments.archive',
            $key,
            $payload,
            function () use ($sessionId, $segmentId, $version, $request): array {
                $body = $this->segments->archive($sessionId, $segmentId, $version, $this->requestId($request));

                return ['status' => 200, 'resource_type' => 'sales_crm_segment', 'resource_id' => $segmentId, 'body' => $body];
            },
        );

        return response()->json($result['body'])->header('Cache-Control', 'private, no-store');
    }

    public function preview(Request $request, string $segmentId): JsonResponse
    {
        $input = Validator::make($request->all(), [
            'action' => ['required', 'in:assign_owner,create_task,add_tag,remove_tag,append_note,transition_stage'],
            'lead_ids' => ['required', 'array', 'min:1', 'max:50'],
            'lead_ids.*' => ['required', 'uuid', 'distinct'],
            'payload' => ['required', 'array'],
        ])->validate();

        return response()->json($this->segments->preview(
            $this->sessionId($request),
            $segmentId,
            $input['action'],
            array_values($input['lead_ids']),
            $input['payload'],
            $this->idempotencyKey($request),
        ))->header('Cache-Control', 'private, no-store');
    }

    public function execute(Request $request, string $segmentId): JsonResponse
    {
        $input = Validator::make($request->all(), [
            'preview_token' => ['required', 'string', 'max:20000'],
            'confirm_count' => ['required', 'integer', 'min:1', 'max:50'],
        ])->validate();
        $sessionId = $this->sessionId($request);
        $actor = $this->tenant->activeMembershipForSession($sessionId);
        $key = $this->idempotencyKey($request);
        $payload = [
            'segment_id' => $segmentId,
            'preview_token_hash' => hash('sha256', $input['preview_token']),
            'confirm_count' => (int) $input['confirm_count'],
        ];
        $result = $this->idempotency->execute(
            $actor['organization_id'],
            'sales_segments.bulk_action',
            $key,
            $payload,
            function () use ($sessionId, $segmentId, $input, $key, $request): array {
                $body = $this->segments->execute(
                    $sessionId,
                    $segmentId,
                    $input['preview_token'],
                    (int) $input['confirm_count'],
                    $key,
                    $this->requestId($request),
                );

                return ['status' => 200, 'resource_type' => 'sales_crm_segment_action_batch', 'resource_id' => $body['batch_id'], 'body' => $body];
            },
        );

        $body = $result['body'];
        if (isset($body['batch_id'], $body['segment_id'], $body['action'], $body['count'], $body['results'], $body['executed_at'], $body['atomic'])) {
            // PostgreSQL JSONB may reorder object keys when the idempotency
            // snapshot is replayed. Keep the public bulk-action contract stable
            // for both the original response and an idempotent replay.
            $body = [
                'batch_id' => $body['batch_id'],
                'segment_id' => $body['segment_id'],
                'action' => $body['action'],
                'count' => $body['count'],
                'results' => $body['results'],
                'executed_at' => $body['executed_at'],
                'atomic' => $body['atomic'],
            ];
        }

        return response()->json($body, $result['status'])
            ->header('Cache-Control', 'private, no-store');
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
        $header = trim((string) $request->header('If-Match'));
        if (! preg_match('/^"v([1-9][0-9]*)"$/', $header, $matches)) {
            throw ValidationException::withMessages(['If-Match' => ['A current version ETag is required.']]);
        }

        return (int) $matches[1];
    }
}
