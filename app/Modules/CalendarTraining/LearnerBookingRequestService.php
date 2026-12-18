<?php

namespace App\Modules\CalendarTraining;

use App\Modules\AuditNotification\AtomicAuditOutbox;
use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\ResourcesCore\ResourceDomainException;
use App\Modules\ResourcesCore\ResourceIdempotency;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * @phpstan-type LearnerBookingRequestRow object{
 *     id: mixed,
 *     organization_id: mixed,
 *     student_id: mixed,
 *     course_enrollment_id: mixed,
 *     availability_slot_id: mixed,
 *     publication_id: mixed,
 *     slot_version: mixed,
 *     status: mixed,
 *     version: mixed,
 *     decision_reason: mixed,
 *     created_at: mixed,
 *     decided_at: mixed,
 *     submitted_by_user_id: mixed,
 *     submitted_by_learner_account_id: mixed
 * }
 * @phpstan-type LearnerBookingSlotRow object{
 *     id: mixed,
 *     organization_id: mixed,
 *     status: mixed,
 *     booked_student_id: mixed,
 *     booked_at: mixed,
 *     training_session_id: mixed,
 *     version: mixed,
 *     instructor_id: mixed,
 *     vehicle_id: mixed,
 *     location_id: mixed,
 *     starts_at: mixed,
 *     ends_at: mixed
 * }
 * @phpstan-type LearnerBookingPublicationRow object{
 *     id: mixed,
 *     organization_id: mixed,
 *     availability_slot_id: mixed,
 *     slot_version: mixed,
 *     withdrawn_at: mixed,
 *     driving_category_id: mixed
 * }
 * @phpstan-type LearnerBookingHistoryRow object{
 *     request_id: mixed,
 *     sequence: mixed,
 *     from_status: mixed,
 *     to_status: mixed,
 *     request_version_before: mixed,
 *     request_version_after: mixed,
 *     actor_kind: mixed,
 *     reason: mixed,
 *     occurred_at: mixed
 * }
 * @phpstan-type LearnerBookingAccountRow object{auth_login_identifier_id: mixed}
 * @phpstan-type LearnerBookingMembership array{organization_id: string, id: string, user_id: string}
 * @phpstan-type LearnerBookingCommandResult array{status: int, resource_type: string, resource_id: string, body: array<string, mixed>}
 */
