<?php

namespace App\Modules\CalendarTraining;

use App\Modules\IdentityTenant\TenantAuthorizer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class CalendarWeeklyDispatchPdfService
{
    public function __construct(
        private readonly CalendarEventService $calendar,
        private readonly TenantAuthorizer $tenantAuthorizer,
        private readonly CalendarWeeklyDispatchPdfRenderer $renderer,
    ) {}

    /** @return array{bytes:string,filename:string,row_count:int,timezone:string} */
    public function download(string $sessionId, string $weekStart): array
    {
        $context = $this->calendar->context($sessionId);
        $timezone = $context['timezone'];
        $localStart = CarbonImmutable::createFromFormat('!Y-m-d', $weekStart, $timezone);
        if (! $localStart instanceof CarbonImmutable || $localStart->format('Y-m-d') !== $weekStart) {
            throw new \InvalidArgumentException('Weekly plan start must be a valid organization-local Monday.');
        }

        if ($localStart->isoWeekday() !== 1) {
            throw new \InvalidArgumentException('Weekly plan start must be a Monday.');
        }
        $localEnd = $localStart->addWeek()->startOfDay();
        $from = $localStart->startOfDay()->utc()->toIso8601String();
        $to = $localEnd->utc()->toIso8601String();
        $items = array_values(array_filter(
            $this->calendar->list($sessionId, ['from' => $from, 'to' => $to]),
            static fn (array $item): bool => ($item['event_type'] ?? null) === 'driving_lesson',
        ));
        usort($items, static function (array $left, array $right): int {
            $time = strcmp((string) $left['starts_at'], (string) $right['starts_at']);

            return $time !== 0 ? $time : strcmp((string) $left['id'], (string) $right['id']);
        });

        $membership = $this->tenantAuthorizer->activeMembershipForSession($sessionId);
        $organizationId = $membership['organization_id'];
        $organizationName = (string) (DB::table('organizations')
            ->where('id', $organizationId)
            ->value('name') ?? 'OSK');

        $studentNames = $this->names('students', $organizationId, $this->ids($items, 'student_id'), 'first_name', 'last_name');
        $instructorNames = $this->names('staff_profiles', $organizationId, $this->ids($items, 'instructor_id'), 'first_name', 'last_name');
        $vehicleNames = $this->vehicleNames($organizationId, $this->ids($items, 'vehicle_id'));
        $locationNames = $this->locationNames($organizationId, $this->ids($items, 'location_id'));

        $plannedCount = count(array_filter($items, static fn (array $item): bool => ($item['status'] ?? null) === 'planned'));
        $completedCount = count(array_filter($items, static fn (array $item): bool => ($item['status'] ?? null) === 'completed'));
        $cancelledCount = count(array_filter($items, static fn (array $item): bool => ($item['status'] ?? null) === 'cancelled'));
        $unassignedCount = count(array_filter($items, static fn (array $item): bool => empty($item['instructor_id']) || empty($item['vehicle_id'])));
        $summary = 'Zaplanowane: '.$plannedCount.' · Zakończone: '.$completedCount.' · Anulowane: '.$cancelledCount.' · Brak przydziału: '.$unassignedCount;

        $weekdayLabels = [1 => 'Pon', 2 => 'Wt', 3 => 'Śr', 4 => 'Czw', 5 => 'Pt', 6 => 'Sob', 7 => 'Niedz'];
        $rows = [];
        foreach ($items as $item) {
            $start = CarbonImmutable::parse((string) $item['starts_at'])->setTimezone($timezone);
            $end = CarbonImmutable::parse((string) $item['ends_at'])->setTimezone($timezone);
            $time = $weekdayLabels[$start->isoWeekday()].' '.$start->format('d.m').' · '.$start->format('H:i').'–'.$end->format('H:i');
            $rows[] = [
                'time' => $time,
                'type' => match ($item['event_type']) {
                    'driving_lesson' => 'Jazda',
                    'group_theory_session' => 'Teoria grupowa',
                    'important_date' => 'Ważna data',
                    default => 'Wydarzenie',
                },
                'status' => $this->statusLabel((string) $item['status']),
                'title' => trim((string) ($item['name'] ?? '')) !== '' ? (string) $item['name'] : match ($item['event_type']) {
                    'driving_lesson' => 'Jazda',
                    'group_theory_session' => 'Teoria grupowa',
                    'important_date' => 'Ważna data',
                    default => 'Wydarzenie',
                },
                'student' => $this->lookup($studentNames, $item['student_id'] ?? null),
                'instructor' => empty($item['instructor_id']) ? 'Brak przydziału' : $this->lookup($instructorNames, $item['instructor_id']),
                'vehicle' => empty($item['vehicle_id']) ? 'Brak przydziału' : $this->lookup($vehicleNames, $item['vehicle_id']),
                'location' => $this->lookup($locationNames, $item['location_id'] ?? null) ?: (string) ($item['custom_meeting_place'] ?? '—'),
            ];
        }

        $generatedAt = CarbonImmutable::now('UTC')->setTimezone($timezone)->format('Y-m-d H:i:s P');
        $bytes = $this->renderer->render([
            'organization_name' => $organizationName,
            'date' => $weekStart.' – '.$localEnd->subDay()->format('Y-m-d'),
            'timezone' => $timezone,
            'generated_at' => $generatedAt,
            'summary' => $summary,
        ], $rows);

        return [
            'bytes' => $bytes,
            'filename' => 'plan-tygodnia-'.$weekStart.'.pdf',
            'row_count' => count($rows),
            'timezone' => $timezone,
        ];
    }

    /**
     * @param  list<array<string,mixed>>  $items
     * @return list<string>
     */
    private function ids(array $items, string $field): array
    {
        return array_values(array_unique(array_filter(array_map(
            static fn (array $item): ?string => isset($item[$field]) && is_string($item[$field]) ? $item[$field] : null,
            $items,
        ))));
    }

    /**
     * @param  list<string>  $ids
     * @return array<string,string>
     */
    private function names(string $table, string $organizationId, array $ids, string $first, string $last): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = DB::table($table)
            ->where('organization_id', $organizationId)
            ->whereIn('id', $ids)
            ->get(['id', $first, $last]);

        $result = [];
        foreach ($rows as $row) {
            $result[(string) $row->id] = trim((string) $row->{$first}.' '.(string) $row->{$last});
        }

        return $result;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string,string>
     */
    private function vehicleNames(string $organizationId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = DB::table('vehicles')->where('organization_id', $organizationId)->whereIn('id', $ids)
            ->get(['id', 'make', 'model', 'registration_number_normalized']);
        $result = [];
        foreach ($rows as $row) {
            $result[(string) $row->id] = trim((string) $row->make.' '.(string) $row->model.' · '.$this->formatRegistrationNumber((string) $row->registration_number_normalized));
        }

        return $result;
    }

    private function formatRegistrationNumber(string $value): string
    {
        $normalized = (string) preg_replace('/\s+/', '', trim($value));

        return (string) preg_replace('/^([A-Z]{1,3})(?=\d)/i', '$1 ', $normalized);
    }

    /**
     * @param  list<string>  $ids
     * @return array<string,string>
     */
    private function locationNames(string $organizationId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = DB::table('locations')->where('organization_id', $organizationId)->whereIn('id', $ids)->get(['id', 'name']);
        $result = [];
        foreach ($rows as $row) {
            $result[(string) $row->id] = (string) $row->name;
        }

        return $result;
    }

    /** @param array<string,string> $map */
    private function lookup(array $map, mixed $id): string
    {
        return is_string($id) ? ($map[$id] ?? '—') : '—';
    }

    private function statusLabel(string $status): string
    {
        return match ($status) {
            'scheduled' => 'Zaplanowane',
            'planned' => 'Zaplanowana',
            'booked' => 'Zarezerwowane',
            'booked_unformalized' => 'Do sformalizowania',
            'completed' => 'Zakończone',
            'cancelled' => 'Anulowane',
            default => 'Status: '.$status,
        };
    }
}
