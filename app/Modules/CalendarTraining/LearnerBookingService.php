<?php

namespace App\Modules\CalendarTraining;

use App\Modules\AuditNotification\AtomicAuditOutbox;
use App\Modules\ResourcesCore\ResourceDomainException;
use App\Modules\ResourcesCore\ResourceIdempotency;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class LearnerBookingService
{
    public function __construct(
        private readonly LearnerBookingScopeAuthorizer $scope,
        private readonly ScheduleClaimService $claims,
        private readonly ResourceIdempotency $idempotency,
        private readonly AtomicAuditOutbox $audit,
    ) {}

    /** @return array<string,mixed> */
    public function book(
        string $sessionId,
        string $frameworkSessionId,
        string $courseId,
        string $publicationId,
        string $slotId,
        int $slotVersion,
        string $idempotencyKey,
        string $requestId,
    ): array {
        $snapshot = $this->scope->requireAuditIdentity($sessionId, $frameworkSessionId, $courseId);
        if (! Str::isUuid($publicationId) || ! Str::isUuid($slotId) || $slotVersion < 1) {
            throw ResourceDomainException::notFound();
        }
        if (! Str::isUuid($idempotencyKey)) {
            throw ResourceDomainException::rule('A UUID idempotency key is required.');
        }

        return DB::transaction(function () use ($sessionId, $frameworkSessionId, $courseId, $publicationId, $slotId, $slotVersion, $idempotencyKey, $requestId, $snapshot): array {
            if (! Schema::hasTable('learner_slot_publications')
                || ! Schema::hasTable('learner_booking_course_bindings')
                || ! Schema::hasColumn('audit_logs', 'actor_learner_account_id')) {
                throw new ResourceDomainException('LEARNER_BOOKING_UNAVAILABLE', 503, 'Learner booking schema is not available.');
            }

            $organizationId = $snapshot['organization_id'];
            DB::table('organizations')->where('id', $organizationId)->lockForUpdate()->firstOrFail();
            DB::table('students')->where('organization_id', $organizationId)->where('id', $snapshot['student_id'])->lockForUpdate()->firstOrFail();
            DB::table('course_enrollments')->where('organization_id', $organizationId)->where('id', $courseId)->lockForUpdate()->firstOrFail();
            $account = DB::table('student_learning_accounts')->where('organization_id', $organizationId)->where('id', $snapshot['learner_account_id'])->lockForUpdate()->first();
            if ($account === null) {
                throw ResourceDomainException::notFound();
            }
            // Match student/account-before-user ordering in credential reset.
            DB::table('users')->where('id', $snapshot['user_id'])->lockForUpdate()->firstOrFail();
            DB::table('auth_sessions')->where('id', $sessionId)->lockForUpdate()->firstOrFail();
            DB::table('auth_login_identifiers')->where('id', $account->auth_login_identifier_id)->lockForUpdate()->firstOrFail();

            $actor = $this->scope->requireAuditIdentity($sessionId, $frameworkSessionId, $courseId);
            if ($actor !== $snapshot) {
                throw ResourceDomainException::notFound();
            }

            $result = $this->idempotency->execute(
                $organizationId,
                'availability.learner_booking.book',
                $idempotencyKey,
                [...$actor, 'publication_id' => $publicationId, 'slot_id' => $slotId, 'slot_version' => $slotVersion],
                function () use ($actor, $sessionId, $frameworkSessionId, $courseId, $publicationId, $slotId, $slotVersion, $requestId): array {
                    $slot = DB::table('availability_slots')->where('organization_id', $actor['organization_id'])->where('id', $slotId)->lockForUpdate()->first();
                    if ($slot === null) {
                        throw ResourceDomainException::notFound();
                    }
                    $publication = DB::table('learner_slot_publications')->where('organization_id', $actor['organization_id'])->where('availability_slot_id', $slotId)->where('id', $publicationId)->lockForUpdate()->first();
                    if ($publication === null) {
                        throw ResourceDomainException::notFound();
                    }

                    $instructorId = $slot->instructor_id === null ? null : (string) $slot->instructor_id;
                    $vehicleId = $slot->vehicle_id === null ? null : (string) $slot->vehicle_id;
                    $locationId = $slot->location_id === null ? null : (string) $slot->location_id;
                    $this->claims->lockAvailabilityBookingResources($actor['organization_id'], $actor['student_id'], $instructorId, $vehicleId, $locationId);
                    $offer = $this->scope->requirePublishedSlot($sessionId, $frameworkSessionId, $courseId, $publicationId, $slotId, $slotVersion);

                    $now = now();
                    DB::table('availability_slots')->where('organization_id', $actor['organization_id'])->where('id', $slotId)->update([
                        'status' => 'booked',
                        'booked_student_id' => $actor['student_id'],
                        'booked_at' => $now,
                        'version' => $slotVersion + 1,
                        'updated_at' => $now,
                    ]);
                    $this->claims->replaceForAvailabilityBooking(
                        $actor['organization_id'], $slotId, $actor['student_id'], $instructorId, $vehicleId, $locationId,
                        (string) $slot->starts_at, (string) $slot->ends_at,
                    );
                    DB::table('learner_booking_course_bindings')->insert([
                        'organization_id' => $actor['organization_id'],
                        'availability_slot_id' => $slotId,
                        'student_id' => $actor['student_id'],
                        'course_enrollment_id' => $courseId,
                        'publication_id' => $publicationId,
                        'created_at' => $now,
                    ]);
                    DB::table('availability_slot_lifecycle_events')->insert([
                        'id' => (string) Str::uuid7(),
                        'organization_id' => $actor['organization_id'],
                        'availability_slot_id' => $slotId,
                        'event_type' => 'booked',
                        'from_status' => 'available',
                        'to_status' => 'booked',
                        'slot_version_before' => $slotVersion,
                        'slot_version_after' => $slotVersion + 1,
                        'actor_user_id' => $actor['user_id'],
                        'booking_student_id_snapshot' => $actor['student_id'],
                        'reason' => null,
                        'changed_fields_redacted' => json_encode(['status', 'booked_student_id', 'booked_at'], JSON_THROW_ON_ERROR),
                        'occurred_at' => $now,
                    ]);
                    $this->audit->recordLearnerEvent(
                        $actor['organization_id'], $actor['user_id'], $actor['learner_account_id'],
                        'availability.slot.booked', 'availability_slot', $slotId, $requestId,
                        ['fields' => ['status'], 'state' => 'available'],
                        ['fields' => ['status', 'booked_student_id', 'booked_at'], 'state' => 'booked'],
                    );

                    return [
                        'status' => 201,
                        'resource_type' => 'availability_slot',
                        'resource_id' => $slotId,
                        'body' => [...$offer, 'slot_version' => $slotVersion + 1, 'course_enrollment_id' => $courseId, 'status' => 'booked'],
                    ];
                },
            );
            $body = $result['body'];
            ksort($body, SORT_STRING);

            return $body;
        });
    }

    /** @return array<string,mixed> */
    public function cancel(
        string $sessionId,
        string $frameworkSessionId,
        string $courseId,
        string $slotId,
        int $slotVersion,
        string $idempotencyKey,
        string $requestId,
    ): array {
        $snapshot = $this->scope->requireAuditIdentity($sessionId, $frameworkSessionId, $courseId);
        if (! Str::isUuid($slotId) || $slotVersion < 1 || ! Str::isUuid($idempotencyKey)) {
            throw ResourceDomainException::notFound();
        }

        return DB::transaction(function () use ($sessionId, $frameworkSessionId, $courseId, $slotId, $slotVersion, $idempotencyKey, $requestId, $snapshot): array {
            $organizationId = $snapshot['organization_id'];
            DB::table('organizations')->where('id', $organizationId)->lockForUpdate()->firstOrFail();
            DB::table('students')->where('organization_id', $organizationId)->where('id', $snapshot['student_id'])->lockForUpdate()->firstOrFail();
            DB::table('course_enrollments')->where('organization_id', $organizationId)->where('id', $courseId)->lockForUpdate()->firstOrFail();
            $account = DB::table('student_learning_accounts')->where('organization_id', $organizationId)->where('id', $snapshot['learner_account_id'])->lockForUpdate()->first();
            if ($account === null) {
                throw ResourceDomainException::notFound();
            }
            DB::table('users')->where('id', $snapshot['user_id'])->lockForUpdate()->firstOrFail();
            DB::table('auth_sessions')->where('id', $sessionId)->lockForUpdate()->firstOrFail();
            DB::table('auth_login_identifiers')->where('id', $account->auth_login_identifier_id)->lockForUpdate()->firstOrFail();

            $actor = $this->scope->requireAuditIdentity($sessionId, $frameworkSessionId, $courseId);
            if ($actor !== $snapshot) {
                throw ResourceDomainException::notFound();
            }

            return $this->idempotency->execute(
                $organizationId,
                'availability.learner_booking.cancel',
                $idempotencyKey,
                [...$actor, 'course_id' => $courseId, 'slot_id' => $slotId, 'slot_version' => $slotVersion],
                function () use ($actor, $courseId, $slotId, $slotVersion, $requestId): array {
                    $slot = DB::table('availability_slots')->where('organization_id', $actor['organization_id'])
                        ->where('id', $slotId)->lockForUpdate()->first();
                    $binding = DB::table('learner_booking_course_bindings')
                        ->where('organization_id', $actor['organization_id'])
                        ->where('availability_slot_id', $slotId)
                        ->where('student_id', $actor['student_id'])
                        ->where('course_enrollment_id', $courseId)->first();

                    if ($slot === null || $binding === null) {
                        throw ResourceDomainException::notFound();
                    }
                    if ((int) $slot->version !== $slotVersion) {
                        throw ResourceDomainException::conflict('Availability slot changed since it was loaded.');
                    }
                    if ((string) $slot->status !== 'booked'
                        || (string) $slot->booked_student_id !== $actor['student_id']
                        || $slot->training_session_id !== null) {
                        throw ResourceDomainException::conflict('This booking can no longer be cancelled online.');
                    }
                    if (CarbonImmutable::parse((string) $slot->starts_at)->lessThanOrEqualTo(CarbonImmutable::now())) {
                        throw ResourceDomainException::conflict('A booking that has already started cannot be cancelled online.');
                    }

                    $this->claims->releaseAvailabilityBooking($actor['organization_id'], $slotId);
                    $now = now();
                    $nextVersion = $slotVersion + 1;
                    DB::table('availability_slots')->where('organization_id', $actor['organization_id'])->where('id', $slotId)->update([
                        'status' => 'cancelled',
                        'booked_student_id' => null,
                        'booked_at' => null,
                        'version' => $nextVersion,
                        'updated_at' => $now,
                    ]);
                    DB::table('availability_slot_lifecycle_events')->insert([
                        'id' => (string) Str::uuid7(),
                        'organization_id' => $actor['organization_id'],
                        'availability_slot_id' => $slotId,
                        'event_type' => 'cancelled',
                        'from_status' => 'booked',
                        'to_status' => 'cancelled',
                        'slot_version_before' => $slotVersion,
                        'slot_version_after' => $nextVersion,
                        'actor_user_id' => $actor['user_id'],
                        'booking_student_id_snapshot' => $actor['student_id'],
                        'reason' => 'Cancelled by learner',
                        'changed_fields_redacted' => json_encode(['status', 'booked_student_id', 'booked_at'], JSON_THROW_ON_ERROR),
                        'occurred_at' => $now,
                    ]);
                    $this->audit->recordLearnerEvent(
                        $actor['organization_id'], $actor['user_id'], $actor['learner_account_id'],
                        'availability.slot.cancelled_by_learner', 'availability_slot', $slotId, $requestId,
                        ['fields' => ['status'], 'state' => 'booked'],
                        ['fields' => ['status', 'booked_student_id'], 'state' => 'cancelled'],
                    );

                    return [
                        'status' => 200,
                        'resource_type' => 'availability_slot',
                        'resource_id' => $slotId,
                        'body' => ['slot_id' => $slotId, 'course_enrollment_id' => $courseId, 'status' => 'cancelled', 'slot_version' => $nextVersion],
                    ];
                },
            )['body'];
        });
    }

}
