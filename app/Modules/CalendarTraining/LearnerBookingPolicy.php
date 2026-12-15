<?php

namespace App\Modules\CalendarTraining;

use App\Modules\ResourcesCore\ResourceDomainException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class LearnerBookingPolicy
{
    /** @return array{mode:string,max_upcoming_bookings:int,minimum_booking_notice_hours:int,cancellation_cutoff_hours:int,reschedule_cutoff_hours:int} */
    public function defaults(): array
    {
        return [
            'mode' => 'office_approval',
            'max_upcoming_bookings' => 4,
            'minimum_booking_notice_hours' => 12,
            'cancellation_cutoff_hours' => 24,
            'reschedule_cutoff_hours' => 24,
        ];
    }

    /** @return array{mode:string,max_upcoming_bookings:int,minimum_booking_notice_hours:int,cancellation_cutoff_hours:int,reschedule_cutoff_hours:int} */
    public function forOrganization(string $organizationId): array
    {
        $preferences = DB::table('organization_settings')->where('organization_id', $organizationId)->value('preferences');
        $decoded = json_decode((string) ($preferences ?? '{}'), true);
        $stored = is_array($decoded) && is_array($decoded['learner_booking'] ?? null) ? $decoded['learner_booking'] : [];

        return [...$this->defaults(), ...array_intersect_key($stored, $this->defaults())];
    }

    /** @param array<string,mixed> $input
     *  @return array{mode:string,max_upcoming_bookings:int,minimum_booking_notice_hours:int,cancellation_cutoff_hours:int,reschedule_cutoff_hours:int}
     */
    public function validate(array $input): array
    {
        $policy = [...$this->defaults(), ...$input];
        if (! in_array($policy['mode'], ['office_approval', 'instant'], true)
            || ! is_int($policy['max_upcoming_bookings']) || $policy['max_upcoming_bookings'] < 1 || $policy['max_upcoming_bookings'] > 12
            || ! is_int($policy['minimum_booking_notice_hours']) || $policy['minimum_booking_notice_hours'] < 0 || $policy['minimum_booking_notice_hours'] > 168
            || ! is_int($policy['cancellation_cutoff_hours']) || $policy['cancellation_cutoff_hours'] < 0 || $policy['cancellation_cutoff_hours'] > 168
            || ! is_int($policy['reschedule_cutoff_hours']) || $policy['reschedule_cutoff_hours'] < 0 || $policy['reschedule_cutoff_hours'] > 168) {
            throw ResourceDomainException::rule('Invalid learner booking policy.');
        }

        return $policy;
    }

    /** @param array{mode:string,max_upcoming_bookings:int,minimum_booking_notice_hours:int,cancellation_cutoff_hours:int,reschedule_cutoff_hours:int} $policy */
    public function assertCanBook(string $organizationId, string $studentId, string $startsAt, array $policy, ?string $excludeSlotId = null): void
    {
        $start = CarbonImmutable::parse($startsAt);
        $minimumStart = CarbonImmutable::now('UTC')->addHours($policy['minimum_booking_notice_hours']);
        if ($start->lessThan($minimumStart)) {
            throw ResourceDomainException::rule('This published slot is inside the school minimum booking notice window.');
        }

        $query = DB::table('learner_booking_course_bindings as b')
            ->join('availability_slots as s', function ($join): void {
                $join->on('s.organization_id', '=', 'b.organization_id')->on('s.id', '=', 'b.availability_slot_id');
            })
            ->where('b.organization_id', $organizationId)
            ->where('b.student_id', $studentId)
            ->where('s.status', 'booked')
            ->where('s.starts_at', '>', now());
        if ($excludeSlotId !== null) {
            $query->where('s.id', '<>', $excludeSlotId);
        }
        if ($query->count() >= $policy['max_upcoming_bookings']) {
            throw ResourceDomainException::rule('The school maximum number of upcoming learner bookings has been reached.');
        }
    }

    /** @param array{mode:string,max_upcoming_bookings:int,minimum_booking_notice_hours:int,cancellation_cutoff_hours:int,reschedule_cutoff_hours:int} $policy */
    public function assertCanCancel(string $startsAt, array $policy): void
    {
        $cutoff = CarbonImmutable::now('UTC')->addHours($policy['cancellation_cutoff_hours']);
        if (CarbonImmutable::parse($startsAt)->lessThanOrEqualTo($cutoff)) {
            throw ResourceDomainException::rule('The school cancellation deadline has passed for this booking.');
        }
    }

    /** @param array{mode:string,max_upcoming_bookings:int,minimum_booking_notice_hours:int,cancellation_cutoff_hours:int,reschedule_cutoff_hours:int} $policy */
    public function assertCanReschedule(string $organizationId, string $studentId, string $oldStartsAt, string $newStartsAt, string $oldSlotId, array $policy): void
    {
        $cutoff = CarbonImmutable::now('UTC')->addHours($policy['reschedule_cutoff_hours']);
        if (CarbonImmutable::parse($oldStartsAt)->lessThanOrEqualTo($cutoff)) {
            throw ResourceDomainException::rule('The school rescheduling deadline has passed for this booking.');
        }
        $this->assertCanBook($organizationId, $studentId, $newStartsAt, $policy, $oldSlotId);
    }
}
