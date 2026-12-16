<?php

namespace App\Modules\CalendarTraining;

use App\Modules\IdentityTenant\TenantAuthorizer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

final class GroupTrainingSessionService
{
    public function __construct(
        private readonly TenantAuthorizer $tenants,
        private readonly ScheduleClaimService $scheduleClaims,
    ) {}

    /** @return list<array<string,mixed>> */
    public function eligibleCourses(string $authSessionId): array
    {
        $membership = $this->tenants->activeMembershipForSession($authSessionId);
        $this->tenants->requireOrganizationPermission($authSessionId, $membership['organization_id'], 'group_training_sessions.view');

        return array_values(DB::table('course_enrollments as c')
            ->join('students as s', function ($join): void {
                $join->on('s.id', '=', 'c.student_id')->on('s.organization_id', '=', 'c.organization_id');
            })
            ->join('driving_categories as dc', 'dc.id', '=', 'c.driving_category_id')
            ->where('c.organization_id', $membership['organization_id'])
            ->whereNull('c.completed_at')->whereNull('c.cancelled_at')
            ->where('c.training_stage', '<>', 'training_completed')
            ->select(['c.id', 'c.student_id', 'dc.code as driving_category_code', 'c.training_type', 'c.training_stage',
                's.first_name as student_first_name', 's.last_name as student_last_name'])
            ->orderBy('s.last_name')->orderBy('s.first_name')->orderBy('c.id')->limit(500)->get()
            ->map(static fn ($row): array => (array) $row)->all());
    }

    /** @return list<array<string,mixed>> */
    public function list(string $authSessionId): array
    {
        $membership = $this->tenants->activeMembershipForSession($authSessionId);
        $this->tenants->requireOrganizationPermission($authSessionId, $membership['organization_id'], 'group_training_sessions.view');

        return array_values(DB::table('group_training_sessions as s')
            ->where('s.organization_id', $membership['organization_id'])
            ->select(['s.id', 's.starts_at', 's.ends_at', 's.duration_minutes', 's.status', 's.version'])
            ->selectSub(
                DB::table('group_training_session_participants as p')
                    ->selectRaw('COUNT(*)')
                    ->whereColumn('p.group_training_session_id', 's.id')
                    ->whereColumn('p.organization_id', 's.organization_id'),
                'participant_count',
            )
            ->orderByDesc('s.starts_at')->limit(50)->get()
            ->map(static fn ($row): array => (array) $row)->all());
    }

