<?php

namespace App\Modules\CommerceDashboard;

use App\Modules\AuditNotification\ActivityNotificationService;
use App\Modules\CalendarTraining\CalendarEventService;
use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\ResourcesCore\ResourceDomainException;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

final class DashboardService
{
    public function __construct(
        private readonly TenantAuthorizer $tenantAuthorizer,
        private readonly ActivityNotificationService $activityNotifications,
        private readonly CalendarEventService $calendar,
        private readonly CourseAttentionProjection $courseAttention,
        private readonly FormalDocumentFreshnessProjection $formalDocumentFreshness,
    ) {}

    /** @return array<string,mixed> */
    public function get(string $sessionId): array
    {
        $membership = $this->tenantAuthorizer->activeMembershipForSession($sessionId);
        $organizationId = $membership['organization_id'];

        $asOf = CarbonImmutable::now('UTC');
        $projection = $this->courseAttention->get($sessionId, $organizationId, $asOf);
        $formalFreshness = $this->formalDocumentFreshness->get($sessionId, $organizationId, $asOf);

        $dashboard = [
            'licenses' => $this->licenseSummary($organizationId),
            'internal_exams' => $this->internalExamSummary($organizationId),
            'activity' => $this->activityNotifications->listActivity($sessionId, 1, 8, [])['data'],
            'calendar' => $this->calendarSummary($sessionId),
        ];

        if ($projection !== null) {
            $dashboard['course_attention'] = $projection;
        }
        if ($formalFreshness !== null) {
            $dashboard['formal_document_freshness'] = $formalFreshness;
        }

        return $dashboard;
    }

    /** @return array{active_count:int,available_count:int} */
    private function licenseSummary(string $organizationId): array
    {
        $effectiveAt = now();

        $available = DB::table('license_inventory_entries')
            ->where('organization_id', $organizationId)
            ->where('status', 'available')
            ->count();

        $active = DB::table('license_inventory_entries as li')
            ->join('license_assignments as la', function ($join): void {
                $join->on('la.organization_id', '=', 'li.organization_id')
                    ->on('la.license_inventory_entry_id', '=', 'li.id');
            })
            ->join('license_activations as ac', function ($join): void {
                $join->on('ac.organization_id', '=', 'la.organization_id')
                    ->on('ac.license_assignment_id', '=', 'la.id');
            })
            ->where('li.organization_id', $organizationId)
            ->where('la.status', 'activated')
            ->where('ac.effective_to', '>', $effectiveAt)
            ->count();

        return [
            'active_count' => $active,
            'available_count' => $available,
        ];
    }

    /** @return array{available_count:int} */
    private function internalExamSummary(string $organizationId): array
    {
        $ledgerAvailable = (int) DB::table('internal_exam_inventory_ledger_entries')
            ->where('organization_id', $organizationId)
            ->sum('available_delta');

        $operationalAvailable = DB::table('internal_exam_inventory_entries')
            ->where('organization_id', $organizationId)
            ->where('current_state', 'available')
            ->count();

        if ($ledgerAvailable < 0 || $ledgerAvailable !== $operationalAvailable) {
            throw ResourceDomainException::conflict(
                'Internal exam inventory ledger and operational availability projection are inconsistent.',
            );
        }

        return ['available_count' => $ledgerAvailable];
    }

    /** @return array{period_start:string,period_end:string,events:list<array<string,mixed>>} */
    private function calendarSummary(string $sessionId): array
    {
        $periodStart = now('Europe/Warsaw')->startOfMonth();
        $periodEnd = $periodStart->copy()->addMonth();

        try {
            $items = $this->calendar->list($sessionId, [
                'from' => $periodStart->format(DATE_ATOM),
                'to' => $periodEnd->format(DATE_ATOM),
                'event_type' => ['general_event', 'driving_lesson'],
            ]);
        } catch (AuthorizationException) {
            // The dashboard remains accessible, but the calendar widget must not
            // bypass the same view permission and resource scopes as the full calendar.
            $items = [];
        }

        $events = [];
        foreach ($items as $item) {
            $planned = ($item['event_type'] === 'general_event' && $item['status'] === 'scheduled')
                || ($item['event_type'] === 'driving_lesson' && $item['status'] === 'planned');
            if (! $planned) {
                continue;
            }

            $events[] = [
                'id' => (string) $item['id'],
                'event_type' => (string) $item['event_type'],
                'name' => $item['name'] === null ? null : (string) $item['name'],
                'starts_at' => (string) $item['starts_at'],
                'ends_at' => (string) $item['ends_at'],
                'status' => (string) $item['status'],
            ];

            if (count($events) === 50) {
                break;
            }
        }

        return [
            'period_start' => $periodStart->format(DATE_ATOM),
            'period_end' => $periodEnd->format(DATE_ATOM),
            'events' => $events,
        ];
    }
}