final class LearnerBookingRequestService
{
    /** @return array<string, mixed> */
    public function submit(
        string $sessionId,
        string $frameworkSessionId,
        string $courseId,
        string $publicationId,
        string $slotId,
        int $slotVersion,
        string $key,
        string $requestId,
    ): array {
        $snapshot = app(LearnerBookingScopeAuthorizer::class)->requireAuditIdentity($sessionId, $frameworkSessionId, $courseId);
        if (! Str::isUuid($publicationId) || ! Str::isUuid($slotId) || $slotVersion < 1 || ! Str::isUuid($key)) {
            throw ResourceDomainException::notFound();
        }

        return DB::transaction(function () use ($sessionId, $frameworkSessionId, $courseId, $publicationId, $slotId, $slotVersion, $key, $requestId, $snapshot): array {
            $this->requireSchema();
            DB::table('organizations')->where('id', $snapshot['organization_id'])->lockForUpdate()->firstOrFail();
            DB::table('students')->where('organization_id', $snapshot['organization_id'])->where('id', $snapshot['student_id'])->lockForUpdate()->firstOrFail();
            DB::table('course_enrollments')->where('organization_id', $snapshot['organization_id'])->where('id', $courseId)->lockForUpdate()->firstOrFail();
            /** @var LearnerBookingAccountRow|null $account */
            $account = DB::table('student_learning_accounts')->where('organization_id', $snapshot['organization_id'])->where('id', $snapshot['learner_account_id'])->lockForUpdate()->first();
            if ($account === null) {
                throw ResourceDomainException::notFound();
            }
            DB::table('users')->where('id', $snapshot['user_id'])->lockForUpdate()->firstOrFail();
            DB::table('auth_sessions')->where('id', $sessionId)->lockForUpdate()->firstOrFail();
            DB::table('auth_login_identifiers')->where('id', $account->auth_login_identifier_id)->lockForUpdate()->firstOrFail();
            DB::table('organization_settings')->where('organization_id', $snapshot['organization_id'])->lockForUpdate()->first();
            if (app(LearnerBookingScopeAuthorizer::class)->requireAuditIdentity($sessionId, $frameworkSessionId, $courseId) !== $snapshot) {
                throw ResourceDomainException::notFound();
            }

            return app(ResourceIdempotency::class)->execute(
                $snapshot['organization_id'],
                'availability.learner_booking_request.submit',
                $key,
                [...$snapshot, 'publication_id' => $publicationId, 'slot_id' => $slotId, 'slot_version' => $slotVersion],
                /** @return LearnerBookingCommandResult */
                function () use ($sessionId, $frameworkSessionId, $courseId, $publicationId, $slotId, $slotVersion, $snapshot, $requestId, $key): array {
                    /** @var LearnerBookingSlotRow|null $slot */
                    $slot = DB::table('availability_slots')->where('organization_id', $snapshot['organization_id'])->where('id', $slotId)->lockForUpdate()->first();
                    /** @var LearnerBookingPublicationRow|null $publication */
                    $publication = DB::table('learner_slot_publications')->where('organization_id', $snapshot['organization_id'])->where('availability_slot_id', $slotId)->where('id', $publicationId)->lockForUpdate()->first();
                    if ($slot === null || $publication === null) {
                        throw ResourceDomainException::notFound();
                    }
                    $policy = app(LearnerBookingPolicy::class)->forOrganization($snapshot['organization_id']);
                    if ($policy['mode'] !== 'office_approval') {
                        throw ResourceDomainException::rule('This school uses instant learner booking instead of office approval requests.');
                    }
                    app(LearnerBookingScopeAuthorizer::class)->requirePublishedSlot($sessionId, $frameworkSessionId, $courseId, $publicationId, $slotId, $slotVersion);
                    if ($slot->status !== 'available' || $slot->booked_student_id !== null || $slot->training_session_id !== null) {
                        throw ResourceDomainException::rule('The published slot is no longer available.');
                    }
                    /** @var LearnerBookingRequestRow|null $existing */
                    $existing = DB::table('learner_booking_requests')->where('organization_id', $snapshot['organization_id'])
                        ->where('student_id', $snapshot['student_id'])->where('availability_slot_id', $slotId)
                        ->where('status', 'pending')->lockForUpdate()->first();
                    if ($existing !== null) {
                        return ['status' => 200, 'resource_type' => 'learner_booking_request', 'resource_id' => (string) $existing->id, 'body' => $this->present($existing)];
                    }
                    $id = (string) Str::uuid7();
                    $now = now();
                    DB::table('learner_booking_requests')->insert([
                        'id' => $id, 'organization_id' => $snapshot['organization_id'], 'student_id' => $snapshot['student_id'],
                        'course_enrollment_id' => $courseId, 'availability_slot_id' => $slotId, 'publication_id' => $publicationId,
                        'slot_version' => $slotVersion, 'status' => 'pending', 'version' => 1, 'idempotency_key' => $key,
                        'submitted_by_user_id' => $snapshot['user_id'], 'submitted_by_learner_account_id' => $snapshot['learner_account_id'],
                        'decided_by_membership_id' => null, 'decision_reason' => null, 'created_at' => $now, 'updated_at' => $now, 'decided_at' => null,
                    ]);
                    DB::table('learner_booking_request_events')->insert([
                        'id' => (string) Str::uuid7(), 'organization_id' => $snapshot['organization_id'], 'request_id' => $id, 'sequence' => 1,
                        'from_status' => null, 'to_status' => 'pending', 'request_version_before' => null, 'request_version_after' => 1,
                        'actor_kind' => 'learner', 'actor_user_id' => $snapshot['user_id'], 'actor_membership_id' => null, 'reason' => null, 'occurred_at' => $now,
                    ]);
                    app(AtomicAuditOutbox::class)->recordLearnerEvent($snapshot['organization_id'], $snapshot['user_id'], $snapshot['learner_account_id'],
                        'availability.learner_booking_request.submitted', 'learner_booking_request', $id, $requestId,
                        ['fields' => [], 'state' => 'absent'], ['fields' => ['status', 'slot_id', 'course_id'], 'state' => 'pending']);
                    /** @var LearnerBookingRequestRow $row */
                    $row = DB::table('learner_booking_requests')->where('id', $id)->firstOrFail();

                    return ['status' => 201, 'resource_type' => 'learner_booking_request', 'resource_id' => $id, 'body' => $this->present($row)];
                },
            )['body'];
        });
    }

    /** @return array{items: list<array<string, mixed>>} */
    public function learnerIndex(
        string $sessionId,
        string $frameworkSessionId,
        string $courseId,
    ): array {
        $actor = app(LearnerBookingScopeAuthorizer::class)->requireCourse($sessionId, $frameworkSessionId, $courseId);
        $this->requireSchema();
        /** @var Collection<int, LearnerBookingRequestRow> $rows */
        $rows = DB::table('learner_booking_requests')->where('organization_id', $actor['organization_id'])
            ->where('student_id', $actor['student_id'])->where('course_enrollment_id', $courseId)
            ->orderByDesc('created_at')->limit(50)->get();

        return ['items' => array_values($rows->map(fn ($row) => $this->present($row))->all())];
    }