    /**
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    public function create(string $authSessionId, array $input): array
    {
        $membership = $this->tenants->activeMembershipForSession($authSessionId);
        $this->tenants->requireOrganizationPermission($authSessionId, $membership['organization_id'], 'group_training_sessions.create');
        $this->tenants->requireOrganizationPermission($authSessionId, $membership['organization_id'], 'group_training_sessions.view');

        return DB::transaction(function () use ($membership, $input, $authSessionId): array {
            $courses = DB::table('course_enrollments')->where('organization_id', $membership['organization_id'])
                ->whereIn('id', $input['course_enrollment_ids'])->whereNull('completed_at')->whereNull('cancelled_at')->lockForUpdate()->get();
            if ($courses->count() !== count(array_unique($input['course_enrollment_ids']))) {
                throw new AuthorizationException('Every participant course must be active in the current organization.');
            }
            $studentIds = array_values($courses->pluck('student_id')->map(static fn ($id): string => (string) $id)->all());
            if (count($studentIds) !== count(array_unique($studentIds))) {
                throw ValidationException::withMessages([
                    'course_enrollment_ids' => ['A student may participate only once in a group theory session.'],
                ]);
            }
            $instructor = DB::table('staff_profiles')->where('organization_id', $membership['organization_id'])->where('id', $input['instructor_id'])->exists();
            if (! $instructor) {
                throw new AuthorizationException('Instructor is outside the current organization.');
            }
            $starts = now()->parse($input['starts_at']);
            $ends = now()->parse($input['ends_at']);
            $minutes = (int) $starts->diffInMinutes($ends);
            if ($minutes < 1 || $ends->lessThanOrEqualTo($starts)) {
                throw new LogicException('Group theory session interval must be positive.');
            }
            $id = (string) Str::uuid7();
            $now = now();
            DB::table('group_training_sessions')->insert([
                'id' => $id, 'organization_id' => $membership['organization_id'], 'instructor_id' => $input['instructor_id'],
                'starts_at' => $starts->toIso8601String(), 'ends_at' => $ends->toIso8601String(), 'duration_minutes' => $minutes, 'status' => 'planned',
                'version' => 1, 'created_by_user_id' => $membership['user_id'], 'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach ($courses as $course) {
                DB::table('group_training_session_participants')->insert([
                    'id' => (string) Str::uuid7(), 'organization_id' => $membership['organization_id'],
                    'group_training_session_id' => $id, 'course_enrollment_id' => $course->id,
                    'attendance_status' => 'pending', 'credited_minutes' => 0, 'version' => 1, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            $this->scheduleClaims->replaceForGroupTrainingSession(
                $membership['organization_id'],
                $id,
                $input['instructor_id'],
                $studentIds,
                $starts->toIso8601String(),
                $ends->toIso8601String(),
            );

            return $this->show($authSessionId, $id);
        });
    }

    /** @return array<string,mixed> */
    public function show(string $authSessionId, string $id): array
    {
        $membership = $this->tenants->activeMembershipForSession($authSessionId);
        $this->tenants->requireOrganizationPermission($authSessionId, $membership['organization_id'], 'group_training_sessions.view');
        $session = DB::table('group_training_sessions')->where('organization_id', $membership['organization_id'])->where('id', $id)->first();
        if ($session === null) {
            throw new AuthorizationException('Group session not found in current organization.');
        }
        $participants = DB::table('group_training_session_participants as p')
            ->join('course_enrollments as c', function ($join): void {
                $join->on('c.id', '=', 'p.course_enrollment_id')->on('c.organization_id', '=', 'p.organization_id');
            })->join('students as s', function ($join): void {
                $join->on('s.id', '=', 'c.student_id')->on('s.organization_id', '=', 'c.organization_id');
            })->where('p.organization_id', $membership['organization_id'])->where('p.group_training_session_id', $id)
            ->select(['p.id', 'p.course_enrollment_id', 'c.student_id', 's.first_name as student_first_name', 's.last_name as student_last_name', 'p.attendance_status', 'p.credited_minutes', 'p.version'])
            ->orderBy('p.id')->get()->map(static fn ($row): array => (array) $row)->all();
        $history = DB::table('group_training_attendance_events as e')
            ->join('group_training_session_participants as p', 'p.id', '=', 'e.participant_id')
            ->where('e.organization_id', $membership['organization_id'])
            ->where('e.group_training_session_id', $id)
            ->orderBy('e.created_at')->orderBy('e.id')
            ->select(['e.id', 'e.participant_id', 'e.event_type', 'e.previous_status', 'e.new_status',
                'e.previous_minutes', 'e.new_minutes', 'e.reason', 'e.actor_user_id', 'e.created_at'])->get()
            ->map(static fn ($row): array => (array) $row)->all();

        return ['id' => $session->id, 'starts_at' => $session->starts_at, 'ends_at' => $session->ends_at,
            'duration_minutes' => (int) $session->duration_minutes, 'status' => $session->status,
            'version' => (int) $session->version, 'participants' => $participants, 'attendance_history' => $history];
    }

