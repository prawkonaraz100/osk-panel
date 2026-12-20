<?php

namespace App\Modules\CalendarTraining;

use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\ResourcesCore\ResourceDomainException;
use Illuminate\Support\Facades\DB;

final class BulkDrivingLessonAssignmentService
{
    public function __construct(
        private readonly TenantAuthorizer $tenantAuthorizer,
        private readonly TrainingSessionService $training,
    ) {}

    /**
     * @param  list<array{training_session_id:string,version:int,instructor_id:string,vehicle_id:?string,location_id:?string}>  $assignments
     * @return array{count:int,updated:list<array<string,mixed>>}
     */
    public function assign(string $sessionId, array $assignments, string $requestId): array
    {
        $ordered = $assignments;
        usort($ordered, static fn (array $left, array $right): int => strcmp($left['training_session_id'], $right['training_session_id']));
        $membership = $this->tenantAuthorizer->activeMembershipForSession($sessionId);
        $organizationId = (string) $membership['organization_id'];

        return DB::transaction(function () use ($sessionId, $assignments, $ordered, $requestId, $organizationId): array {
            $ids = array_column($ordered, 'training_session_id');
            $rows = DB::table('training_sessions')
                ->where('organization_id', $organizationId)
                ->whereIn('id', $ids)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($rows->count() !== count($ordered)) {
                throw ResourceDomainException::notFound('One or more selected driving lessons are unavailable in this organization.');
            }

            foreach ($ordered as $assignment) {
                $row = $rows->get($assignment['training_session_id']);
                if ($row === null || $row->session_type !== 'practical' || $row->status !== 'planned') {
                    throw ResourceDomainException::rule('Only planned formal practical lessons can be assigned in bulk.');
                }
                if ($row->instructor_id !== null && $row->vehicle_id !== null) {
                    throw ResourceDomainException::conflict('A selected lesson no longer needs resource assignment. Refresh the calendar.');
                }
            }

            $updatedById = [];
            foreach ($ordered as $assignment) {
                $id = $assignment['training_session_id'];
                $updatedById[$id] = $this->training->update(
                    $sessionId,
                    $id,
                    [
                        'instructor_id' => $assignment['instructor_id'],
                        'vehicle_id' => $assignment['vehicle_id'],
                        'location_id' => $assignment['location_id'],
                    ],
                    $requestId,
                    '"v'.$assignment['version'].'"',
                    true,
                );
            }

            return [
                'count' => count($assignments),
                'updated' => array_map(
                    static fn (array $assignment): array => $updatedById[$assignment['training_session_id']],
                    $assignments,
                ),
            ];
        });
    }
}