    /** @return array<string, mixed> */
    public function withdraw(
        string $sessionId,
        string $frameworkSessionId,
        string $courseId,
        string $requestId,
        int $expectedVersion,
        string $key,
        string $requestTraceId,
    ): array {
        $actor = app(LearnerBookingScopeAuthorizer::class)->requireAuditIdentity($sessionId, $frameworkSessionId, $courseId);
        if (! Str::isUuid($requestId) || $expectedVersion < 1 || ! Str::isUuid($key)) {
            throw ResourceDomainException::notFound();
        }

        return DB::transaction(function () use ($actor, $sessionId, $frameworkSessionId, $courseId, $requestId, $expectedVersion, $key, $requestTraceId): array {
            $this->requireSchema();
            DB::table('organizations')->where('id', $actor['organization_id'])->lockForUpdate()->firstOrFail();
            DB::table('students')->where('organization_id', $actor['organization_id'])
                ->where('id', $actor['student_id'])->lockForUpdate()->firstOrFail();
            DB::table('course_enrollments')->where('organization_id', $actor['organization_id'])
                ->where('id', $courseId)->lockForUpdate()->firstOrFail();
            /** @var LearnerBookingAccountRow|null $account */
            $account = DB::table('student_learning_accounts')->where('organization_id', $actor['organization_id'])
                ->where('id', $actor['learner_account_id'])->lockForUpdate()->first();
            if ($account === null) {
                throw ResourceDomainException::notFound();
            }
            DB::table('users')->where('id', $actor['user_id'])->lockForUpdate()->firstOrFail();
            DB::table('auth_sessions')->where('id', $sessionId)->lockForUpdate()->firstOrFail();
            DB::table('auth_login_identifiers')->where('id', $account->auth_login_identifier_id)->lockForUpdate()->firstOrFail();
            DB::table('organization_settings')->where('organization_id', $actor['organization_id'])->lockForUpdate()->first();
            if (app(LearnerBookingScopeAuthorizer::class)->requireAuditIdentity($sessionId, $frameworkSessionId, $courseId) !== $actor) {
                throw ResourceDomainException::notFound();
            }
            /** @var LearnerBookingRequestRow|null $row */
            $row = DB::table('learner_booking_requests')
                ->where('organization_id', $actor['organization_id'])
                ->where('id', $requestId)
                ->lockForUpdate()
                ->first();
            if ($row === null || $row->student_id !== $actor['student_id'] || $row->course_enrollment_id !== $courseId) {
                throw ResourceDomainException::notFound();
            }

            return app(ResourceIdempotency::class)->execute(
                $actor['organization_id'],
                'availability.learner_booking_request.withdraw',
                $key,
                ['request_id' => $requestId, 'request_version' => $expectedVersion, 'student_id' => $actor['student_id']],
                /** @return LearnerBookingCommandResult */
                function () use ($actor, $row, $requestId, $expectedVersion, $requestTraceId): array {
                    if ((int) $row->version !== $expectedVersion) {
                        throw ResourceDomainException::rule('The request version is stale.');
                    }
                    if ($row->status !== 'pending') {
                        throw ResourceDomainException::rule('Only a pending request can be withdrawn.');
                    }
                    $now = now();
                    DB::table('learner_booking_requests')
                        ->where('organization_id', $actor['organization_id'])
                        ->where('id', $requestId)
                        ->where('version', $expectedVersion)
                        ->update([
                            'status' => 'withdrawn',
                            'version' => $expectedVersion + 1,
                            'updated_at' => $now,
                            'decided_at' => $now,
                        ]);
                    DB::table('learner_booking_request_events')->insert([
                        'id' => (string) Str::uuid7(),
                        'organization_id' => $actor['organization_id'],
                        'request_id' => $row->id,
                        'sequence' => $expectedVersion + 1,
                        'from_status' => 'pending',
                        'to_status' => 'withdrawn',
                        'request_version_before' => $expectedVersion,
                        'request_version_after' => $expectedVersion + 1,
                        'actor_kind' => 'learner',
                        'actor_user_id' => $actor['user_id'],
                        'actor_membership_id' => null,
                        'reason' => null,
                        'occurred_at' => $now,
                    ]);
                    app(AtomicAuditOutbox::class)->recordLearnerEvent(
                        $actor['organization_id'],
                        $actor['user_id'],
                        $actor['learner_account_id'],
                        'availability.learner_booking_request.withdrawn',
                        'learner_booking_request',
                        (string) $row->id,
                        $requestTraceId,
                        ['fields' => ['status'], 'state' => 'pending'],
                        ['fields' => ['status'], 'state' => 'withdrawn'],
                    );
                    /** @var LearnerBookingRequestRow $presentRow */
                    $presentRow = DB::table('learner_booking_requests')->where('id', $row->id)->firstOrFail();
                    $body = $this->present($presentRow);

                    return ['status' => 200, 'resource_type' => 'learner_booking_request', 'resource_id' => (string) $row->id, 'body' => $body];
                },
            )['body'];
        });
    }