    /** @return array<string,mixed> */
    public function attendance(string $authSessionId, string $sessionId, string $participantId, string $status, string $reason, bool $correction): array
    {
        $membership = $this->tenants->activeMembershipForSession($authSessionId);
        $permission = $correction ? 'group_training_sessions.correct_attendance' : 'group_training_sessions.attendance';
        $this->tenants->requireOrganizationPermission($authSessionId, $membership['organization_id'], $permission);
        $this->tenants->requireOrganizationPermission($authSessionId, $membership['organization_id'], 'group_training_sessions.view');

        return DB::transaction(function () use ($membership, $sessionId, $participantId, $status, $reason, $correction, $authSessionId): array {
            $session = DB::table('group_training_sessions')->where('organization_id', $membership['organization_id'])->where('id', $sessionId)->lockForUpdate()->first();
            $participant = DB::table('group_training_session_participants')->where('organization_id', $membership['organization_id'])
                ->where('group_training_session_id', $sessionId)->where('id', $participantId)->lockForUpdate()->first();
            if ($session === null || $participant === null) {
                throw new AuthorizationException('Participant is outside the current group session.');
            }
            if (! $correction && $session->status !== 'planned') {
                throw ValidationException::withMessages(['status' => ['Completed group sessions require an audited attendance correction.']]);
            }
            if ($correction && $session->status !== 'completed') {
                throw ValidationException::withMessages(['status' => ['Attendance can be corrected only after the group session is completed.']]);
            }
            if ($correction && trim($reason) === '') {
                throw new LogicException('Attendance correction requires a reason.');
            }
            $oldMinutes = (int) $participant->credited_minutes;
            $newMinutes = $status === 'present' && $session->status === 'completed' ? (int) $session->duration_minutes : 0;
            DB::table('group_training_session_participants')->where('id', $participantId)->update([
                'attendance_status' => $status, 'credited_minutes' => $newMinutes, 'version' => DB::raw('version + 1'), 'updated_at' => now(),
            ]);
            DB::table('group_training_attendance_events')->insert([
                'id' => (string) Str::uuid7(), 'organization_id' => $membership['organization_id'],
                'group_training_session_id' => $sessionId, 'participant_id' => $participantId,
                'event_type' => $correction ? 'corrected' : 'marked', 'previous_status' => $participant->attendance_status,
                'new_status' => $status, 'previous_minutes' => $oldMinutes, 'new_minutes' => $newMinutes,
                'reason' => trim($reason) !== '' ? trim($reason) : 'Attendance recorded', 'actor_user_id' => $membership['user_id'], 'created_at' => now(),
            ]);
            if ($session->status === 'completed' && $oldMinutes !== $newMinutes) {
                $credit = DB::table('training_hour_ledger_entries')->where('organization_id', $membership['organization_id'])
                    ->where('group_training_session_id', $sessionId)->where('course_enrollment_id', $participant->course_enrollment_id)
                    ->where('entry_type', 'credit')->first();
                if ($credit === null && $newMinutes > 0) {
                    DB::table('training_hour_ledger_entries')->insert([
                        'id' => (string) Str::uuid7(), 'organization_id' => $membership['organization_id'],
                        'course_enrollment_id' => $participant->course_enrollment_id, 'training_session_id' => null,
                        'group_training_session_id' => $sessionId, 'entry_type' => 'credit', 'training_part' => 'theory',
                        'minutes' => $newMinutes, 'source_entry_id' => null, 'reason' => 'Group theory attendance',
                        'actor_user_id' => $membership['user_id'], 'created_at' => now(),
                    ]);
                } elseif ($credit !== null) {
                    DB::table('training_hour_ledger_entries')->insert([
                        'id' => (string) Str::uuid7(), 'organization_id' => $membership['organization_id'],
                        'course_enrollment_id' => $participant->course_enrollment_id, 'training_session_id' => null,
                        'group_training_session_id' => $sessionId, 'entry_type' => 'correction', 'training_part' => 'theory',
                        'minutes' => $newMinutes - $oldMinutes, 'source_entry_id' => $credit->id, 'reason' => trim($reason) ?: 'Attendance correction',
                        'actor_user_id' => $membership['user_id'], 'created_at' => now(),
                    ]);
                }
            }

            return $this->show($authSessionId, $sessionId);
        });
    }

