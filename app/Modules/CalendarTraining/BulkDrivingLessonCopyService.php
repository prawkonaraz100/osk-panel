<?php

namespace App\Modules\CalendarTraining;

use Illuminate\Support\Facades\DB;

final class BulkDrivingLessonCopyService
{
    public function __construct(private readonly TrainingSessionService $training) {}

    /**
     * Create a copied instructor day as one all-or-nothing transaction.
     *
     * @param  list<array{course_enrollment_id:string,starts_at:string,ends_at:string,instructor_id:string,vehicle_id?:?string,location_id?:?string,display_name?:?string,custom_meeting_place?:?string}>  $lessons
     * @return array{count:int,created:list<array<string,mixed>>}
     */
    public function create(string $sessionId, array $lessons, string $requestId): array
    {
        return DB::transaction(function () use ($sessionId, $lessons, $requestId): array {
            $created = [];
            foreach ($lessons as $lesson) {
                $created[] = $this->training->create(
                    $sessionId,
                    $lesson['course_enrollment_id'],
                    [
                        'session_type' => 'practical',
                        'starts_at' => $lesson['starts_at'],
                        'ends_at' => $lesson['ends_at'],
                        'instructor_id' => $lesson['instructor_id'],
                        'vehicle_id' => $lesson['vehicle_id'] ?? null,
                        'location_id' => $lesson['location_id'] ?? null,
                        'display_name' => $lesson['display_name'] ?? null,
                        'custom_meeting_place' => $lesson['custom_meeting_place'] ?? null,
                    ],
                    $requestId,
                );
            }

            return ['count' => count($created), 'created' => $created];
        });
    }
}