    /** @return array{items: list<array<string, mixed>>} */
    public function officeQueue(
        string $sessionId,
        ?string $status = 'pending',
    ): array {
        $membership = app(TenantAuthorizer::class)->activeMembershipForSession($sessionId);
        if (! app(LearnerBookingFeatureAccess::class)->isEnabledForOrganization($membership['organization_id'])) {
            throw ResourceDomainException::notFound();
        }
        app(TenantAuthorizer::class)->requireOrganizationPermission($sessionId, $membership['organization_id'], 'learner_booking_requests.review');
        $this->requireSchema();
        $query = DB::table('learner_booking_requests')->where('organization_id', $membership['organization_id']);
        if ($status !== null) {
            $query->where('status', $status);
        }

        /** @var Collection<int, LearnerBookingRequestRow> $rows */
        $rows = $query->orderBy('created_at')->limit(100)->get();
        $counts = DB::table('learner_booking_requests')
            ->where('organization_id', $membership['organization_id'])
            ->select('status', DB::raw('COUNT(*) as aggregate'))
            ->groupBy('status')
            ->get()
            ->keyBy('status');
        $statusCounts = [];
        foreach (['pending', 'approved', 'rejected', 'withdrawn', 'conflict'] as $state) {
            $statusCounts[$state] = (int) ($counts->get($state)->aggregate ?? 0);
        }
        $requestIds = $rows->pluck('id')->map(static fn ($id): string => (string) $id)->all();
        /** @var Collection<string, Collection<int, LearnerBookingHistoryRow>> $history */
        $history = $requestIds === []
            ? collect()
            : DB::table('learner_booking_request_events')
                ->where('organization_id', $membership['organization_id'])
                ->whereIn('request_id', $requestIds)
                ->orderBy('sequence')
                ->get(['request_id', 'sequence', 'from_status', 'to_status', 'request_version_before', 'request_version_after', 'actor_kind', 'reason', 'occurred_at'])
                ->groupBy('request_id');

        return [
            'items' => array_values($rows->map(fn ($row) => $this->presentForOffice($row, $history->get((string) $row->id, collect())))->all()),
            'counts' => $statusCounts + ['total' => array_sum($statusCounts)],
        ];
    }

