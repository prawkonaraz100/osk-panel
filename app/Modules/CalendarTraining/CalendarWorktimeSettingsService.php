<?php

namespace App\Modules\CalendarTraining;

use App\Modules\AuditNotification\AtomicAuditOutbox;
use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\ResourcesCore\ResourceDomainException;
use Illuminate\Support\Facades\DB;

final class CalendarWorktimeSettingsService
{
    public function __construct(
        private readonly TenantAuthorizer $authorizer,
        private readonly AtomicAuditOutbox $auditOutbox,
    ) {}

    /** @return array{enabled:bool,effective_enabled:bool,global_enabled:bool,can_manage:bool,version:int} */
    public function get(string $sessionId): array
    {
        $membership = $this->authorizer->activeMembershipForSession($sessionId);
        $this->authorizer->requireOrganizationPermission($sessionId, $membership['organization_id'], 'organization.view');
        $settings = DB::table('organization_settings')->where('organization_id', $membership['organization_id'])->first();
        if ($settings === null) {
            throw ResourceDomainException::conflict('Organization settings are unavailable.');
        }
        $preferences = json_decode((string) ($settings->preferences ?? '{}'), true);
        $enabled = is_array($preferences) && ($preferences['calendar_worktime']['enabled'] ?? false) === true;
        $global = config('calendar_worktime.enabled', false) === true;

        return [
            'enabled' => $enabled,
            'effective_enabled' => $enabled && $global,
            'global_enabled' => $global,
            'can_manage' => in_array('organization', $this->authorizer->grantedScopes($membership['id'], 'organization.settings.manage'), true),
            'version' => (int) ($settings->version ?? 0),
        ];
    }

    /** @return array{enabled:bool,effective_enabled:bool,global_enabled:bool,can_manage:bool,version:int} */
    public function update(string $sessionId, bool $enabled, int $expectedVersion, string $requestId): array
    {
        return DB::transaction(function () use ($sessionId, $enabled, $expectedVersion, $requestId): array {
            $snapshot = $this->authorizer->activeMembershipForSession($sessionId);
            $actor = $this->authorizer->requireOrganizationPermission($sessionId, $snapshot['organization_id'], 'organization.settings.manage');
            $settings = DB::table('organization_settings')->where('organization_id', $actor['organization_id'])->lockForUpdate()->first();
            if ($settings === null) {
                throw ResourceDomainException::conflict('Organization settings are unavailable.');
            }
            if ((int) $settings->version !== $expectedVersion) {
                throw ResourceDomainException::conflict('Organization settings changed. Reload before retrying.');
            }
            $preferences = json_decode((string) ($settings->preferences ?? '{}'), true);
            if (! is_array($preferences)) {
                $preferences = [];
            }
            $current = is_array($preferences['calendar_worktime'] ?? null) ? $preferences['calendar_worktime'] : [];
            if (($current['enabled'] ?? false) !== $enabled) {
                $preferences['calendar_worktime'] = ['enabled' => $enabled];
                $version = (int) $settings->version + 1;
                DB::table('organization_settings')->where('organization_id', $actor['organization_id'])->update([
                    'preferences' => json_encode($preferences, JSON_THROW_ON_ERROR),
                    'version' => $version,
                    'updated_at' => now(),
                ]);
                $this->auditOutbox->recordOrganizationEvent(
                    $actor['organization_id'], $actor['id'], $actor['user_id'],
                    'organization.settings.updated', 'organization_settings', $actor['organization_id'], $requestId,
                    ['fields' => ['calendar_worktime_enabled'], 'version' => (int) $settings->version],
                    ['fields' => ['calendar_worktime_enabled'], 'version' => $version],
                );
            }

            return $this->get($sessionId);
        });
    }
}
