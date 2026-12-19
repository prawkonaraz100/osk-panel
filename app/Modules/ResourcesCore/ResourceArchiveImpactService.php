<?php

namespace App\Modules\ResourcesCore;

use App\Modules\IdentityTenant\TenantAuthorizer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class ResourceArchiveImpactService
{
    private const RESOURCE_COLUMNS = [
        'staff' => ['column' => 'instructor_id', 'table' => 'staff_profiles', 'permission' => 'staff.archive'],
        'vehicle' => ['column' => 'vehicle_id', 'table' => 'vehicles', 'permission' => 'vehicles.archive'],
    ];

    public function __construct(private readonly TenantAuthorizer $authorizer) {}

    public function assertNoUpcomingClaims(string $organizationId, string $kind, string $resourceId): void
    {
        $definition = self::RESOURCE_COLUMNS[$kind] ?? throw ResourceDomainException::notFound();
        $hasClaims = DB::table('calendar_resource_claims')
            ->where('organization_id', $organizationId)
            ->where($definition['column'], $resourceId)
            ->where('ends_at', '>', CarbonImmutable::now('UTC')->toIso8601String())
            ->exists();

        if ($hasClaims) {
            throw ResourceDomainException::conflict(
                'Resource has future or ongoing calendar assignments. Reschedule or cancel them before archiving.',
            );
        }
    }

    /** @return array{resource_kind:string,resource_id:string,timezone:string,as_of:string,total:int,truncated:bool,upcoming_claims:list<array{claim_kind:string,claim_id:string,starts_at:string,ends_at:string}>} */
    public function preview(string $sessionId, string $kind, string $resourceId): array
    {
        $definition = self::RESOURCE_COLUMNS[$kind] ?? throw ResourceDomainException::notFound();
        $membership = $this->authorizer->activeMembershipForSession($sessionId);
        $actor = $this->authorizer->requireOrganizationPermission($sessionId, $membership['organization_id'], $definition['permission']);
        $exists = DB::table($definition['table'])
            ->where('organization_id', $actor['organization_id'])
            ->where('id', $resourceId)
            ->exists();
        if (! $exists) {
            throw ResourceDomainException::notFound();
        }

        $asOf = CarbonImmutable::now('UTC');
        $base = DB::table('calendar_resource_claims')
            ->where('organization_id', $actor['organization_id'])
            ->where($definition['column'], $resourceId)
            ->where('ends_at', '>', $asOf->toIso8601String());

        $total = (clone $base)->count();
        $claims = array_values($base->orderBy('starts_at')->orderBy('id')->limit(100)
            ->get(['claim_owner_kind', 'claim_owner_id', 'starts_at', 'ends_at'])
            ->map(static fn (object $row): array => [
                'claim_kind' => (string) $row->claim_owner_kind,
                'claim_id' => (string) $row->claim_owner_id,
                'starts_at' => CarbonImmutable::parse((string) $row->starts_at)->utc()->toIso8601String(),
                'ends_at' => CarbonImmutable::parse((string) $row->ends_at)->utc()->toIso8601String(),
            ])->all());

        return [
            'resource_kind' => $kind,
            'resource_id' => $resourceId,
            'timezone' => (string) DB::table('organizations')->where('id', $actor['organization_id'])->value('timezone'),
            'as_of' => $asOf->toIso8601String(),
            'total' => $total,
            'truncated' => $total > count($claims),
            'upcoming_claims' => $claims,
        ];
    }
}