    /** @return array<string, mixed> */
    public function approve(
        string $sessionId,
        string $requestId,
        int $expectedVersion,
        string $key,
        string $requestTraceId,
    ): array {
        $membership = app(TenantAuthorizer::class)->activeMembershipForSession($sessionId);
        if (! app(LearnerBookingFeatureAccess::class)->isEnabledForOrganization($membership['organization_id'])) {
            throw ResourceDomainException::notFound();
        }
        app(TenantAuthorizer::class)->requireOrganizationPermission($sessionId, $membership['organization_id'], 'learner_booking_requests.review');
        if (! Str::isUuid($requestId) || $expectedVersion < 1 || ! Str::isUuid($key)) {
            throw ResourceDomainException::notFound();
        }

        return DB::transaction(function () use ($sessionId, $requestId, $expectedVersion, $key, $requestTraceId, $membership): array {
            $this->requireSchema();
            DB::table('organizations')->where('id', $membership['organization_id'])->lockForUpdate()->firstOrFail();
            DB::table('auth_sessions')->where('id', $sessionId)->lockForUpdate()->firstOrFail();
            DB::table('organization_memberships')->where('id', $membership['id'])->lockForUpdate()->firstOrFail();
            DB::table('organization_settings')->where('organization_id', $membership['organization_id'])->lockForUpdate()->first();
            DB::table('membership_permissions')->where('membership_id', $membership['id'])
                ->where('permission_code', 'learner_booking_requests.review')->lockForUpdate()->first();
            DB::table('membership_permission_scopes')->where('membership_id', $membership['id'])
                ->where('permission_code', 'learner_booking_requests.review')->lockForUpdate()->get();
            if (! app(LearnerBookingFeatureAccess::class)->isEnabledForOrganization($membership['organization_id'])) {
                throw ResourceDomainException::notFound();
            }
            app(TenantAuthorizer::class)->requireOrganizationPermission(
                $sessionId,
                $membership['organization_id'],
                'learner_booking_requests.review',
            );
            /** @var LearnerBookingRequestRow|null $request */
            $request = DB::table('learner_booking_requests')
                ->where('organization_id', $membership['organization_id'])
                ->where('id', $requestId)
                ->lockForUpdate()
                ->first();
            if ($request === null) {
                throw ResourceDomainException::notFound();
            }

            return app(ResourceIdempotency::class)->execute(
                $membership['organization_id'],
                'availability.learner_booking_request.approve',
                $key,
                ['request_id' => $requestId, 'request_version' => $expectedVersion, 'membership_id' => $membership['id']],
                /** @return LearnerBookingCommandResult */
                function () use ($request, $expectedVersion, $requestTraceId, $membership): array {
                    if ((int) $request->version !== $expectedVersion) {
                        throw ResourceDomainException::rule('The request version is stale.');
                    }
                    if ($request->status !== 'pending') {
                        throw ResourceDomainException::rule('Only a pending request can be approved.');
                    }
                    /** @var LearnerBookingSlotRow|null $slot */
                    $slot = DB::table('availability_slots')
                        ->where('organization_id', $membership['organization_id'])
                        ->where('id', $request->availability_slot_id)
                        ->lockForUpdate()
                        ->first();
                    /** @var LearnerBookingPublicationRow|null $publication */
                    $publication = DB::table('learner_slot_publications')
                        ->where('organization_id', $membership['organization_id'])
                        ->where('availability_slot_id', $request->availability_slot_id)
                        ->where('id', $request->publication_id)
                        ->lockForUpdate()
                        ->first();

                    $instructorId = $slot?->instructor_id === null ? null : (string) $slot->instructor_id;
                    $vehicleId = $slot?->vehicle_id === null ? null : (string) $slot->vehicle_id;
                    $locationId = $slot?->location_id === null ? null : (string) $slot->location_id;
                    app(ScheduleClaimService::class)->lockAvailabilityBookingResources(
                        $membership['organization_id'],
                        (string) $request->student_id,
                        $instructorId,
                        $vehicleId,
                        $locationId,
                    );
                    DB::table('students')->where('organization_id', $membership['organization_id'])
                        ->where('id', $request->student_id)->lockForUpdate()->first();
                    DB::table('course_enrollments')->where('organization_id', $membership['organization_id'])
                        ->where('id', $request->course_enrollment_id)->lockForUpdate()->first();
                    /** @var LearnerBookingAccountRow|null $account */
                    $account = DB::table('student_learning_accounts')->where('organization_id', $membership['organization_id'])
                        ->where('id', $request->submitted_by_learner_account_id)->lockForUpdate()->first();
                    if ($account !== null) {
                        DB::table('users')->where('id', $request->submitted_by_user_id)->lockForUpdate()->first();
                        DB::table('auth_login_identifiers')->where('id', $account->auth_login_identifier_id)->lockForUpdate()->first();
                    }

                    $eligible = $slot !== null
                        && $publication !== null
                        && $slot->status === 'available'
                        && now()->lt($slot->starts_at)
                        && $slot->booked_student_id === null
                        && $slot->booked_at === null
                        && $slot->training_session_id === null
                        && (int) $slot->version === (int) $request->slot_version
                        && (int) $publication->slot_version === (int) $request->slot_version
                        && $publication->withdrawn_at === null
                        && $this->requestCourseEligible($request)
                        && $this->requestResourcesEligible($request, $slot)
                        && ! $this->requestHasClaimConflict($request, $slot);

                    if (! $eligible) {
                        return $this->transitionRequest(
                            $request,
                            'conflict',
                            $membership,
                            'Publication, course eligibility or a required resource changed before approval.',
                            $expectedVersion,
                            $requestTraceId,
                        );
                    }

                    $now = now();
                    DB::table('availability_slots')
                        ->where('organization_id', $membership['organization_id'])
                        ->where('id', $slot->id)
                        ->update([
                            'status' => 'booked',
                            'booked_student_id' => $request->student_id,
                            'booked_at' => $now,
                            'version' => $request->slot_version + 1,
                            'updated_at' => $now,
                        ]);
                    app(ScheduleClaimService::class)->replaceForAvailabilityBooking(
                        $membership['organization_id'],
                        (string) $slot->id,
                        (string) $request->student_id,
                        $instructorId,
                        $vehicleId,
                        $locationId,
                        (string) $slot->starts_at,
                        (string) $slot->ends_at,
                    );
                    DB::table('learner_booking_course_bindings')->insert([
                        'organization_id' => $membership['organization_id'],
                        'availability_slot_id' => $slot->id,
                        'student_id' => $request->student_id,
                        'course_enrollment_id' => $request->course_enrollment_id,
                        'publication_id' => $request->publication_id,
                        'created_at' => $now,
                    ]);
                    DB::table('availability_slot_lifecycle_events')->insert([
                        'id' => (string) Str::uuid7(),
                        'organization_id' => $membership['organization_id'],
                        'availability_slot_id' => $slot->id,
                        'event_type' => 'booked',
                        'from_status' => 'available',
                        'to_status' => 'booked',
                        'slot_version_before' => (int) $request->slot_version,
                        'slot_version_after' => (int) $request->slot_version + 1,
                        'actor_user_id' => $membership['user_id'],
                        'booking_student_id_snapshot' => $request->student_id,
                        'reason' => null,
                        'changed_fields_redacted' => json_encode(['status', 'booked_student_id', 'booked_at'], JSON_THROW_ON_ERROR),
                        'occurred_at' => $now,
                    ]);

                    return $this->transitionRequest($request, 'approved', $membership, null, $expectedVersion, $requestTraceId);
                },
            )['body'];
        });
    }