    /** @return array<string,mixed> */
    public function complete(string $authSessionId, string $id): array
    {
        $membership = $this->tenants->activeMembershipForSession($authSessionId);
        $this->tenants->requireOrganizationPermission($authSessionId, $membership['organization_id'], 'group_training_sessions.attendance');
        $this->tenants->requireOrganizationPermission($authSessionId, $membership['organization_id'], 'group_training_sessions.view');

        return DB::transaction(function () use ($membership, $id, $authSessionId): array {
            $session = DB::table('group_training_sessions')->where('organization_id', $membership['organization_id'])->where('id', $id)->lockForUpdate()->first();
            if ($session === null) {
                throw new AuthorizationException('Group session not found in current organization.');
            }
            if ($session->status === 'completed') {
                $this->scheduleClaims->releaseGroupTrainingSession($membership['organization_id'], $id);

                return $this->show($authSessionId, $id);
            }
            if ($session->status !== 'planned') {
                throw ValidationException::withMessages(['status' => ['Only planned group sessions can be completed.']]);
            }
            if (DB::table('group_training_session_participants')->where('organization_id', $membership['organization_id'])
                ->where('group_training_session_id', $id)->where('attendance_status', 'pending')->exists()) {
                throw ValidationException::withMessages(['attendance' => ['Mark every participant present, absent or excused before completing the group session.']]);
            }
            DB::table('group_training_sessions')->where('id', $id)->update(['status' => 'completed', 'version' => DB::raw('version + 1'), 'updated_at' => now()]);
            $this->scheduleClaims->releaseGroupTrainingSession($membership['organization_id'], $id);
            $participants = DB::table('group_training_session_participants')->where('organization_id', $membership['organization_id'])
                ->where('group_training_session_id', $id)->where('attendance_status', 'present')->lockForUpdate()->get();
            foreach ($participants as $participant) {
                DB::table('group_training_session_participants')->where('id', $participant->id)->update(['credited_minutes' => $session->duration_minutes, 'updated_at' => now()]);
                DB::table('training_hour_ledger_entries')->insertOrIgnore([
                    'id' => (string) Str::uuid7(), 'organization_id' => $membership['organization_id'],
                    'course_enrollment_id' => $participant->course_enrollment_id, 'training_session_id' => null,
                    'group_training_session_id' => $id, 'entry_type' => 'credit', 'training_part' => 'theory',
                    'minutes' => $session->duration_minutes, 'source_entry_id' => null, 'reason' => 'Group theory attendance',
                    'actor_user_id' => $membership['user_id'], 'created_at' => now(),
                ]);
            }

            return $this->show($authSessionId, $id);
        });
    }

    /** @return list<array<string,mixed>> */
    public function debt(string $authSessionId): array
    {
        $membership = $this->tenants->activeMembershipForSession($authSessionId);
        $this->tenants->requireOrganizationPermission($authSessionId, $membership['organization_id'], 'group_training_sessions.view_debt');

        return array_values(DB::table('course_enrollments as c')->where('c.organization_id', $membership['organization_id'])
            ->whereNull('c.completed_at')->whereNull('c.cancelled_at')
            ->select('c.id as course_enrollment_id', 'c.student_id', 'c.declared_theory_minutes')
            ->selectRaw('(SELECT COALESCE(SUM(l.minutes), 0) FROM training_hour_ledger_entries l WHERE l.organization_id = c.organization_id AND l.course_enrollment_id = c.id AND l.training_part = ?) as credited_minutes', ['theory'])
            ->orderBy('c.id')->get()->map(static function ($row): array {
                $required = (int) ($row->declared_theory_minutes ?? 0);
                $credited = (int) $row->credited_minutes;

                return ['course_enrollment_id' => $row->course_enrollment_id, 'student_id' => $row->student_id,
                    'required_minutes' => $required, 'credited_minutes' => $credited, 'outstanding_minutes' => max(0, $required - $credited)];
            })->all());
    }
}
