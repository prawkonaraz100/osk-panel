<?php

namespace App\Modules\SalesCrm;

use App\Modules\AuditNotification\AtomicAuditOutbox;
use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\ResourcesCore\ResourceDomainException;
use Illuminate\Support\Facades\DB;

final class SalesCrmAccessService
{
    public function __construct(
        private readonly TenantAuthorizer $authorizer,
        private readonly AtomicAuditOutbox $auditOutbox,
    ) {}

    /** @return array{enabled:bool,version:int,can_manage:true} */
    public function show(string $sessionId): array
    {
        $membership = $this->authorizer->activeMembershipForSession($sessionId);
        $this->authorizer->requireOrganizationPermission(
            $sessionId,
            $membership['organization_id'],
            'organization.settings.manage',
        );
        $feature = DB::table('organization_feature_access')
            ->where('organization_id', $membership['organization_id'])
            ->where('feature_code', 'sales_crm')
            ->first();

        return [
            'enabled' => $feature !== null && (bool) $feature->enabled,
            'version' => $feature === null ? 0 : (int) $feature->version,
            'can_manage' => true,
        ];
    }

    /** @return array{enabled:bool,version:int,can_manage:true} */
    public function update(string $sessionId, int $expectedVersion, bool $enabled, string $requestId): array
    {
        return DB::transaction(function () use ($sessionId, $expectedVersion, $enabled, $requestId): array {
            $snapshot = $this->authorizer->activeMembershipForSession($sessionId);
            $organizationId = $snapshot['organization_id'];

            if (DB::table('organizations')->where('id', $organizationId)->lockForUpdate()->first() === null) {
                throw ResourceDomainException::notFound('Organization not found.');
            }
            if (DB::table('organization_memberships')
                ->where('id', $snapshot['id'])
                ->where('organization_id', $organizationId)
                ->lockForUpdate()
                ->first() === null) {
                throw ResourceDomainException::conflict('Actor membership disappeared during CRM access mutation.');
            }

            $actor = $this->authorizer->requireOrganizationPermission(
                $sessionId,
                $organizationId,
                'organization.settings.manage',
            );
            $feature = DB::table('organization_feature_access')
                ->where('organization_id', $organizationId)
                ->where('feature_code', 'sales_crm')
                ->lockForUpdate()
                ->first();
            $currentVersion = $feature === null ? 0 : (int) $feature->version;
            if ($currentVersion !== $expectedVersion) {
                throw ResourceDomainException::conflict('Sales CRM access changed since it was loaded.');
            }

            $wasEnabled = $feature !== null && (bool) $feature->enabled;
            $nextVersion = $currentVersion;
            if ($wasEnabled !== $enabled) {
                $nextVersion = $currentVersion + 1;
                if ($feature === null) {
                    DB::table('organization_feature_access')->insert([
                        'organization_id' => $organizationId,
                        'feature_code' => 'sales_crm',
                        'enabled' => $enabled,
                        'version' => $nextVersion,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                } else {
                    DB::table('organization_feature_access')
                        ->where('organization_id', $organizationId)
                        ->where('feature_code', 'sales_crm')
                        ->update([
                            'enabled' => $enabled,
                            'version' => $nextVersion,
                            'updated_at' => now(),
                        ]);
                }
                $this->auditOutbox->recordOrganizationEvent(
                    $organizationId,
                    $actor['id'],
                    $actor['user_id'],
                    'organization.sales_crm_access_updated',
                    'organization',
                    $organizationId,
                    $requestId,
                    ['fields' => ['sales_crm_enabled' => $wasEnabled], 'version' => $currentVersion],
                    ['fields' => ['sales_crm_enabled' => $enabled], 'version' => $nextVersion],
                );
            }

            return [
                'enabled' => $enabled,
                'version' => $nextVersion,
                'can_manage' => true,
            ];
        });
    }
}