    /** @param  LearnerBookingRequestRow  $request */
    private function requestCourseEligible(
        object $request,
    ): bool {
        return DB::table('course_enrollments as c')
            ->join('students as s', function ($join): void {
                $join->on('s.id', '=', 'c.student_id')->on('s.organization_id', '=', 'c.organization_id');
            })
            ->join('organizations as o', 'o.id', '=', 'c.organization_id')
            ->join('student_learning_accounts as a', function ($join): void {
                $join->on('a.student_id', '=', 's.id')->on('a.organization_id', '=', 's.organization_id');
            })
            ->join('auth_login_identifiers as i', function ($join): void {
                $join->on('i.id', '=', 'a.auth_login_identifier_id')->on('i.user_id', '=', 'a.user_id');
            })
            ->join('users as u', 'u.id', '=', 'a.user_id')
            ->where('u.status', 'active')
            ->where('c.organization_id', $request->organization_id)
            ->where('c.id', $request->course_enrollment_id)
            ->where('c.student_id', $request->student_id)
            ->where('a.user_id', $request->submitted_by_user_id)
            ->where('a.id', $request->submitted_by_learner_account_id)
            ->where('a.status', 'active')
            ->where('o.status', 'active')
            ->whereNull('s.archived_at')
            ->whereNull('c.completed_at')
            ->whereNull('c.interrupted_at')
            ->whereNull('c.cancelled_at')
            ->whereNull('i.revoked_at')
            ->exists();
    }

    /**
     * @param  LearnerBookingRequestRow  $request
     * @param  LearnerBookingSlotRow  $slot
     */
    private function requestResourcesEligible(
        object $request,
        object $slot,
    ): bool {
        /** @var LearnerBookingPublicationRow|null $publication */
        $publication = DB::table('learner_slot_publications')
            ->where('organization_id', $request->organization_id)
            ->where('availability_slot_id', $slot->id)
            ->where('id', $request->publication_id)
            ->first();
        if ($publication === null) {
            return false;
        }

        $instructor = DB::table('staff_profiles as staff')
            ->join('staff_type_assignments as st', 'st.staff_profile_id', '=', 'staff.id')
            ->join('staff_types as stype', 'stype.code', '=', 'st.staff_type_code')
            ->join('staff_category_assignments as sc', 'sc.staff_profile_id', '=', 'staff.id')
            ->where('staff.organization_id', $request->organization_id)
            ->where('staff.id', $slot->instructor_id)
            ->where('st.staff_type_code', 'Instructor')
            ->where('stype.active', true)
            ->where('sc.driving_category_id', $publication->driving_category_id)
            ->whereNull('staff.archived_at')
            ->lockForUpdate()
            ->first() !== null;
        if (! $instructor) {
            return false;
        }

        $courseCategory = DB::table('course_enrollments')->where('organization_id', $request->organization_id)->where('id', $request->course_enrollment_id)->value('driving_category_id');
        if ((string) $courseCategory !== (string) $publication->driving_category_id) {
            return false;
        }
        $category = DB::table('driving_categories')
            ->where('id', $publication->driving_category_id)
            ->where('active', true)
            ->where(function ($query) use ($slot): void {
                $query->whereNull('valid_from')->orWhere('valid_from', '<=', substr((string) $slot->starts_at, 0, 10));
            })
            ->where(function ($query) use ($slot): void {
                $query->whereNull('valid_to')->orWhere('valid_to', '>=', substr((string) $slot->ends_at, 0, 10));
            })
            ->lockForUpdate()
            ->first() !== null;
        if (! $category) {
            return false;
        }

        if ($slot->vehicle_id !== null && DB::table('vehicles as v')
            ->join('vehicle_category_assignments as vc', 'vc.vehicle_id', '=', 'v.id')
            ->where('v.organization_id', $request->organization_id)
            ->where('v.id', $slot->vehicle_id)
            ->where('vc.driving_category_id', $publication->driving_category_id)
            ->whereNull('v.archived_at')
            ->lockForUpdate()
            ->first() === null) {
            return false;
        }

        return $slot->location_id === null || DB::table('locations')
            ->where('organization_id', $request->organization_id)
            ->where('id', $slot->location_id)
            ->whereNull('archived_at')
            ->lockForUpdate()
            ->first() !== null;
    }

    /**
     * @param  LearnerBookingRequestRow  $request
     * @param  LearnerBookingSlotRow  $slot
     */
    private function requestHasClaimConflict(
        object $request,
        object $slot,
    ): bool {
        return DB::table('calendar_resource_claims as cl')
            ->where('cl.organization_id', $request->organization_id)
            ->where('cl.starts_at', '<', $slot->ends_at)
            ->where('cl.ends_at', '>', $slot->starts_at)
            ->where(function ($query) use ($request, $slot): void {
                $query->where('cl.student_id', $request->student_id);
                if ($slot->instructor_id !== null) {
                    $query->orWhere('cl.instructor_id', $slot->instructor_id);
                }
                if ($slot->vehicle_id !== null) {
                    $query->orWhere('cl.vehicle_id', $slot->vehicle_id);
                }
                if ($slot->location_id !== null) {
                    $query->orWhere('cl.location_id', $slot->location_id);
                }
            })
            ->exists();
    }

