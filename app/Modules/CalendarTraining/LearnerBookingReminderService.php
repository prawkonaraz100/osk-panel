<?php

namespace App\Modules\CalendarTraining;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class LearnerBookingReminderService
{
    public function __construct(
        private readonly LearnerBookingFeatureAccess $access,
        private readonly LearnerBookingNotificationProjector $projector,
    ) {}

    public function run(): int
    {
        if (! $this->access->globalEnabled() || ! Schema::hasTable('learner_booking_course_bindings')) {
            return 0;
        }

        $now = CarbonImmutable::now();
        $until = $now->addHours(24);
        $created = 0;
        $slots = DB::table('availability_slots as s')
            ->join('learner_booking_course_bindings as b', function ($join): void {
                $join->on('b.organization_id', '=', 's.organization_id')
                    ->on('b.availability_slot_id', '=', 's.id');
            })
            ->where('s.status', 'booked')->whereNull('s.training_session_id')
            ->where('s.starts_at', '>', $now)->where('s.starts_at', '<=', $until)
            ->select(['s.id', 's.organization_id'])->orderBy('s.id')->cursor();

        foreach ($slots as $candidate) {
            $created += DB::transaction(function () use ($candidate, $now, $until): int {
                $organizationId = (string) $candidate->organization_id;
                $slotId = (string) $candidate->id;
                $organization = DB::table('organizations')->where('id', $organizationId)
                    ->where('status', 'active')->lockForUpdate()->first();
                if ($organization === null || ! $this->access->isEnabledForOrganization($organizationId)) {
                    return 0;
                }

                $slot = DB::table('availability_slots')->where('organization_id', $organizationId)
                    ->where('id', $slotId)->where('status', 'booked')->whereNull('training_session_id')
                    ->where('starts_at', '>', $now)->where('starts_at', '<=', $until)
                    ->lockForUpdate()->first();
                if ($slot === null) {
                    return 0;
                }

                $source = DB::table('domain_events as e')
                    ->join('audit_logs as a', 'a.id', '=', 'e.required_audit_log_id')
                    ->where('e.organization_id', $organizationId)->where('e.event_scope', 'organization')
                    ->where('e.aggregate_type', 'availability_slot')->where('e.aggregate_id', $slotId)
                    ->where('e.event_type', 'availability.slot.booked')->where('a.actor_kind', 'learner')
                    ->orderByDesc('e.occurred_at')->orderByDesc('e.id')->first(['e.id']);
                if ($source === null) {
                    return 0;
                }

                $existing = DB::table('domain_events')->where('organization_id', $organizationId)
                    ->where('event_type', 'learner_booking.reminder')->where('causation_event_id', $source->id)
                    ->first(['id']);
                $eventId = $existing === null ? (string) Str::uuid7() : (string) $existing->id;
                if ($existing === null) {
                    DB::table('domain_events')->insert([
                        'id' => $eventId,
                        'event_scope' => 'organization',
                        'organization_id' => $organizationId,
                        'event_type' => 'learner_booking.reminder',
                        'aggregate_reference_mode' => 'snapshot_only',
                        'aggregate_type' => 'availability_slot',
                        'aggregate_id' => $slotId,
                        'request_id' => (string) Str::uuid7(),
                        'causation_event_id' => $source->id,
                        'required_audit_log_id' => null,
                        'occurred_at' => $now,
                        'created_at' => $now,
                    ]);
                }

                $before = DB::table('notifications')->where('organization_id', $organizationId)
                    ->where('source_event_id', $eventId)->count();
                $this->projector->project($organizationId, $eventId, $slotId);

                return DB::table('notifications')->where('organization_id', $organizationId)
                    ->where('source_event_id', $eventId)->count() - $before;
            });
        }

        return $created;
    }
}
