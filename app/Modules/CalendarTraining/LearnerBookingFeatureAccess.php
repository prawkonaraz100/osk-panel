<?php

namespace App\Modules\CalendarTraining;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class LearnerBookingFeatureAccess
{
    public function globalEnabled(): bool
    {
        return config('learner_booking.enabled', false) === true;
    }

    public function isEnabledForOrganization(string $organizationId): bool
    {
        if (! $this->globalEnabled() || ! Str::isUuid($organizationId)) {
            return false;
        }

        return DB::table('organization_settings')
            ->where('organization_id', $organizationId)
            ->whereRaw("COALESCE(preferences #>> '{learner_booking,enabled}', 'false') = 'true'")
            ->exists();
    }

    public function hasAuthenticatedSession(?string $sessionId, string $frameworkSessionId): bool
    {
        return $this->authenticatedSession($sessionId, $frameworkSessionId) !== null;
    }

    public function isEnabledForCurrentSession(?string $sessionId, string $frameworkSessionId): bool
    {
        if (! $this->globalEnabled()) {
            return false;
        }

        $session = $this->authenticatedSession($sessionId, $frameworkSessionId);
        if ($session === null) {
            return false;
        }

        if ($session->organization_membership_id !== null) {
            return DB::table('organization_memberships as m')
                ->join('organization_settings as os', 'os.organization_id', '=', 'm.organization_id')
                ->where('m.id', $session->organization_membership_id)
                ->where('m.user_id', $session->user_id)
                ->where('m.status', 'active')
                ->whereRaw("COALESCE(os.preferences #>> '{learner_booking,enabled}', 'false') = 'true'")
                ->exists();
        }

        return DB::table('student_learning_accounts as a')
            ->join('course_enrollments as c', function ($join): void {
                $join->on('c.student_id', '=', 'a.student_id')
                    ->on('c.organization_id', '=', 'a.organization_id');
            })
            ->join('organization_settings as os', 'os.organization_id', '=', 'c.organization_id')
            ->where('a.user_id', $session->user_id)
            ->where('a.status', 'active')
            ->whereNull('c.completed_at')
            ->whereNull('c.interrupted_at')
            ->whereNull('c.cancelled_at')
            ->whereRaw("COALESCE(os.preferences #>> '{learner_booking,enabled}', 'false') = 'true'")
            ->whereNotExists(function (Builder $query) use ($session): void {
                $query->selectRaw('1')->from('organization_memberships as m')
                    ->where('m.user_id', $session->user_id)
                    ->where('m.status', 'active');
            })
            ->exists();
    }

    /** @return object{user_id:string,organization_membership_id:?string}|null */
    private function authenticatedSession(?string $sessionId, string $frameworkSessionId): ?object
    {
        if (! is_string($sessionId) || ! Str::isUuid($sessionId) || $frameworkSessionId === '') {
            return null;
        }

        $session = DB::table('auth_sessions as s')
            ->join('users as u', 'u.id', '=', 's.user_id')
            ->where('s.id', $sessionId)
            ->whereNull('s.revoked_at')
            ->where('u.status', 'active')
            ->where('s.token_or_framework_session_hash', hash('sha256', $frameworkSessionId))
            ->first(['s.user_id', 's.organization_membership_id']);

        return $session === null ? null : (object) [
            'user_id' => (string) $session->user_id,
            'organization_membership_id' => $session->organization_membership_id === null
                ? null : (string) $session->organization_membership_id,
        ];
    }
}