    /**
     * @param  LearnerBookingRequestRow  $request
     * @param  LearnerBookingMembership  $membership
     * @return LearnerBookingCommandResult
     */
    private function transitionRequest(
        object $request,
        string $status,
        array $membership,
        ?string $reason,
        int $expectedVersion,
        string $requestTraceId,
    ): array {
        $now = now();
        DB::table('learner_booking_requests')
            ->where('organization_id', $membership['organization_id'])
            ->where('id', $request->id)
            ->where('version', $expectedVersion)
            ->update([
                'status' => $status,
                'version' => $expectedVersion + 1,
                'updated_at' => $now,
                'decided_at' => $now,
                'decided_by_membership_id' => $membership['id'],
                'decision_reason' => $reason,
            ]);
        DB::table('learner_booking_request_events')->insert([
            'id' => (string) Str::uuid7(),
            'organization_id' => $membership['organization_id'],
            'request_id' => $request->id,
            'sequence' => $expectedVersion + 1,
            'from_status' => 'pending',
            'to_status' => $status,
            'request_version_before' => $expectedVersion,
            'request_version_after' => $expectedVersion + 1,
            'actor_kind' => 'organization_membership',
            'actor_user_id' => $membership['user_id'],
            'actor_membership_id' => $membership['id'],
            'reason' => $reason,
            'occurred_at' => $now,
        ]);
        app(AtomicAuditOutbox::class)->recordOrganizationEvent(
            $membership['organization_id'],
            $membership['id'],
            $membership['user_id'],
            'availability.learner_booking_request.'.$status,
            'learner_booking_request',
            (string) $request->id,
            $requestTraceId,
            ['fields' => ['status'], 'state' => 'pending'],
            ['fields' => ['status', 'version'], 'state' => $status],
        );
        /** @var LearnerBookingRequestRow $presentRow */
        $presentRow = DB::table('learner_booking_requests')->where('id', $request->id)->firstOrFail();
        $body = $this->present($presentRow);

        return ['status' => 200, 'resource_type' => 'learner_booking_request', 'resource_id' => (string) $request->id, 'body' => $body];
    }

