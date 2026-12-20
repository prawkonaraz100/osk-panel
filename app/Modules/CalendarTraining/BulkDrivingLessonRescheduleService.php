<?php

namespace App\Modules\CalendarTraining;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class BulkDrivingLessonRescheduleService
{
    public function __construct(private readonly TrainingSessionService $training) {}

    /**
     * @param  list<array{training_session_id:string,version:int,starts_at:string,ends_at:string,instructor_id:string,vehicle_id:?string,location_id:?string}>  $updates
     * @return array{count:int,updated:list<array<string,mixed>>}
     */
    public function reschedule(string $sessionId, array $updates, string $requestId): array
    {
        $ordered = $updates;
        usort($ordered, static fn (array $left, array $right): int => strcmp($left['training_session_id'], $right['training_session_id']));

        return DB::transaction(function () use ($sessionId, $updates, $ordered, $requestId): array {
            $updatedById = [];

            foreach ($ordered as $update) {
                $id = $update['training_session_id'];
                $updated = $this->training->update(
                    $sessionId,
                    $id,
                    [
                        'starts_at' => $update['starts_at'],
                        'ends_at' => $update['ends_at'],
                        'instructor_id' => $update['instructor_id'],
                        'vehicle_id' => $update['vehicle_id'],
                        'location_id' => $update['location_id'],
                    ],
                    $requestId,
                    '"v'.$update['version'].'"',
                    true,
                );
                $updated['starts_at'] = CarbonImmutable::parse((string) $updated['starts_at'])->utc()->toIso8601String();
                $updated['ends_at'] = CarbonImmutable::parse((string) $updated['ends_at'])->utc()->toIso8601String();
                $updatedById[$id] = $updated;
            }

            return [
                'count' => count($updates),
                'updated' => array_map(
                    static fn (array $update): array => $updatedById[$update['training_session_id']],
                    $updates,
                ),
            ];
        });
    }
}
