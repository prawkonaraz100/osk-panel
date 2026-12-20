<?php

namespace App\Modules\CalendarTraining;

use App\Modules\IdentityTenant\TenantAuthorizer;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class CalendarResourceUtilizationService
{
    public function __construct(
        private readonly AvailabilityScopeAuthorizer $scopeAuthorizer,
        private readonly AvailabilitySlotService $slots,
        private readonly TenantAuthorizer $tenantAuthorizer,
    ) {}

    /**
     * Report only explicitly recorded availability slots. This is not a measure
     * of total employee hours or full fleet capacity.
     *
     * @return array<string,mixed>
     */
    public function report(
        string $sessionId,
        string $from,
        string $to,
        string $resourceType = 'all',
        ?string $locationId = null,
    ): array {
        $membership = $this->scopeAuthorizer->membership($sessionId);
        $organizationId = $membership['organization_id'];
        $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $organizationId, 'calendar.resource_utilization.view');
        $timezone = CalendarOrganizationTimezone::forOrganization($organizationId);
        $startLocal = CarbonImmutable::createFromFormat('!Y-m-d', $from, $timezone);
        $endLocal = CarbonImmutable::createFromFormat('!Y-m-d', $to, $timezone);

        if ($startLocal === false || $endLocal === false
            || $startLocal->toDateString() !== $from
            || $endLocal->toDateString() !== $to
            || $endLocal->lessThan($startLocal)) {
            throw new InvalidArgumentException('Resource utilization date range must be ordered valid OSK-local dates.');
        }

        $dateSpanDays = (int) CarbonImmutable::parse($from, 'UTC')->diffInDays(CarbonImmutable::parse($to, 'UTC'));
        if ($dateSpanDays > 30) {
            throw new InvalidArgumentException('Resource utilization date range cannot exceed 31 inclusive local dates.');
        }

        $startUtc = $startLocal->startOfDay()->utc();
        $endExclusiveUtc = $endLocal->addDay()->startOfDay()->utc();
        $slots = $this->slots->list($sessionId, [
            'from' => $startUtc->toIso8601String(),
            'to' => $endExclusiveUtc->toIso8601String(),
            'location_id' => $locationId,
        ]);

        $instructorIds = [];
        $vehicleIds = [];
        foreach ($slots as $slot) {
            if (! in_array($slot['status'], ['available', 'booked'], true)) {
                continue;
            }
            if ($resourceType !== 'vehicle' && is_string($slot['instructor_id']) && $slot['instructor_id'] !== '') {
                $instructorIds[] = $slot['instructor_id'];
            }
            if ($resourceType !== 'instructor' && is_string($slot['vehicle_id']) && $slot['vehicle_id'] !== '') {
                $vehicleIds[] = $slot['vehicle_id'];
            }
        }

        $instructorLabels = $this->instructorLabels($organizationId, array_values(array_unique($instructorIds)));
        $vehicleLabels = $this->vehicleLabels($organizationId, array_values(array_unique($vehicleIds)));
        $instructors = [];
        $vehicles = [];

        foreach ($slots as $slot) {
            if (! in_array($slot['status'], ['available', 'booked'], true)) {
                continue;
            }

            $slotStart = CarbonImmutable::parse((string) $slot['starts_at'])->utc();
            $slotEnd = CarbonImmutable::parse((string) $slot['ends_at'])->utc();
            $booked = $slot['status'] === 'booked';

            if (($resourceType === 'all' || $resourceType === 'instructor') && is_string($slot['instructor_id']) && $slot['instructor_id'] !== '') {
                $id = $slot['instructor_id'];
                $this->addSlot($instructors, $id, $instructorLabels[$id] ?? 'Nieznany instruktor', $slotStart, $slotEnd, $startUtc, $endExclusiveUtc, $startLocal, $endLocal, $booked);
            }
            if (($resourceType === 'all' || $resourceType === 'vehicle') && is_string($slot['vehicle_id']) && $slot['vehicle_id'] !== '') {
                $id = $slot['vehicle_id'];
                $this->addSlot($vehicles, $id, $vehicleLabels[$id] ?? 'Nieznany pojazd', $slotStart, $slotEnd, $startUtc, $endExclusiveUtc, $startLocal, $endLocal, $booked);
            }
        }

        $instructors = $this->finishRows($instructors, $startLocal, $endLocal);
        $vehicles = $this->finishRows($vehicles, $startLocal, $endLocal);

        return [
            'timezone' => $timezone,
            'period' => ['from' => $from, 'to' => $to, 'inclusive_days' => $dateSpanDays + 1],
            'source' => 'availability_slots',
            'metric_label' => 'Obłożenie zapisanych okien dostępności',
            'limitation' => 'Wynik obejmuje wyłącznie zapisane okna dostępności w statusie dostępne lub zarezerwowane. Nie mierzy całego czasu pracy personelu ani pełnej pojemności floty.',
            'totals' => [
                'instructors' => $this->summarize($instructors),
                'vehicles' => $this->summarize($vehicles),
            ],
            'resources' => [
                'instructors' => $resourceType === 'vehicle' ? [] : $instructors,
                'vehicles' => $resourceType === 'instructor' ? [] : $vehicles,
            ],
        ];
    }

    public function canView(string $sessionId): bool
    {
        try {
            $membership = $this->scopeAuthorizer->membership($sessionId);
            $this->tenantAuthorizer->requireOrganizationPermission(
                $sessionId,
                $membership['organization_id'],
                'calendar.resource_utilization.view',
            );
            $this->scopeAuthorizer->visibility($sessionId);

            return true;
        } catch (AuthorizationException) {
            return false;
        }
    }

    /** @param list<string> $ids
     * @return array<string,string>
     */
    private function instructorLabels(string $organizationId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DB::table('staff_profiles')->where('organization_id', $organizationId)->whereIn('id', $ids)
            ->get(['id', 'first_name', 'last_name'])
            ->mapWithKeys(static fn (object $row): array => [(string) $row->id => trim((string) $row->first_name.' '.(string) $row->last_name)])
            ->all();
    }

    /** @param list<string> $ids
     * @return array<string,string>
     */
    private function vehicleLabels(string $organizationId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DB::table('vehicles')->where('organization_id', $organizationId)->whereIn('id', $ids)
            ->get(['id', 'make', 'model', 'registration_number'])
            ->mapWithKeys(static fn (object $row): array => [
                (string) $row->id => trim((string) $row->make.' '.(string) $row->model.' · '.(string) $row->registration_number),
            ])
            ->all();
    }

    /**
     * @param array<string,array<string,mixed>> $rows
     */
    private function addSlot(
        array &$rows,
        string $id,
        string $label,
        CarbonImmutable $slotStart,
        CarbonImmutable $slotEnd,
        CarbonImmutable $rangeStart,
        CarbonImmutable $rangeEnd,
        CarbonImmutable $startLocal,
        CarbonImmutable $endLocal,
        bool $booked,
    ): void {
        $clippedStart = $slotStart->greaterThan($rangeStart) ? $slotStart : $rangeStart;
        $clippedEnd = $slotEnd->lessThan($rangeEnd) ? $slotEnd : $rangeEnd;
        if (! $clippedEnd->greaterThan($clippedStart)) {
            return;
        }

        if (! isset($rows[$id])) {
            $rows[$id] = [
                'id' => $id,
                'label' => $label,
                'booked_slots' => 0,
                'available_slots' => 0,
                'booked_minutes' => 0,
                'available_minutes' => 0,
                'days' => [],
            ];
        }

        if ($booked) {
            $rows[$id]['booked_slots']++;
        } else {
            $rows[$id]['available_slots']++;
        }

        $cursor = $startLocal;
        while ($cursor->lessThanOrEqualTo($endLocal)) {
            $dayStart = $cursor->startOfDay()->utc();
            $dayEnd = $cursor->addDay()->startOfDay()->utc();
            $partStart = $clippedStart->greaterThan($dayStart) ? $clippedStart : $dayStart;
            $partEnd = $clippedEnd->lessThan($dayEnd) ? $clippedEnd : $dayEnd;
            if ($partEnd->greaterThan($partStart)) {
                $minutes = (int) floor($partStart->diffInSeconds($partEnd) / 60);
                $key = $cursor->toDateString();
                if (! isset($rows[$id]['days'][$key])) {
                    $rows[$id]['days'][$key] = [
                        'date' => $key,
                        'booked_slots' => 0,
                        'available_slots' => 0,
                        'booked_minutes' => 0,
                        'available_minutes' => 0,
                    ];
                }
                $minuteField = $booked ? 'booked_minutes' : 'available_minutes';
                $slotField = $booked ? 'booked_slots' : 'available_slots';
                $rows[$id]['days'][$key][$minuteField] += $minutes;
                $rows[$id]['days'][$key][$slotField]++;
                $rows[$id][$minuteField] += $minutes;
            }
            $cursor = $cursor->addDay();
        }
    }

    /** @param array<string,array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function finishRows(array $rows, CarbonImmutable $startLocal, CarbonImmutable $endLocal): array
    {
        $result = [];
        foreach ($rows as $row) {
            $row['eligible_minutes'] = $row['booked_minutes'] + $row['available_minutes'];
            $row['free_minutes'] = $row['available_minutes'];
            $row['occupancy_percent'] = $row['eligible_minutes'] === 0
                ? null
                : round(100 * $row['booked_minutes'] / $row['eligible_minutes'], 2);
            $cursor = $startLocal;
            while ($cursor->lessThanOrEqualTo($endLocal)) {
                $key = $cursor->toDateString();
                if (! isset($row['days'][$key])) {
                    $row['days'][$key] = [
                        'date' => $key,
                        'booked_slots' => 0,
                        'available_slots' => 0,
                        'booked_minutes' => 0,
                        'available_minutes' => 0,
                    ];
                }
                $day = &$row['days'][$key];
                $day['eligible_minutes'] = $day['booked_minutes'] + $day['available_minutes'];
                $day['free_minutes'] = $day['available_minutes'];
                $day['occupancy_percent'] = $day['eligible_minutes'] === 0
                    ? null
                    : round(100 * $day['booked_minutes'] / $day['eligible_minutes'], 2);
                $day['state'] = $day['eligible_minutes'] === 0 ? 'no_comparison_basis' : 'available';
                unset($day);
                $cursor = $cursor->addDay();
            }
            ksort($row['days']);
            $row['days'] = array_values($row['days']);
            $result[] = $row;
        }

        usort($result, static fn (array $left, array $right): int =>
            ($right['booked_minutes'] <=> $left['booked_minutes'])
            ?: strcasecmp((string) $left['label'], (string) $right['label'])
        );

        return $result;
    }

    /** @param list<array<string,mixed>> $rows
     * @return array<string,mixed>
     */
    private function summarize(array $rows): array
    {
        $booked = array_sum(array_column($rows, 'booked_minutes'));
        $available = array_sum(array_column($rows, 'available_minutes'));
        $eligible = $booked + $available;

        return [
            'resources_with_slots' => count($rows),
            'booked_slots' => array_sum(array_column($rows, 'booked_slots')),
            'available_slots' => array_sum(array_column($rows, 'available_slots')),
            'booked_minutes' => $booked,
            'available_minutes' => $available,
            'free_minutes' => $available,
            'eligible_minutes' => $eligible,
            'occupancy_percent' => $eligible === 0 ? null : round(100 * $booked / $eligible, 2),
            'state' => $eligible === 0 ? 'no_comparison_basis' : 'available',
        ];
    }
}