    /** @return array<string, mixed> */
    public function reject(
        string $sessionId,
        string $requestId,
        int $expectedVersion,
        string $reason,
        string $key,
        string $requestTraceId,
    ): array {
        $membership = app(TenantAuthorizer::class)->activeMembershipForSession($sessionId);
        if (! app(LearnerBookingFeatureAccess::class)->isEnabledForOrganization($membership['organization_id'])) {
            throw ResourceDomainException::notFound();
        }
        app(TenantAuthorizer::class)->requireOrganizationPermission(
            $sessionId,
            $membership['organization_id'],
            'learner_booking_requests.review',
        );
        if (! Str::isUuid($requestId) || $expectedVersion < 1 || ! Str::isUuid($key)) {
            throw ResourceDomainException::notFound();
        }

        return DB::transaction(function () use ($sessionId, $requestId, $expectedVersion, $reason, $key, $requestTraceId, $membership): array {
            DB::table('organizations')->where('id', $membership['organization_id'])->lockForUpdate()->firstOrFail();
            DB::table('auth_sessions')->where('id', $sessionId)->lockForUpdate()->firstOrFail();
            DB::table('organization_memberships')->where('id', $membership['id'])->lockForUpdate()->firstOrFail();
            DB::table('organization_settings')->where('organization_id', $membership['organization_id'])->lockForUpdate()->first();
            DB::table('membership_permissions')->where('membership_id', $membership['id'])
                ->where('permission_code', 'learner_booking_requests.review')->lockForUpdate()->first();
            DB::table('membership_permission_scopes')->where('membership_id', $membership['id'])
                ->where('permission_code', 'learner_booking_requests.review')->lockForUpdate()->get();
            if (! app(LearnerBookingFeatureAccess::class)->isEnabledForOrganization($membership['organization_id'])) {
                throw ResourceDomainException::notFound();
            }
            app(TenantAuthorizer::class)->requireOrganizationPermission(
                $sessionId,
                $membership['organization_id'],
                'learner_booking_requests.review',
            );
            /** @var LearnerBookingRequestRow|null $row */
            $row = DB::table('learner_booking_requests')
                ->where('organization_id', $membership['organization_id'])
                ->where('id', $requestId)
                ->lockForUpdate()
                ->first();
            if ($row === null) {
                throw ResourceDomainException::notFound();
            }

            return app(ResourceIdempotency::class)->execute(
                $membership['organization_id'],
                'availability.learner_booking_request.reject',
                $key,
                ['request_id' => $requestId, 'request_version' => $expectedVersion, 'reason' => $reason, 'membership_id' => $membership['id']],
                /** @return LearnerBookingCommandResult */
                function () use ($row, $requestId, $expectedVersion, $reason, $requestTraceId, $membership): array {
                    if ((int) $row->version !== $expectedVersion) {
                        throw ResourceDomainException::rule('The request version is stale.');
                    }
                    if ($row->status !== 'pending') {
                        throw ResourceDomainException::rule('Only a pending request can be rejected.');
                    }
                    $now = now();
                    DB::table('learner_booking_requests')
                        ->where('organization_id', $membership['organization_id'])
                        ->where('id', $row->id)
                        ->where('version', $expectedVersion)
                        ->update([
                            'status' => 'rejected',
                            'version' => $expectedVersion + 1,
                            'updated_at' => $now,
                            'decided_at' => $now,
                            'decided_by_membership_id' => $membership['id'],
                            'decision_reason' => $reason,
                        ]);
                    DB::table('learner_booking_request_events')->insert([
                        'id' => (string) Str::uuid7(),
                        'organization_id' => $membership['organization_id'],
                        'request_id' => $requestId,
                        'sequence' => $expectedVersion + 1,
                        'from_status' => 'pending',
                        'to_status' => 'rejected',
                        'request_version_before' => $expectedVersion,
                        'request_version_after' => $expectedVersion + 1,
                        'actor_kind' => 'organization_membership',
                        'actor_user_id' => $membership['user_id'],
                        'actor_membership_id' => $membership['id'],
                        'reason' => $reason,
                        'occurred_at' => $now,
                    ]);
                    app(AtomicAuditOutbox::class)->recordOrganizationEvent(
                        $membership['organization_id'],
                        $membership['id'],
                        $membership['user_id'],
                        'availability.learner_booking_request.rejected',
                        'learner_booking_request',
                        $requestId,
                        $requestTraceId,
                        ['fields' => ['status'], 'state' => 'pending'],
                        ['fields' => ['status', 'decision_reason'], 'state' => 'rejected'],
                    );
                    /** @var LearnerBookingRequestRow $presentRow */
                    $presentRow = DB::table('learner_booking_requests')->where('id', $requestId)->firstOrFail();
                    $body = $this->present($presentRow);

                    return ['status' => 200, 'resource_type' => 'learner_booking_request', 'resource_id' => $requestId, 'body' => $body];
                },
            )['body'];
        });
    }

    private function requireSchema(): void
    {
        if (! Schema::hasTable('learner_booking_requests') || ! Schema::hasTable('learner_booking_request_events')) {
            throw new ResourceDomainException('LEARNER_BOOKING_REQUESTS_UNAVAILABLE', 503, 'Learner booking request schema is not available.');
        }
    }

    /**
     * Office-only projection of append-only transitions. Actor identifiers and
     * learner personal data are deliberately excluded from this history.
     *
     * @param  LearnerBookingRequestRow  $row
     * @param  Collection<int, LearnerBookingHistoryRow>  $history
     * @return array<string, mixed>
     */
    private function presentForOffice(object $row, Collection $history): array
    {
        return [
            ...$this->present($row),
            'history' => array_values($history->map(static fn (object $event): array => [
                'sequence' => (int) $event->sequence,
                'from_status' => $event->from_status === null ? null : (string) $event->from_status,
                'to_status' => (string) $event->to_status,
                'version_before' => $event->request_version_before === null ? null : (int) $event->request_version_before,
                'version_after' => (int) $event->request_version_after,
                'actor_kind' => (string) $event->actor_kind,
                'reason' => $event->reason === null ? null : (string) $event->reason,
                'occurred_at' => (string) $event->occurred_at,
            ])->all()),
        ];
    }

    /**
     * @param  LearnerBookingRequestRow  $row
     * @return array<string, mixed>
     */
    private function present(object $row): array
    {
        /** @var object{starts_at: mixed, ends_at: mixed}|null $slot */
        $slot = DB::table('availability_slots')
            ->where('organization_id', $row->organization_id)
            ->where('id', $row->availability_slot_id)
            ->first(['starts_at', 'ends_at']);

        return [
            'id' => (string) $row->id,
            'course_enrollment_id' => (string) $row->course_enrollment_id,
            'slot_id' => (string) $row->availability_slot_id,
            'publication_id' => (string) $row->publication_id,
            'slot_version' => (int) $row->slot_version,
            'status' => (string) $row->status,
            'version' => (int) $row->version,
            'decision_reason' => $row->decision_reason,
            'starts_at' => $slot === null ? null : (string) $slot->starts_at,
            'ends_at' => $slot === null ? null : (string) $slot->ends_at,
            'created_at' => (string) $row->created_at,
            'decided_at' => $row->decided_at === null ? null : (string) $row->decided_at,
        ];
    }
}
