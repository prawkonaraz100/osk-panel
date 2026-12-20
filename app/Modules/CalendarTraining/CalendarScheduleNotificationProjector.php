<?php

namespace App\Modules\CalendarTraining;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use stdClass;

final class CalendarScheduleNotificationProjector
{
    public const TYPE = 'calendar.schedule_changed';

    public function __construct(
        private readonly CalendarScheduleNotificationFeatureAccess $access,
        private readonly InstructorNotificationPreferences $preferences,
    ) {}

    /**
     * Project an office-managed change to an already planned practical lesson.
     * Learner-booking formalization deliberately does not call this projector.
     *
     * @param  list<string>  $changedFields
     */
    public function project(
        string $organizationId,
        string $eventId,
        string $requestId,
        string $trainingSessionId,
        stdClass $before,
        stdClass $after,
        array $changedFields,
    ): void {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Calendar schedule notifications require the business transaction.');
        }

        if (! $this->access->isEnabledForOrganization($organizationId)) {
            return;
        }

        $event = DB::table('domain_events')
            ->where('id', $eventId)
            ->where('organization_id', $organizationId)
            ->where('event_scope', 'organization')
            ->where('aggregate_type', 'training_session')
            ->where('aggregate_id', $trainingSessionId)
            ->where('request_id', $requestId)
            ->first();

        if ($event === null) {
            throw new LogicException('Calendar schedule notification requires its exact source event.');
        }

        $eventType = (string) $event->event_type;
        if (! in_array($eventType, ['training.session.updated', 'training.session.cancelled'], true)) {
            throw new LogicException('Unsupported calendar schedule notification event.');
        }

        if ((string) $after->session_type !== 'practical') {
            return;
        }

        $targets = [];
        $beforeInstructorId = $this->nullableId($before->instructor_id);
        $afterInstructorId = $this->nullableId($after->instructor_id);

        if ($eventType === 'training.session.cancelled') {
            if ($beforeInstructorId !== null) {
                $targets[$beforeInstructorId] = ['kind' => 'cancelled', 'snapshot' => $before];
            }
        } else {
            if (array_intersect(
                ['starts_at', 'ends_at', 'duration_minutes', 'instructor_id', 'vehicle_id', 'location_id'],
                $changedFields,
            ) === []) {
                return;
            }

            if ($beforeInstructorId !== $afterInstructorId) {
                if ($beforeInstructorId !== null) {
                    $targets[$beforeInstructorId] = [
                        'kind' => $afterInstructorId === null ? 'unassigned' : 'reassigned_from',
                        'snapshot' => $before,
                    ];
                }
                if ($afterInstructorId !== null) {
                    $targets[$afterInstructorId] = [
                        'kind' => $beforeInstructorId === null ? 'assigned' : 'reassigned_to',
                        'snapshot' => $after,
                    ];
                }
            } elseif ($afterInstructorId !== null) {
                $targets[$afterInstructorId] = ['kind' => 'updated', 'snapshot' => $after];
            }
        }

        foreach ($targets as $staffProfileId => $target) {
            $recipient = $this->recipient($organizationId, $staffProfileId);
            if ($recipient === null
                || ! $this->preferences->allows($organizationId, (string) $recipient->id, self::TYPE)) {
                continue;
            }

            if (DB::table('notifications')
                ->where('organization_id', $organizationId)
                ->where('source_event_id', $eventId)
                ->where('organization_membership_id', $recipient->id)
                ->exists()) {
                continue;
            }

            /** @var stdClass $snapshot */
            $snapshot = $target['snapshot'];
            $kind = $target['kind'];
            DB::table('notifications')->insert([
                'id' => (string) Str::uuid7(),
                'organization_id' => $organizationId,
                'source_event_id' => $eventId,
                'organization_membership_id' => $recipient->id,
                'user_id' => $recipient->user_id,
                'audience_kind' => 'direct_membership',
                'type' => self::TYPE,
                'read_at' => null,
                'payload' => json_encode([
                    'message' => $this->message($kind),
                    'training_session_id' => $trainingSessionId,
                    'starts_at' => CarbonImmutable::parse((string) $snapshot->starts_at)->utc()->toIso8601String(),
                    'ends_at' => CarbonImmutable::parse((string) $snapshot->ends_at)->utc()->toIso8601String(),
                    'change_kind' => $kind,
                ], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
        }
    }

    private function recipient(string $organizationId, string $staffProfileId): ?stdClass
    {
        return DB::table('staff_membership_links as l')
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
            ->where('l.staff_profile_id', $staffProfileId)
            ->whereNull('l.unlinked_at')
            ->whereNull('s.archived_at')
            ->where('m.status', 'active')
            ->where('u.status', 'active')
            ->orderBy('l.id')
            ->first(['m.id', 'm.user_id']);
    }

    private function nullableId(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private function message(string $kind): string
    {
        return match ($kind) {
            'assigned', 'reassigned_to' => 'Przypisano Ci jazdę w grafiku.',
            'reassigned_from' => 'Jazda została przeniesiona do innego instruktora.',
            'unassigned' => 'Jazda została zdjęta z Twojego grafiku.',
            'cancelled' => 'Jazda została odwołana z Twojego grafiku.',
            'updated' => 'Zmieniono termin lub zasoby jazdy w Twoim grafiku.',
            default => throw new LogicException('Unsupported calendar schedule notification kind.'),
        };
    }
}
