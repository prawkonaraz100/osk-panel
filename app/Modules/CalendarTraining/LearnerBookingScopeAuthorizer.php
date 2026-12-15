<?php

namespace App\Modules\CalendarTraining;

use App\Modules\ResourcesCore\ResourceDomainException;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class LearnerBookingScopeAuthorizer
{
    private const MAX_PAGE_SIZE = 50;

    /**
     * Resolve a learner's own active course without granting staff membership.
     * Read-only authority: a future booking command must revalidate under its
     * transaction locks, including on idempotent replay.
     *
     * @return array{user_id:string,organization_id:string,student_id:string,course_enrollment_id:string}
     */
    public function requireCourse(string $sessionId, string $frameworkSessionId, string $courseId): array
    {
        $userId = $this->requireLearnerUser($sessionId, $frameworkSessionId);
        if (! Str::isUuid($courseId)) {
            throw ResourceDomainException::notFound();
        }

        $course = $this->eligibleCourses($userId)
            ->where('c.id', $courseId)
            ->first(['c.id as course_enrollment_id', 'c.organization_id', 'c.student_id']);

        if ($course === null) {
            throw ResourceDomainException::notFound();
        }

        // The global environment flag is an emergency kill switch; the durable
        // organization preference is independently default-off.
        $preferences = DB::table('organization_settings')
            ->where('organization_id', (string) $course->organization_id)
            ->value('preferences');
        $organizationSettings = json_decode((string) ($preferences ?? '{}'), true);
        if (config('learner_booking.enabled', true) !== true
            || ! is_array($organizationSettings)
            || (($organizationSettings['learner_booking']['enabled'] ?? false) !== true)) {
            throw ResourceDomainException::notFound();
        }

        return [
            'user_id' => $userId,
            'organization_id' => (string) $course->organization_id,
            'student_id' => (string) $course->student_id,
            'course_enrollment_id' => (string) $course->course_enrollment_id,
        ];
    }

    /**
     * Resolve the exact learning account for an authenticated course.
     * This is advisory identity resolution, not a booking authorization lock.
     *
     * @return array{user_id:string,organization_id:string,student_id:string,course_enrollment_id:string,learner_account_id:string}
     */
    public function requireAuditIdentity(string $sessionId, string $frameworkSessionId, string $courseId): array
    {
        $actor = $this->requireCourse($sessionId, $frameworkSessionId, $courseId);
        $accounts = $this->eligibleCourses($actor['user_id'])
            ->where('c.id', $actor['course_enrollment_id'])
            ->where('c.organization_id', $actor['organization_id'])
            ->where('c.student_id', $actor['student_id'])
            ->distinct()
            ->limit(2)
            ->pluck('a.id');

        if ($accounts->count() !== 1) {
            throw ResourceDomainException::notFound();
        }

        return [...$actor, 'learner_account_id' => (string) $accounts->first()];
    }

    /**
     * Minimal course picker. The cursor is only a sort boundary, never an
     * authorization credential or a tenant selector.
     *
     * @return array{items:list<array{id:string,school_name:string,driving_category_code:string,training_type:string,started_at:string}>,next_cursor:?string}
     */
    public function listCourses(string $sessionId, string $frameworkSessionId, ?string $after = null, int $limit = self::MAX_PAGE_SIZE): array
    {
        $userId = $this->requireLearnerUser($sessionId, $frameworkSessionId);
        if ($limit < 1 || $limit > self::MAX_PAGE_SIZE || ($after !== null && ! Str::isUuid($after))) {
            throw ResourceDomainException::rule('Invalid course page boundary.');
        }

        $query = $this->eligibleCourses($userId)
            ->join('driving_categories as d', 'd.id', '=', 'c.driving_category_id')
            ->select(['c.id', 'c.organization_id', 'o.name as school_name', 'd.code as driving_category_code', 'c.training_type', 'c.started_at'])
            ->distinct();
        if ($after !== null) {
            $query->where('c.id', '>', $after);
        }

        $rows = $query->orderBy('c.id')->limit($limit + 1)->get();
        $items = array_values($rows->take($limit)->map(static function (\stdClass $row): array {
            $timezone = CalendarOrganizationTimezone::forOrganization((string) $row->organization_id);

            return [
                'id' => (string) $row->id,
                'school_name' => (string) $row->school_name,
                'driving_category_code' => (string) $row->driving_category_code,
                'training_type' => (string) $row->training_type,
                'timezone' => $timezone,
                'started_at' => CarbonImmutable::parse((string) $row->started_at)->setTimezone($timezone)->toIso8601String(),
            ];
        })->all());

        return [
            'items' => $items,
            'next_cursor' => $rows->count() > $limit ? $items[$limit - 1]['id'] : null,
        ];
    }

    /**
     * Durable booking history for the selected active course only.
     *
     * @return array{items:list<array{id:string,slot_id:string,course_enrollment_id:string,starts_at:string,ends_at:string,duration_minutes:int,status:string,created_at:string}>,next_cursor:?string}
     */
    public function listBookings(string $sessionId, string $frameworkSessionId, string $courseId, ?string $after = null, int $limit = 50): array
    {
        $actor = $this->requireCourse($sessionId, $frameworkSessionId, $courseId);
        if ($limit < 1 || $limit > self::MAX_PAGE_SIZE || ($after !== null && ! Str::isUuid($after))) {
            throw ResourceDomainException::rule('Invalid booking history page boundary.');
        }

        if (! Schema::hasTable('learner_booking_course_bindings')) {
            // Keep the API response deliberately generic; the structured diagnostic
            // is available only in the isolated local runtime's application log.
            if (app()->environment('local') && getenv('OSK_BROWSER_E2E') === '1') {
                $connection = DB::connection();
                $probe = DB::selectOne(<<<'SQL'
SELECT current_database() AS database_name,
       current_schema() AS schema_name,
       current_setting('search_path') AS search_path,
       inet_server_addr()::text AS server_address,
       inet_server_port() AS server_port,
       (SELECT oid FROM pg_database WHERE datname = current_database()) AS database_oid,
       to_regclass('learner_booking_course_bindings')::text AS visible_table,
       to_regclass('public.learner_booking_course_bindings')::text AS public_table,
       to_regclass('migrations')::text AS migrations_table,
       EXISTS (
           SELECT 1 FROM migrations
           WHERE migration = '2026_12_09_000080_expand_learner_booking_course_bindings'
       ) AS binding_migration_recorded
SQL);
                Log::warning('browser_learner_booking_schema_probe_failed', [
                    'connection' => $connection->getName(),
                    'database' => $connection->getDatabaseName(),
                    'driver' => $connection->getDriverName(),
                    'host' => $connection->getConfig('host'),
                    'port' => $connection->getConfig('port'),
                    'probe' => $probe,
                ]);
            }
            throw new ResourceDomainException('LEARNER_BOOKING_UNAVAILABLE', 503, 'Learner booking schema is not available.');
        }

        $timezone = CalendarOrganizationTimezone::forOrganization($actor['organization_id']);
        $query = $this->eligibleCourses($actor['user_id'])
            ->join('learner_booking_course_bindings as b', function ($join): void {
                $join->on('b.organization_id', '=', 'c.organization_id')
                    ->on('b.course_enrollment_id', '=', 'c.id')
                    ->on('b.student_id', '=', 'c.student_id');
            })
            ->join('availability_slots as sl', function ($join): void {
                $join->on('sl.organization_id', '=', 'b.organization_id')
                    ->on('sl.id', '=', 'b.availability_slot_id');
            })
            ->where('c.id', $actor['course_enrollment_id'])
            ->where('c.organization_id', $actor['organization_id'])
            ->where('c.student_id', $actor['student_id'])
            ->select(['sl.id as slot_id', 'b.course_enrollment_id', 'sl.starts_at', 'sl.ends_at', 'sl.status', 'sl.version', 'b.created_at'])
            ->distinct();

        if ($after !== null) {
            $query->where('sl.id', '>', $after);
        }

        $rows = $query->orderBy('sl.id')->limit($limit + 1)->get();
        $items = array_values($rows->take($limit)->map(static function (\stdClass $row) use ($timezone): array {
            $start = CarbonImmutable::parse((string) $row->starts_at)->setTimezone($timezone);
            $end = CarbonImmutable::parse((string) $row->ends_at)->setTimezone($timezone);

            return [
                'id' => (string) $row->slot_id,
                'slot_id' => (string) $row->slot_id,
                'course_enrollment_id' => (string) $row->course_enrollment_id,
                'starts_at' => $start->toIso8601String(),
                'ends_at' => $end->toIso8601String(),
                'duration_minutes' => intdiv($end->getTimestamp() - $start->getTimestamp(), 60),
                'slot_version' => (int) $row->version,
                'status' => (string) $row->status,
                'created_at' => CarbonImmutable::parse((string) $row->created_at)->setTimezone($timezone)->toIso8601String(),
            ];
        })->all());

        return [
            'items' => $items,
            'next_cursor' => $rows->count() > $limit ? $items[$limit - 1]['id'] : null,
        ];
    }

    /**
     * Upcoming formal practical sessions only. Staff-only availability and
     * unformalized bookings have no course binding and must not be exposed.
     *
     * @return array{items:list<array{id:string,starts_at:string,ends_at:string,duration_minutes:int}>,truncated:bool}
     */
    public function listUpcomingPracticalSessions(string $sessionId, string $frameworkSessionId, string $courseId): array
    {
        $actor = $this->requireCourse($sessionId, $frameworkSessionId, $courseId);
        $timezone = CalendarOrganizationTimezone::forOrganization($actor['organization_id']);
        $from = CarbonImmutable::now('UTC')->setTimezone($timezone);
        $to = $from->addDays(30);

        // Repeat current ownership and lifecycle predicates in the projection,
        // rather than querying training sessions solely by a caller-supplied ID.
        $rows = $this->eligibleCourses($actor['user_id'])
            ->join('training_sessions as t', function ($join): void {
                $join->on('t.course_enrollment_id', '=', 'c.id')
                    ->on('t.organization_id', '=', 'c.organization_id');
            })
            ->where('c.id', $actor['course_enrollment_id'])
            ->where('c.organization_id', $actor['organization_id'])
            ->where('c.student_id', $actor['student_id'])
            ->where('t.session_type', 'practical')
            ->where('t.status', 'planned')
            ->where('t.starts_at', '>=', $from->toIso8601String())
            ->where('t.starts_at', '<', $to->toIso8601String())
            ->select(['t.id', 't.starts_at', 't.ends_at', 't.duration_minutes'])
            ->distinct()
            ->orderBy('t.starts_at')
            ->orderBy('t.id')
            ->limit(101)
            ->get();

        return [
            'items' => array_values($rows->take(100)->map(static function (\stdClass $row) use ($timezone): array {
                return [
                    'id' => (string) $row->id,
                    'starts_at' => CarbonImmutable::parse((string) $row->starts_at)->setTimezone($timezone)->toIso8601String(),
                    'ends_at' => CarbonImmutable::parse((string) $row->ends_at)->setTimezone($timezone)->toIso8601String(),
                    'duration_minutes' => (int) $row->duration_minutes,
                ];
            })->all()),
            'truncated' => $rows->count() > 100,
        ];
    }

    /**
     * Bounded, read-only offers for the selected active course.
     * Publication is neither a reservation nor proof of formal training eligibility.
     * The eventual booking command must repeat the checks under transaction locks.
     *
     * @return array{items:list<array{publication_id:string,slot_id:string,slot_version:int,starts_at:string,ends_at:string,duration_minutes:int}>,truncated:bool,policy:array{mode:string,max_upcoming_bookings:int,minimum_booking_notice_hours:int,cancellation_cutoff_hours:int,reschedule_cutoff_hours:int}}
     */
    public function listPublishedSlots(string $sessionId, string $frameworkSessionId, string $courseId): array
    {
        $actor = $this->requireCourse($sessionId, $frameworkSessionId, $courseId);
        $rows = $this->publishedSlotQuery($sessionId, $frameworkSessionId, $courseId)
            ->distinct()
            ->orderBy('sl.starts_at')
            ->orderBy('p.id')
            ->limit(101)
            ->get();

        return [
            'items' => array_values($rows->take(100)->map(fn (\stdClass $row): array => $this->presentPublishedSlot($row))->all()),
            'truncated' => $rows->count() > 100,
            'policy' => app(LearnerBookingPolicy::class)->forOrganization($actor['organization_id']),
        ];
    }

    /**
     * Exact advisory lookup, independent of list pagination.
     * A write command must repeat this check after acquiring its transaction locks.
     *
     * @return array{publication_id:string,slot_id:string,slot_version:int,starts_at:string,ends_at:string,duration_minutes:int}
     */
    public function requirePublishedSlot(string $sessionId, string $frameworkSessionId, string $courseId, string $publicationId, string $slotId, int $slotVersion): array
    {
        $query = $this->publishedSlotQuery($sessionId, $frameworkSessionId, $courseId);
        if (! Str::isUuid($publicationId) || ! Str::isUuid($slotId) || $slotVersion < 1) {
            throw ResourceDomainException::notFound();
        }

        $row = $query->where('p.id', $publicationId)
            ->where('sl.id', $slotId)
            ->where('sl.version', $slotVersion)
            ->first();
        if ($row === null) {
            throw ResourceDomainException::notFound();
        }

        return $this->presentPublishedSlot($row);
    }

    private function publishedSlotQuery(string $sessionId, string $frameworkSessionId, string $courseId): Builder
    {
        $actor = $this->requireCourse($sessionId, $frameworkSessionId, $courseId);
        if (! Schema::hasTable('learner_slot_publications')) {
            throw new ResourceDomainException('LEARNER_PUBLICATION_UNAVAILABLE', 503, 'Learner publication schema is not available.');
        }

        $timezone = CalendarOrganizationTimezone::forOrganization($actor['organization_id']);
        $from = CarbonImmutable::now('UTC')->setTimezone($timezone);
        $to = $from->addDays(30);

        // A single statement rechecks ownership, durable session, category and
        // live availability before applying the result bound.
        return $this->eligibleCourses($actor['user_id'])
            ->join('learner_slot_publications as p', function ($join): void {
                $join->on('p.organization_id', '=', 'c.organization_id')
                    ->on('p.driving_category_id', '=', 'c.driving_category_id');
            })
            ->join('availability_slots as sl', function ($join): void {
                $join->on('sl.organization_id', '=', 'p.organization_id')
                    ->on('sl.id', '=', 'p.availability_slot_id')
                    ->on('sl.version', '=', 'p.slot_version');
            })
            ->join('driving_categories as d', 'd.id', '=', 'p.driving_category_id')
            ->where('c.id', $actor['course_enrollment_id'])
            ->where('c.organization_id', $actor['organization_id'])
            ->where('c.student_id', $actor['student_id'])
            ->whereExists(function (Builder $query) use ($sessionId, $frameworkSessionId): void {
                $query->selectRaw('1')->from('auth_sessions as auth')
                    ->join('users as u', 'u.id', '=', 'auth.user_id')
                    ->whereColumn('auth.user_id', 'a.user_id')
                    ->where('auth.id', $sessionId)
                    ->where('auth.token_or_framework_session_hash', hash('sha256', $frameworkSessionId))
                    ->where('u.status', 'active')
                    ->whereNull('auth.revoked_at')
                    ->whereNull('auth.organization_membership_id');
            })
            ->whereNotExists(function (Builder $query): void {
                $query->selectRaw('1')->from('organization_memberships as m')
                    ->whereColumn('m.user_id', 'a.user_id')
                    ->where('m.status', 'active');
            })
            ->whereNull('p.withdrawn_at')
            ->where('sl.status', 'available')
            ->whereNull('sl.booked_student_id')
            ->whereNull('sl.booked_at')
            ->whereNull('sl.training_session_id')
            ->where('sl.starts_at', '>', $from->toIso8601String())
            ->where('sl.starts_at', '<', $to->toIso8601String())
            ->whereColumn('sl.ends_at', '>', 'sl.starts_at')
            ->whereRaw("sl.starts_at = date_trunc('minute', sl.starts_at) AND sl.ends_at = date_trunc('minute', sl.ends_at)")
            ->where('d.active', true)
            ->whereRaw('(d.valid_from IS NULL OR d.valid_from <= (sl.starts_at AT TIME ZONE ?)::date)', [$timezone])
            ->whereRaw('(d.valid_to IS NULL OR d.valid_to >= (sl.ends_at AT TIME ZONE ?)::date)', [$timezone])
            ->whereExists(function (Builder $query): void {
                $query->selectRaw('1')->from('staff_profiles as staff')
                    ->join('staff_type_assignments as st', 'st.staff_profile_id', '=', 'staff.id')
                    ->join('staff_category_assignments as sc', 'sc.staff_profile_id', '=', 'staff.id')
                    ->whereColumn('staff.organization_id', 'sl.organization_id')
                    ->whereColumn('staff.id', 'sl.instructor_id')
                    ->whereColumn('sc.driving_category_id', 'p.driving_category_id')
                    ->where('st.staff_type_code', 'Instructor')
                    ->whereNull('staff.archived_at');
            })
            ->where(function (Builder $query): void {
                $query->whereNull('sl.vehicle_id')->orWhereExists(function (Builder $vehicle): void {
                    $vehicle->selectRaw('1')->from('vehicles as v')
                        ->join('vehicle_category_assignments as vc', 'vc.vehicle_id', '=', 'v.id')
                        ->whereColumn('v.organization_id', 'sl.organization_id')
                        ->whereColumn('v.id', 'sl.vehicle_id')
                        ->whereColumn('vc.driving_category_id', 'p.driving_category_id')
                        ->whereNull('v.archived_at');
                });
            })
            ->where(function (Builder $query): void {
                $query->whereNull('sl.location_id')->orWhereExists(function (Builder $location): void {
                    $location->selectRaw('1')->from('locations as l')
                        ->whereColumn('l.organization_id', 'sl.organization_id')
                        ->whereColumn('l.id', 'sl.location_id')
                        ->whereNull('l.archived_at');
                });
            })
            ->whereNotExists(function (Builder $query): void {
                $query->selectRaw('1')->from('calendar_resource_claims as cl')
                    ->whereColumn('cl.organization_id', 'sl.organization_id')
                    ->whereColumn('cl.starts_at', '<', 'sl.ends_at')
                    ->whereColumn('cl.ends_at', '>', 'sl.starts_at')
                    ->where(function (Builder $resources): void {
                        $resources->whereColumn('cl.student_id', 'c.student_id')
                            ->orWhereColumn('cl.instructor_id', 'sl.instructor_id')
                            ->orWhereColumn('cl.vehicle_id', 'sl.vehicle_id')
                            ->orWhereColumn('cl.location_id', 'sl.location_id');
                    });
            })
            ->select(['p.id as publication_id', 'sl.id as slot_id', 'sl.version as slot_version', 'sl.starts_at', 'sl.ends_at', 'c.organization_id']);
    }

    /** @return array{publication_id:string,slot_id:string,slot_version:int,starts_at:string,ends_at:string,duration_minutes:int} */
    private function presentPublishedSlot(\stdClass $row): array
    {
        $timezone = CalendarOrganizationTimezone::forOrganization((string) $row->organization_id);
        $start = CarbonImmutable::parse((string) $row->starts_at)->setTimezone($timezone);
        $end = CarbonImmutable::parse((string) $row->ends_at)->setTimezone($timezone);

        return [
            'publication_id' => (string) $row->publication_id,
            'slot_id' => (string) $row->slot_id,
            'slot_version' => (int) $row->slot_version,
            'starts_at' => $start->toIso8601String(),
            'ends_at' => $end->toIso8601String(),
            'duration_minutes' => intdiv($end->getTimestamp() - $start->getTimestamp(), 60),
        ];
    }

    private function requireLearnerUser(string $sessionId, string $frameworkSessionId): string
    {
        if (! Str::isUuid($sessionId)) {
            throw new AuthenticationException('Authenticated learner session required.');
        }

        $session = DB::table('auth_sessions as s')
            ->join('users as u', 'u.id', '=', 's.user_id')
            ->where('s.id', $sessionId)
            ->whereNull('s.revoked_at')
            ->where('u.status', 'active')
            ->first(['s.user_id', 's.organization_membership_id', 's.token_or_framework_session_hash']);

        if ($session === null || $frameworkSessionId === ''
            || ! hash_equals((string) $session->token_or_framework_session_hash, hash('sha256', $frameworkSessionId))) {
            throw new AuthenticationException('Authenticated learner session required.');
        }

        $userId = (string) $session->user_id;
        if ($session->organization_membership_id !== null
            || DB::table('organization_memberships')->where('user_id', $userId)->where('status', 'active')->exists()) {
            throw new AuthorizationException('Dedicated learner context required.');
        }

        return $userId;
    }

    private function eligibleCourses(string $userId): Builder
    {
        return DB::table('course_enrollments as c')
            ->join('students as s', function ($join): void {
                $join->on('s.id', '=', 'c.student_id')
                    ->on('s.organization_id', '=', 'c.organization_id');
            })
            ->join('organizations as o', 'o.id', '=', 'c.organization_id')
            ->join('organization_settings as os', 'os.organization_id', '=', 'c.organization_id')
            ->whereRaw("COALESCE((os.preferences #>> '{learner_booking,enabled}')::boolean, false) = true")
            ->join('student_learning_accounts as a', function ($join): void {
                $join->on('a.student_id', '=', 's.id')
                    ->on('a.organization_id', '=', 's.organization_id');
            })
            ->join('auth_login_identifiers as i', function ($join): void {
                $join->on('i.id', '=', 'a.auth_login_identifier_id')
                    ->on('i.user_id', '=', 'a.user_id');
            })
            ->where('a.user_id', $userId)
            ->where('a.status', 'active')
            ->where('o.status', 'active')
            ->whereNull('i.revoked_at')
            ->whereNull('s.archived_at')
            ->whereNull('c.completed_at')
            ->whereNull('c.interrupted_at')
            ->whereNull('c.cancelled_at');
    }
}
