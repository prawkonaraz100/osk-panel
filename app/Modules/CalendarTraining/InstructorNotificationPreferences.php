<?php

namespace App\Modules\CalendarTraining;

use App\Modules\AuditNotification\AtomicAuditOutbox;
use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\ResourcesCore\ResourceDomainException;
use Illuminate\Support\Facades\DB;

final class InstructorNotificationPreferences
{
    public function __construct(
        private readonly TenantAuthorizer $authorizer,
        private readonly AtomicAuditOutbox $audit,
    ) {}

    /** @return array{booked:bool,cancelled:bool,reminder:bool,schedule_changed:bool} */
    public function current(string $sessionId): array
    {
        $actor = $this->authorizer->activeMembershipForSession($sessionId);

        return $this->forMembership($actor['organization_id'], $actor['id']);
    }

    /**
     * @param  array{booked:bool,cancelled:bool,reminder:bool,schedule_changed:bool}  $values
     * @return array{booked:bool,cancelled:bool,reminder:bool,schedule_changed:bool}
     */
    public function update(string $sessionId, array $values, string $requestId): array
    {
        return DB::transaction(function () use ($sessionId, $values, $requestId): array {
            $snapshot = $this->authorizer->activeMembershipForSession($sessionId);
            $organizationId = $snapshot['organization_id'];
            DB::table('organizations')->where('id', $organizationId)->lockForUpdate()->firstOrFail();
            DB::table('organization_memberships')->where('organization_id', $organizationId)
                ->where('id', $snapshot['id'])->lockForUpdate()->firstOrFail();
            $actor = $this->authorizer->activeMembershipForSession($sessionId);
            if ($actor['id'] !== $snapshot['id'] || $actor['organization_id'] !== $organizationId) {
                throw ResourceDomainException::notFound();
            }
            $settings = DB::table('organization_settings')->where('organization_id', $organizationId)->lockForUpdate()->firstOrFail();
            $before = $this->forMembership($organizationId, $actor['id']);
            if ($before === $values) {
                return $before;
            }

            $preferences = json_decode((string) ($settings->preferences ?? '{}'), true, 512, JSON_THROW_ON_ERROR);
            $preferences['instructor_notifications'][$actor['id']] = $values;
            $version = (int) $settings->version + 1;
            DB::table('organization_settings')->where('organization_id', $organizationId)->update([
                'preferences' => json_encode($preferences, JSON_THROW_ON_ERROR),
                'version' => $version,
                'updated_at' => now(),
            ]);
            $this->audit->recordOrganizationEvent(
                $organizationId, $actor['id'], $actor['user_id'],
                'organization.settings.updated', 'organization', $organizationId, $requestId,
                ['fields' => ['instructor_notifications'], 'version' => (int) $settings->version],
                ['fields' => ['instructor_notifications'], 'version' => $version],
            );

            return $values;
        });
    }

    /** @return array{booked:bool,cancelled:bool,reminder:bool,schedule_changed:bool} */
    public function forMembership(string $organizationId, string $membershipId): array
    {
        $raw = DB::table('organization_settings')->where('organization_id', $organizationId)->value('preferences');
        $preferences = json_decode((string) ($raw ?? '{}'), true);
        $stored = $preferences['instructor_notifications'][$membershipId] ?? [];

        return [
            'booked' => ($stored['booked'] ?? true) === true,
            'cancelled' => ($stored['cancelled'] ?? true) === true,
            'reminder' => ($stored['reminder'] ?? true) === true,
            'schedule_changed' => ($stored['schedule_changed'] ?? false) === true,
        ];
    }

    public function allows(string $organizationId, string $membershipId, string $type): bool
    {
        $key = match ($type) {
            'learner_booking.booked' => 'booked',
            'learner_booking.cancelled' => 'cancelled',
            'learner_booking.reminder' => 'reminder',
            CalendarScheduleNotificationProjector::TYPE => 'schedule_changed',
            default => null,
        };

        return $key !== null && $this->forMembership($organizationId, $membershipId)[$key];
    }
}
