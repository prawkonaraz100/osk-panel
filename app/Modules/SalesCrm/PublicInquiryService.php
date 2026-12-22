<?php

namespace App\Modules\SalesCrm;

use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\ResourcesCore\ResourceDomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PublicInquiryService
{
    public function __construct(
        private readonly TenantAuthorizer $authorizer,
        private readonly SalesLeadService $leads,
    ) {}

    /** @param array<string,mixed> $input
     * @return array{id:string,status:string}
     */
    public function submit(string $publicToken, array $input, string $idempotencyKey, string $requestId): array
    {
        $tokenHash = hash('sha256', $publicToken);
        $phone = $this->normalizePhone($input['phone'] ?? null);
        $email = $this->normalizeEmail($input['email'] ?? null);
        $payload = [
            'first_name' => trim((string) $input['first_name']),
            'last_name' => trim((string) $input['last_name']),
            'phone' => $phone,
            'email' => $email,
            'message' => $this->nullableText($input['message'] ?? null),
            'consent' => true,
        ];
        $payloadHash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($tokenHash, $payload, $payloadHash, $idempotencyKey, $requestId, $input): array {
            $access = DB::table('public_inquiry_access')->where('token_hash', $tokenHash)
                ->where('enabled', true)->lockForUpdate()->first();
            if ($access === null) {
                throw ResourceDomainException::notFound();
            }

            $existing = DB::table('public_inquiries')
                ->where('organization_id', $access->organization_id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($existing !== null) {
                if (! hash_equals((string) $existing->payload_hash, $payloadHash)) {
                    throw new ResourceDomainException('IDEMPOTENCY_CONFLICT', 409, 'Idempotency key was already used with a different enquiry.');
                }

                return ['id' => (string) $existing->id, 'status' => (string) $existing->status];
            }

            $id = (string) Str::uuid7();
            $now = now();
            DB::table('public_inquiries')->insert([
                'id' => $id,
                'organization_id' => $access->organization_id,
                'first_name' => $payload['first_name'],
                'last_name' => $payload['last_name'],
                'phone_display' => $this->nullableText($input['phone'] ?? null),
                'phone_normalized' => $payload['phone'],
                'email_display' => $this->nullableText($input['email'] ?? null),
                'email_normalized' => $payload['email'],
                'message' => $payload['message'],
                'consent_at' => $now,
                'payload_hash' => $payloadHash,
                'idempotency_key' => $idempotencyKey,
                'status' => 'pending',
                'received_at' => $now,
            ]);
            $this->recordEvent((string) $access->organization_id, $id, 'submitted', null, $requestId, $now);

            return ['id' => $id, 'status' => 'pending'];
        });
    }

    /** @return array{enabled:bool,token_configured:bool} */
    public function settings(string $sessionId): array
    {
        $membership = $this->authorizer->activeMembershipForSession($sessionId);
        $this->authorizer->requireOrganizationPermission($sessionId, $membership['organization_id'], 'organization.settings.manage');
        $row = DB::table('public_inquiry_access')->where('organization_id', $membership['organization_id'])->first();

        return ['enabled' => (bool) ($row->enabled ?? false), 'token_configured' => is_string($row->token_hash ?? null)];
    }

    /** @return array{enabled:bool,token_configured:true,public_token:?string} */
    public function updateSettings(string $sessionId, bool $enabled, bool $rotateToken): array
    {
        $membership = $this->authorizer->activeMembershipForSession($sessionId);
        $actor = $this->authorizer->requireOrganizationPermission($sessionId, $membership['organization_id'], 'organization.settings.manage');

        return DB::transaction(function () use ($actor, $enabled, $rotateToken): array {
            DB::table('organizations')->where('id', $actor['organization_id'])->lockForUpdate()->firstOrFail();
            $row = DB::table('public_inquiry_access')->where('organization_id', $actor['organization_id'])->lockForUpdate()->first();
            $token = null;
            if ($row === null || $rotateToken || $row->token_hash === null) {
                $token = Str::random(48);
            }
            $values = [
                'token_hash' => $token === null ? ($row->token_hash ?? null) : hash('sha256', $token),
                'enabled' => $enabled,
                'created_by_membership_id' => $row->created_by_membership_id ?? $actor['id'],
                'created_at' => $row->created_at ?? now(),
                'updated_at' => now(),
            ];
            DB::table('public_inquiry_access')->updateOrInsert(
                ['organization_id' => $actor['organization_id']],
                $values,
            );

            return ['enabled' => $enabled, 'token_configured' => true, 'public_token' => $token];
        });
    }

    /** @return array{data:list<array<string,mixed>>,meta:array<string,int>} */
    public function index(string $sessionId, int $page, int $perPage): array
    {
        $membership = $this->authorizer->activeMembershipForSession($sessionId);
        $actor = $this->authorizer->requireOrganizationPermission($sessionId, $membership['organization_id'], 'organization.settings.manage');
        $query = DB::table('public_inquiries')->where('organization_id', $actor['organization_id'])->where('status', 'pending');
        $total = (clone $query)->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $lastPage);
        $rows = $query->orderByDesc('received_at')->orderByDesc('id')->forPage($page, $perPage)->get();
        $data = $rows->map(static fn ($row): array => [
            'id' => (string) $row->id,
            'first_name' => (string) $row->first_name,
            'last_name' => (string) $row->last_name,
            'phone' => $row->phone_display,
            'email' => $row->email_display,
            'message' => $row->message,
            'consent_at' => (string) $row->consent_at,
            'received_at' => (string) $row->received_at,
        ])->all();

        return ['data' => array_values($data), 'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => $lastPage]];
    }

    /** @return array{id:string,status:string,lead_id:string} */
    public function approve(string $sessionId, string $inquiryId, string $requestId): array
    {
        $membership = $this->authorizer->activeMembershipForSession($sessionId);
        $actor = $this->authorizer->requireOrganizationPermission($sessionId, $membership['organization_id'], 'organization.settings.manage');

        return DB::transaction(function () use ($sessionId, $inquiryId, $requestId, $actor): array {
            $row = DB::table('public_inquiries')->where('organization_id', $actor['organization_id'])
                ->where('id', $inquiryId)->lockForUpdate()->first();
            if ($row === null) {
                throw ResourceDomainException::notFound();
            }
            if ($row->status === 'accepted') {
                return ['id' => (string) $row->id, 'status' => 'accepted', 'lead_id' => (string) $row->converted_lead_id];
            }
            if ($row->status !== 'pending') {
                throw new ResourceDomainException('PUBLIC_INQUIRY_STATE_CONFLICT', 409, 'Rejected enquiries cannot be accepted.');
            }

            $lead = $this->leads->create($sessionId, [
                'first_name' => (string) $row->first_name,
                'last_name' => (string) $row->last_name,
                'phone' => $row->phone_display,
                'email' => $row->email_display,
                'source_code' => 'public_inquiry',
                'preferred_contact_channel' => $row->email_display !== null ? 'email' : 'phone',
            ], $requestId);
            $now = now();
            DB::table('public_inquiries')->where('organization_id', $actor['organization_id'])->where('id', $inquiryId)->update([
                'status' => 'accepted', 'reviewed_at' => $now, 'reviewed_by_membership_id' => $actor['id'],
                'converted_lead_id' => $lead['id'],
            ]);
            $this->recordEvent($actor['organization_id'], $inquiryId, 'accepted', $actor['id'], $requestId, $now);

            return ['id' => $inquiryId, 'status' => 'accepted', 'lead_id' => $lead['id']];
        });
    }

    /** @return array{id:string,status:string} */
    public function reject(string $sessionId, string $inquiryId, string $reason, string $requestId): array
    {
        $membership = $this->authorizer->activeMembershipForSession($sessionId);
        $actor = $this->authorizer->requireOrganizationPermission($sessionId, $membership['organization_id'], 'organization.settings.manage');

        return DB::transaction(function () use ($inquiryId, $reason, $requestId, $actor): array {
            $row = DB::table('public_inquiries')->where('organization_id', $actor['organization_id'])
                ->where('id', $inquiryId)->lockForUpdate()->first();
            if ($row === null) {
                throw ResourceDomainException::notFound();
            }
            if ($row->status === 'rejected') {
                return ['id' => (string) $row->id, 'status' => 'rejected'];
            }
            if ($row->status !== 'pending') {
                throw new ResourceDomainException('PUBLIC_INQUIRY_STATE_CONFLICT', 409, 'Accepted enquiries cannot be rejected.');
            }
            $now = now();
            DB::table('public_inquiries')->where('organization_id', $actor['organization_id'])->where('id', $inquiryId)->update([
                'status' => 'rejected', 'reviewed_at' => $now, 'reviewed_by_membership_id' => $actor['id'],
                'rejection_reason' => trim($reason),
            ]);
            $this->recordEvent($actor['organization_id'], $inquiryId, 'rejected', $actor['id'], $requestId, $now);

            return ['id' => $inquiryId, 'status' => 'rejected'];
        });
    }

    private function recordEvent(string $organizationId, string $inquiryId, string $type, ?string $actorId, string $requestId, mixed $occurredAt): void
    {
        DB::table('public_inquiry_events')->insert([
            'id' => (string) Str::uuid7(), 'organization_id' => $organizationId,
            'public_inquiry_id' => $inquiryId, 'event_type' => $type,
            'actor_membership_id' => $actorId, 'request_id' => $requestId, 'occurred_at' => $occurredAt,
        ]);
    }

    private function normalizePhone(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        $normalized = preg_replace('/[^0-9+]/', '', trim($value));

        return is_string($normalized) && $normalized !== '' ? $normalized : null;
    }

    private function normalizeEmail(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return mb_strtolower(trim($value));
    }

    private function nullableText(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }
}
