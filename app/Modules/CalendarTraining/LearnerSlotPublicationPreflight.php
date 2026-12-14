<?php

namespace App\Modules\CalendarTraining;

use App\Modules\ResourcesCore\ResourceDomainException;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class LearnerSlotPublicationPreflight
{
    public function __construct(private readonly AvailabilityScopeAuthorizer $scopeAuthorizer) {}

    /**
     * Staff-only preview of a version-bound publication candidate.
     * This is not a publication, reservation or durable authorization.
     * A future write must repeat all checks under transaction locks.
     *
     * @return array{slot_id:string,slot_version:int,driving_category_id:string,starts_at:string,ends_at:string}
     */
    public function preview(string $sessionId, string $slotId, string $categoryId, int $expectedVersion): array
    {
        $membership = $this->scopeAuthorizer->membership($sessionId);
        if (! Str::isUuid($slotId)) {
            throw ResourceDomainException::notFound();
        }

        $slot = DB::table('availability_slots')
            ->where('organization_id', $membership['organization_id'])
            ->where('id', $slotId)
            ->first();
        if ($slot === null) {
            throw ResourceDomainException::notFound();
        }

        $instructorId = $slot->instructor_id === null ? null : (string) $slot->instructor_id;
        $actor = $this->scopeAuthorizer->requireTarget($sessionId, $slot, $instructorId);
        if ($actor['organization_id'] !== $membership['organization_id']) {
            throw ResourceDomainException::notFound();
        }

        if ($expectedVersion !== (int) $slot->version) {
            throw ResourceDomainException::conflict('AvailabilitySlot changed since it was loaded.');
        }
        if ($slot->status !== 'available' || $slot->booked_student_id !== null
            || $slot->booked_at !== null || $slot->training_session_id !== null) {
            throw ResourceDomainException::conflict('Only an available unbooked slot can be offered to learners.');
        }

        $timezone = CalendarOrganizationTimezone::forOrganization($actor['organization_id']);
        $start = CarbonImmutable::parse((string) $slot->starts_at)->setTimezone($timezone);
        $end = CarbonImmutable::parse((string) $slot->ends_at)->setTimezone($timezone);
        if ($start->lessThanOrEqualTo(CarbonImmutable::now('UTC')->setTimezone($timezone))
            || $end->lessThanOrEqualTo($start)
            || (int) $start->second !== 0 || (int) $end->second !== 0
            || (int) $start->micro !== 0 || (int) $end->micro !== 0) {
            throw ResourceDomainException::rule('Learner slot requires a future whole-minute interval.');
        }

        $organizationId = $actor['organization_id'];
        if (! DB::table('organizations')->where('id', $organizationId)->where('status', 'active')->exists()) {
            throw ResourceDomainException::rule('Active organization is required.');
        }

        if (! Str::isUuid($categoryId) || ! DB::table('driving_categories')
            ->where('id', $categoryId)
            ->where('active', true)
            ->where(function (Builder $query) use ($start): void {
                $query->whereNull('valid_from')->orWhere('valid_from', '<=', $start->toDateString());
            })
            ->where(function (Builder $query) use ($end): void {
                $query->whereNull('valid_to')->orWhere('valid_to', '>=', $end->toDateString());
            })
            ->exists()) {
            throw ResourceDomainException::rule('An active driving category valid for this interval is required.');
        }

        if ($instructorId === null || ! DB::table('staff_profiles as s')
            ->join('staff_type_assignments as t', 't.staff_profile_id', '=', 's.id')
            ->join('staff_category_assignments as c', 'c.staff_profile_id', '=', 's.id')
            ->where('s.organization_id', $organizationId)
            ->where('s.id', $instructorId)
            ->whereNull('s.archived_at')
            ->where('t.staff_type_code', 'Instructor')
            ->where('c.driving_category_id', $categoryId)
            ->exists()) {
            throw ResourceDomainException::rule('An active Instructor assigned to the selected category is required.');
        }

        if ($slot->vehicle_id !== null && ! DB::table('vehicles as v')
            ->join('vehicle_category_assignments as c', 'c.vehicle_id', '=', 'v.id')
            ->where('v.organization_id', $organizationId)
            ->where('v.id', $slot->vehicle_id)
            ->whereNull('v.archived_at')
            ->where('c.driving_category_id', $categoryId)
            ->exists()) {
            throw ResourceDomainException::rule('Assigned vehicle must be active and match the selected category.');
        }

        if ($slot->location_id !== null && ! DB::table('locations')
            ->where('organization_id', $organizationId)
            ->where('id', $slot->location_id)
            ->whereNull('archived_at')
            ->exists()) {
            throw ResourceDomainException::rule('Assigned location must be active in the same organization.');
        }

        $conflict = DB::table('calendar_resource_claims')
            ->where('organization_id', $organizationId)
            ->where(function (Builder $query) use ($instructorId, $slot): void {
                $query->where('instructor_id', $instructorId);
                if ($slot->vehicle_id !== null) {
                    $query->orWhere('vehicle_id', $slot->vehicle_id);
                }
                if ($slot->location_id !== null) {
                    $query->orWhere('location_id', $slot->location_id);
                }
            })
            ->where('starts_at', '<', $end->toIso8601String())
            ->where('ends_at', '>', $start->toIso8601String())
            ->exists();
        if ($conflict) {
            throw new ResourceDomainException('CALENDAR_RESOURCE_CONFLICT', 409, 'Slot overlaps an occupied resource.');
        }

        return [
            'slot_id' => $slotId,
            'slot_version' => (int) $slot->version,
            'driving_category_id' => $categoryId,
            'starts_at' => $start->toIso8601String(),
            'ends_at' => $end->toIso8601String(),
        ];
    }
}
