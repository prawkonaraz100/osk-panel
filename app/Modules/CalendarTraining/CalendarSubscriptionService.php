<?php

namespace App\Modules\CalendarTraining;

use App\Modules\AuditNotification\AtomicAuditOutbox;
use App\Modules\ResourcesCore\ResourceDomainException;
use Illuminate\Support\Facades\DB;

final class CalendarSubscriptionService
{
    public function __construct(
        private readonly CalendarEventScopeAuthorizer $scope,
        private readonly AtomicAuditOutbox $audit,
    ) {}

    /** @return array{enabled:bool} */
    public function status(string $sessionId, string $instructorId): array
    {
        $actor = $this->authorize($sessionId, $instructorId);
        $raw = DB::table('organization_settings')->where('organization_id', $actor['organization_id'])->value('preferences');
        $preferences = json_decode((string) ($raw ?? '{}'), true);

        return ['enabled' => isset($preferences['calendar_subscriptions'][$instructorId])];
    }

    /** @return array{enabled:bool,token?:string} */
    public function change(string $sessionId, string $instructorId, bool $enabled, string $requestId): array
    {
        $snapshot = $this->authorize($sessionId, $instructorId);

        return DB::transaction(function () use ($sessionId, $instructorId, $enabled, $requestId, $snapshot): array {
            $organizationId = $snapshot['organization_id'];
            DB::table('organizations')->where('id', $organizationId)->lockForUpdate()->firstOrFail();
            $actor = $this->authorize($sessionId, $instructorId);
            if ($actor['organization_id'] !== $organizationId || $actor['id'] !== $snapshot['id']) {
                throw ResourceDomainException::notFound();
            }
            $settings = DB::table('organization_settings')->where('organization_id', $organizationId)->lockForUpdate()->firstOrFail();
            $preferences = json_decode((string) ($settings->preferences ?? '{}'), true, 512, JSON_THROW_ON_ERROR);
            $result = ['enabled' => $enabled];
            if ($enabled) {
                $token = bin2hex(random_bytes(32));
                $preferences['calendar_subscriptions'][$instructorId] = [
                    'token_hash' => hash('sha256', $token),
                    'membership_id' => $actor['id'],
                    'authorization_version' => $actor['authorization_version'],
                ];
                $result['token'] = $token;
            } elseif (isset($preferences['calendar_subscriptions'][$instructorId])) {
                unset($preferences['calendar_subscriptions'][$instructorId]);
            } else {
                return $result;
            }
            $version = (int) $settings->version + 1;
            DB::table('organization_settings')->where('organization_id', $organizationId)->update([
                'preferences' => json_encode($preferences, JSON_THROW_ON_ERROR),
                'version' => $version,
                'updated_at' => now(),
            ]);
            $this->audit->recordOrganizationEvent(
                $organizationId, $actor['id'], $actor['user_id'],
                'organization.settings.updated', 'organization', $organizationId, $requestId,
                ['fields' => ['calendar_subscriptions'], 'version' => (int) $settings->version],
                ['fields' => ['calendar_subscriptions'], 'version' => $version],
            );

            return $result;
        });
    }

    /** @return array{id:string,organization_id:string,user_id:string,status:string,is_owner:bool,version:int,authorization_version:int} */
    private function authorize(string $sessionId, string $instructorId): array
    {
        $visibility = $this->scope->visibility($sessionId);
        $actor = $this->scope->requireCreate($sessionId, $instructorId);
        if ($actor['id'] !== $visibility['membership']['id']
            || (! $visibility['unrestricted'] && $visibility['own_instructor_id'] !== $instructorId)
            || ! DB::table('staff_profiles')->where('organization_id', $actor['organization_id'])
                ->where('id', $instructorId)->whereNull('archived_at')->exists()) {
            throw ResourceDomainException::notFound();
        }

        return $actor;
    }
}
