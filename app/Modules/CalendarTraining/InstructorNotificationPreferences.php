<?php

namespace App\Modules\CalendarTraining;

use Illuminate\Support\Facades\DB;

final class InstructorNotificationPreferences
{
    /** @return array{booked:bool,cancelled:bool,reminder:bool} */
    public function forMembership(string $organizationId, string $membershipId): array
    {
        $raw = DB::table('organization_settings')->where('organization_id', $organizationId)->value('preferences');
        $preferences = json_decode((string) ($raw ?? '{}'), true);
        $stored = $preferences['instructor_notifications'][$membershipId] ?? [];

        return [
            'booked' => ($stored['booked'] ?? true) === true,
            'cancelled' => ($stored['cancelled'] ?? true) === true,
            'reminder' => ($stored['reminder'] ?? true) === true,
        ];
    }

    public function allows(string $organizationId, string $membershipId, string $type): bool
    {
        $key = match ($type) {
            'learner_booking.booked' => 'booked',
            'learner_booking.cancelled' => 'cancelled',
            'learner_booking.reminder' => 'reminder',
            default => null,
        };

        return $key !== null && $this->forMembership($organizationId, $membershipId)[$key];
    }
}
