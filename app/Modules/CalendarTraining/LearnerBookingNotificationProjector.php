<?php

namespace App\Modules\CalendarTraining;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

final class LearnerBookingNotificationProjector
{
    public const TYPES = ['learner_booking.booked', 'learner_booking.cancelled', 'learner_booking.reminder'];

    public function __construct(
        private readonly LearnerBookingFeatureAccess $access,
        private readonly InstructorNotificationPreferences $preferences,
    ) {}

    public function project(string $organizationId, string $eventId, string $slotId): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Booking notifications require the business transaction.');
        }

        if (! $this->access->isEnabledForOrganization($organizationId)) {
            return;
        }

        $event = DB::table('domain_events')
            ->where('id', $eventId)->where('organization_id', $organizationId)
            ->where('event_scope', 'organization')->where('aggregate_type', 'availability_slot')
            ->where('aggregate_id', $slotId)->first();
        if ($event === null) {
            throw new LogicException('Booking notification requires the exact source event.');
        }

        $type = match ((string) $event->event_type) {
            'availability.slot.booked' => 'learner_booking.booked',
            'availability.slot.cancelled' => 'learner_booking.cancelled',
            'learner_booking.reminder' => 'learner_booking.reminder',
            default => throw new LogicException('Unsupported booking notification event.'),
        };
        $slot = DB::table('availability_slots')->where('organization_id', $organizationId)
            ->where('id', $slotId)->firstOrFail();
        if ($slot->instructor_id === null) {
            return;
        }

        $recipient = DB::table('staff_membership_links as l')
            ->join('staff_profiles as s', function ($join): void {
                $join->on('s.organization_id', '=', 'l.organization_id')
                    ->on('s.id', '=', 'l.staff_profile_id');
            })
            ->join('organization_memberships as m', function ($join): void {
                $join->on('m.organization_id', '=', 'l.organization_id')
                    ->on('m.id', '=', 'l.organization_membership_id');
            })
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('l.organization_id', $organizationId)
            ->where('l.staff_profile_id', $slot->instructor_id)
            ->whereNull('l.unlinked_at')->whereNull('s.archived_at')
            ->where('m.status', 'active')->where('u.status', 'active')
            ->first(['m.id', 'm.user_id']);
        if ($recipient === null || ! $this->preferences->allows($organizationId, (string) $recipient->id, $type)) {
            return;
        }

        if (DB::table('notifications')->where('organization_id', $organizationId)
            ->where('source_event_id', $eventId)->where('organization_membership_id', $recipient->id)->exists()) {
            return;
        }

        DB::table('notifications')->insert([
            'id' => (string) Str::uuid7(),
            'organization_id' => $organizationId,
            'source_event_id' => $eventId,
            'organization_membership_id' => $recipient->id,
            'user_id' => $recipient->user_id,
            'audience_kind' => 'direct_membership',
            'type' => $type,
            'payload' => json_encode([
                'message' => match ($type) {
                    'learner_booking.booked' => 'Kursant zarezerwował jazdę.',
                    'learner_booking.cancelled' => 'Kursant anulował termin jazdy.',
                    'learner_booking.reminder' => 'Przypomnienie o nadchodzącej jeździe.',
                },
                'slot_id' => $slotId,
                'starts_at' => (string) $slot->starts_at,
                'ends_at' => (string) $slot->ends_at,
            ], JSON_THROW_ON_ERROR),
            'read_at' => null,
            'created_at' => now(),
        ]);
    }
}
