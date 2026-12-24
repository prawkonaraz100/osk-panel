<?php

namespace App\Modules\CalendarTraining;

use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\ResourcesCore\ResourceDomainException;
use App\Modules\ResourcesCore\ResourceIdempotency;
use App\Support\OrganizationLocalDateTime;
use Carbon\Carbon;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class CalendarWaitlistController
{
    private readonly TenantAuthorizer $tenants;

    private readonly AvailabilitySlotService $slots;

    private readonly ResourceIdempotency $idempotency;

    private readonly TrainingSessionService $training;

    public function __construct(
        TenantAuthorizer $tenants,
        AvailabilitySlotService $slots,
        ResourceIdempotency $idempotency,
        TrainingSessionService $training,
    ) {
        $this->tenants = $tenants;
        $this->slots = $slots;
        $this->idempotency = $idempotency;
        $this->training = $training;
    }

    public function index(Request $request): JsonResponse
    {
        $membership = $this->membership($request);
        $this->expireCancelledLessonOffers($membership, $request);
        $this->expireWaitlistOffers($membership, $request);
        $query = DB::table('calendar_waitlist_entries as w')
            ->leftJoin('students as s', static function ($join): void {
                $join->on('s.id', '=', 'w.student_id')->on('s.organization_id', '=', 'w.organization_id');
            })
            ->leftJoin('calendar_waitlist_consent_evidence as ce', static function ($join): void {
                $join->on('ce.organization_id', '=', 'w.organization_id')->on('ce.waitlist_entry_id', '=', 'w.id');
            })
            ->leftJoin('calendar_cancelled_lesson_offers as clo', static function ($join): void {
                $join->on('clo.organization_id', '=', 'w.organization_id')->on('clo.waitlist_entry_id', '=', 'w.id')
                    ->where('clo.status', '=', 'offered')->where('clo.expires_at', '>', now());
            })
            ->where('w.organization_id', $membership['organization_id'])
            ->orderBy('w.position')->orderBy('w.created_at')->orderBy('w.id')
            ->select(['w.id', 'w.student_id', 's.first_name', 's.last_name', 'w.preferred_from', 'w.preferred_until', 'w.preferred_instructor_id', 'w.preferred_vehicle_id', 'w.offer_expires_at', 'w.contact_anonymized_at', 'w.retention_legal_hold', 'ce.evidence_type as consent_evidence_type', 'ce.evidence_reference as consent_evidence_reference', 'ce.text_version as consent_text_version', 'ce.event_at as consented_at', 'w.status', 'w.position', 'w.note', 'w.assigned_slot_id', 'w.created_at', 'w.updated_at', 'w.closed_at', 'clo.id as cancelled_lesson_offer_id', 'clo.expires_at as cancelled_lesson_offer_expires_at']);
        $rows = $query->limit(250)->get();

        return response()->json(['data' => $rows, 'meta' => ['limit' => 250]]);
    }

    public function store(Request $request): JsonResponse
    {
        $membership = $this->membership($request);
        $input = $this->validate($request, [
            'student_id' => ['required', 'uuid'],
            'preferred_from' => ['sometimes', 'nullable', 'date'],
            'preferred_until' => ['sometimes', 'nullable', 'date'],
            'preferred_instructor_id' => ['sometimes', 'nullable', 'uuid'],
            'preferred_vehicle_id' => ['sometimes', 'nullable', 'uuid'],
            'consent_given' => ['required', 'accepted'],
            'consent_evidence_type' => ['required', 'in:signed_form,paper_form,recorded_verbal,other'],
            'consent_evidence_reference' => ['required', 'string', 'min:3', 'max:255'],
            'consent_text_version' => ['required', 'string', 'min:1', 'max:64'],
            'consented_at' => ['required', 'date'],
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);
        $timezone = CalendarOrganizationTimezone::forOrganization($membership['organization_id']);
        $input['preferred_from'] = OrganizationLocalDateTime::toUtc($input['preferred_from'] ?? null, $timezone);
        $input['preferred_until'] = OrganizationLocalDateTime::toUtc($input['preferred_until'] ?? null, $timezone);
        if ($input['preferred_from'] !== null && $input['preferred_until'] !== null
            && Carbon::parse((string) $input['preferred_until'])->lessThanOrEqualTo(Carbon::parse((string) $input['preferred_from']))) {
            throw ValidationException::withMessages(['preferred_until' => ['Koniec preferowanego zakresu musi przypadać po jego początku.']]);
        }

        return DB::transaction(function () use ($membership, $input, $request): JsonResponse {
            $student = DB::table('students')
                ->where('organization_id', $membership['organization_id'])
                ->where('id', $input['student_id'])
                ->whereNull('archived_at')
                ->lockForUpdate()
                ->first();
            if ($student === null) {
                throw ValidationException::withMessages(['student_id' => ['Kursant nie należy do aktywnej organizacji.']]);
            }
            $categoryId = $this->activeCourseCategory($membership['organization_id'], (string) $input['student_id']);
            $this->validatePreferences($membership['organization_id'], $categoryId, $input['preferred_instructor_id'] ?? null, $input['preferred_vehicle_id'] ?? null);
            if (Carbon::parse((string) $input['consented_at'])->greaterThan(now())) {
                throw ValidationException::withMessages(['consented_at' => ['Data zgody nie może przypadać w przyszłości.']]);
            }
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?), hashtext(?))', [$membership['organization_id'], 'calendar_waitlist_fifo']);
            $existing = DB::table('calendar_waitlist_entries')->where('organization_id', $membership['organization_id'])
                ->where('student_id', $input['student_id'])->whereIn('status', ['waiting', 'offered'])->exists();
            if ($existing) {
                throw ValidationException::withMessages(['student_id' => ['Kursant ma już aktywne zgłoszenie oczekujące.']]);
            }
            $position = (int) DB::table('calendar_waitlist_entries')->where('organization_id', $membership['organization_id'])->max('position') + 1;
            $id = (string) Str::uuid7();
            $now = now();
            $row = [
                'id' => $id, 'organization_id' => $membership['organization_id'], 'student_id' => $input['student_id'],
                'driving_category_id' => $categoryId,
                'preferred_from' => $input['preferred_from'] ?? null, 'preferred_until' => $input['preferred_until'] ?? null,
                'preferred_instructor_id' => $input['preferred_instructor_id'] ?? null,
                'preferred_vehicle_id' => $input['preferred_vehicle_id'] ?? null,
                'contact_anonymized_at' => null, 'retention_legal_hold' => false,
                'retention_legal_hold_reason' => null, 'retention_legal_hold_set_at' => null,
                'retention_legal_hold_set_by_membership_id' => null, 'retention_legal_hold_cleared_at' => null,
                'offer_expires_at' => null,
                'status' => 'waiting', 'position' => $position, 'note' => $input['note'] ?? null,
                'assigned_slot_id' => null, 'assigned_by_membership_id' => null, 'assigned_at' => null,
                'created_by_membership_id' => $membership['id'], 'created_at' => $now, 'updated_at' => $now, 'closed_at' => null,
            ];
            DB::table('calendar_waitlist_entries')->insert($row);
            $consentEvidence = [
                'id' => (string) Str::uuid7(),
                'organization_id' => $membership['organization_id'],
                'waitlist_entry_id' => $id,
                'evidence_type' => $input['consent_evidence_type'],
                'evidence_reference' => trim((string) $input['consent_evidence_reference']),
                'text_version' => trim((string) $input['consent_text_version']),
                'event_at' => Carbon::parse((string) $input['consented_at'])->utc(),
                'captured_by_membership_id' => $membership['id'],
                'redacted_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            DB::table('calendar_waitlist_consent_evidence')->insert($consentEvidence);
            $this->event($membership, $id, 'created', [], $row, $request);

            return response()->json(array_merge($row, [
                'consent_evidence_type' => $consentEvidence['evidence_type'],
                'consent_evidence_reference' => $consentEvidence['evidence_reference'],
                'consent_text_version' => $consentEvidence['text_version'],
                'consented_at' => $consentEvidence['event_at'],
            ]), 201);
        });
    }

    public function update(Request $request, string $entryId): JsonResponse
    {
        $membership = $this->membership($request);
        $input = $this->validate($request, [
            'student_id' => ['sometimes', 'required', 'uuid'],
            'preferred_from' => ['sometimes', 'nullable', 'date'],
            'preferred_until' => ['sometimes', 'nullable', 'date'],
            'preferred_instructor_id' => ['sometimes', 'nullable', 'uuid'],
            'preferred_vehicle_id' => ['sometimes', 'nullable', 'uuid'],
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        return DB::transaction(function () use ($membership, $input, $entryId, $request): JsonResponse {
            $entry = DB::table('calendar_waitlist_entries')
                ->where('organization_id', $membership['organization_id'])
                ->where('id', $entryId)->lockForUpdate()->first();
            if ($entry === null) {
                abort(404);
            }
            if ($entry->status !== 'waiting') {
                throw ValidationException::withMessages(['status' => ['Można edytować wyłącznie zgłoszenie oczekujące.']]);
            }
            $timezone = CalendarOrganizationTimezone::forOrganization($membership['organization_id']);
            $preferredFrom = array_key_exists('preferred_from', $input)
                ? OrganizationLocalDateTime::toUtc($input['preferred_from'], $timezone)
                : $entry->preferred_from;
            $preferredUntil = array_key_exists('preferred_until', $input)
                ? OrganizationLocalDateTime::toUtc($input['preferred_until'], $timezone)
                : $entry->preferred_until;
            if ($preferredFrom !== null && $preferredUntil !== null
                && Carbon::parse((string) $preferredUntil)->lessThanOrEqualTo(Carbon::parse((string) $preferredFrom))) {
                throw ValidationException::withMessages(['preferred_until' => ['Koniec preferowanego zakresu musi przypadać po jego początku.']]);
            }
            $studentId = (string) ($input['student_id'] ?? $entry->student_id);
            $studentExists = DB::table('students')
                ->where('organization_id', $membership['organization_id'])
                ->where('id', $studentId)
                ->whereNull('archived_at')
                ->lockForUpdate()
                ->exists();
            if ($studentExists === false) {
                throw ValidationException::withMessages(['student_id' => ['Kursant nie należy do aktywnej organizacji.']]);
            }
            if (isset($input['student_id'])) {
                $duplicate = DB::table('calendar_waitlist_entries')
                    ->where('organization_id', $membership['organization_id'])
                    ->where('student_id', $studentId)
                    ->where('id', '!=', $entryId)->whereIn('status', ['waiting', 'offered'])->exists();
                if ($duplicate) {
                    throw ValidationException::withMessages(['student_id' => ['Kursant ma już aktywne zgłoszenie oczekujące.']]);
                }
            }
            $categoryId = $this->activeCourseCategory($membership['organization_id'], $studentId);
            $preferredInstructorId = $input['preferred_instructor_id'] ?? $entry->preferred_instructor_id;
            $preferredVehicleId = $input['preferred_vehicle_id'] ?? $entry->preferred_vehicle_id;
            $this->validatePreferences($membership['organization_id'], $categoryId, $preferredInstructorId, $preferredVehicleId);

            $before = (array) $entry;
            $changes = array_intersect_key($input, array_flip(['student_id', 'course_enrollment_id', 'note']));
            if (array_key_exists('preferred_from', $input)) {
                $changes['preferred_from'] = $preferredFrom;
            }
            if (array_key_exists('preferred_until', $input)) {
                $changes['preferred_until'] = $preferredUntil;
            }
            $changes['driving_category_id'] = $categoryId;
            if (array_key_exists('preferred_instructor_id', $input)) {
                $changes['preferred_instructor_id'] = $preferredInstructorId;
            }
            if (array_key_exists('preferred_vehicle_id', $input)) {
                $changes['preferred_vehicle_id'] = $preferredVehicleId;
            }
            $changes['updated_at'] = now();
            DB::table('calendar_waitlist_entries')->where('id', $entryId)->update($changes);
            $after = (array) DB::table('calendar_waitlist_entries')->where('id', $entryId)->first();
            $this->event($membership, $entryId, 'updated', $before, $after, $request);

            return response()->json($this->entryWithConsentEvidence($membership['organization_id'], $entryId));
        });
    }

    public function offer(Request $request, string $entryId): JsonResponse
    {
        $membership = $this->membership($request);
        $this->expireWaitlistOffers($membership, $request);
        $input = $this->validate($request, ['slot_id' => ['required', 'uuid']]);

        return DB::transaction(function () use ($membership, $input, $entryId, $request): JsonResponse {
            $entry = DB::table('calendar_waitlist_entries')->where('organization_id', $membership['organization_id'])->where('id', $entryId)->lockForUpdate()->first();
            if ($entry === null || $entry->status !== 'waiting') {
                abort(404);
            }
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?), hashtext(?))', [$membership['organization_id'], 'calendar_waitlist_fifo']);
            $earlierActiveEntry = DB::table('calendar_waitlist_entries')
                ->where('organization_id', $membership['organization_id'])
                ->whereIn('status', ['waiting', 'offered'])
                ->where('id', '!=', $entryId)
                ->where(static function ($query) use ($entry): void {
                    $query->where('position', '<', $entry->position)
                        ->orWhere(static function ($tie) use ($entry): void {
                            $tie->where('position', $entry->position)
                                ->where('created_at', '<', $entry->created_at);
                        })
                        ->orWhere(static function ($tie) use ($entry): void {
                            $tie->where('position', $entry->position)
                                ->where('created_at', $entry->created_at)
                                ->where('id', '<', $entry->id);
                        });
                })
                ->exists();
            if ($earlierActiveEntry) {
                throw ResourceDomainException::conflict('Najpierw obsłuż wcześniejsze aktywne zgłoszenie kolejki FIFO.');
            }
            $currentCategoryId = $this->activeCourseCategory($membership['organization_id'], (string) $entry->student_id);
            if ($currentCategoryId !== (string) $entry->driving_category_id) {
                throw ResourceDomainException::conflict('Kategoria aktywnego kursu zmieniła się od chwili zgłoszenia.');
            }
            $slotQuery = $this->availableSlotsQuery($membership['organization_id'], (string) $entry->student_id, (string) $entry->driving_category_id);
            if ($entry->preferred_from !== null) {
                $slotQuery->where('availability_slots.starts_at', '>=', $entry->preferred_from);
            }
            if ($entry->preferred_until !== null) {
                $slotQuery->where('availability_slots.ends_at', '<=', $entry->preferred_until);
            }
            $slotQuery = $this->applyEntryPreferences($slotQuery, $entry);
            $slot = $slotQuery
                ->where('availability_slots.id', $input['slot_id'])
                ->lockForUpdate()
                ->first();
            if ($slot === null) {
                throw ResourceDomainException::conflict('Wybrany termin nie jest już dostępny dla tego kursanta.');
            }
            $before = (array) $entry;
            $expiresAt = now()->addMinutes($this->offerTtlMinutes($membership['organization_id']));
            DB::table('calendar_waitlist_entries')->where('id', $entryId)->update([
                'status' => 'offered', 'assigned_slot_id' => $slot->id,
                'assigned_by_membership_id' => $membership['id'], 'assigned_at' => now(),
                'offer_expires_at' => $expiresAt, 'updated_at' => now(),
            ]);
            $after = (array) DB::table('calendar_waitlist_entries')->where('id', $entryId)->first();
            $this->event($membership, $entryId, 'offered', $before, [...$after, 'slot_version' => (int) $slot->version], $request);

            return response()->json(['entry' => $this->entryWithConsentEvidence($membership['organization_id'], $entryId), 'slot' => ['id' => $slot->id, 'starts_at' => $slot->starts_at, 'ends_at' => $slot->ends_at], 'expires_at' => $expiresAt, 'booking_created' => false]);
        });
    }

    public function cancelledLessonCandidates(Request $request, string $sessionId): JsonResponse
    {
        $membership = $this->membership($request);
        $this->expireCancelledLessonOffers($membership, $request);
        $this->expireWaitlistOffers($membership, $request);
        $cancelled = DB::table('training_sessions')
            ->where('organization_id', $membership['organization_id'])
            ->where('id', $sessionId)
            ->where('session_type', 'practical')
            ->where('status', 'cancelled')
            ->where('starts_at', '>', now())
            ->first();
        if ($cancelled === null) {
            throw ResourceDomainException::notFound();
        }

        $course = DB::table('course_enrollments')
            ->where('organization_id', $membership['organization_id'])
            ->where('id', $cancelled->course_enrollment_id)
            ->first();
        if ($course === null || $course->driving_category_id === null) {
            throw ResourceDomainException::conflict('Odwołana jazda nie ma aktywnej kategorii kursu.');
        }

        $resourceConflict = DB::table('training_sessions')
            ->where('organization_id', $membership['organization_id'])
            ->where('status', 'planned')
            ->where('id', '!=', $cancelled->id)
            ->whereRaw("tstzrange(starts_at, ends_at, '[)') && tstzrange(?::timestamptz, ?::timestamptz, '[)')", [$cancelled->starts_at, $cancelled->ends_at])
            ->where(static function ($resources) use ($cancelled): void {
                $resources->where('instructor_id', $cancelled->instructor_id);
                if ($cancelled->vehicle_id !== null) {
                    $resources->orWhere('vehicle_id', $cancelled->vehicle_id);
                }
            })
            ->exists();

        $claimConflict = DB::table('calendar_resource_claims as claims')
            ->where('claims.organization_id', $membership['organization_id'])
            ->whereRaw("tstzrange(claims.starts_at, claims.ends_at, '[)') && tstzrange(?::timestamptz, ?::timestamptz, '[)')", [$cancelled->starts_at, $cancelled->ends_at])
            ->where(static function ($resources) use ($cancelled): void {
                $resources->where('claims.instructor_id', $cancelled->instructor_id);
                if ($cancelled->vehicle_id !== null) {
                    $resources->orWhere('claims.vehicle_id', $cancelled->vehicle_id);
                }
            })
            ->exists();

        if ($resourceConflict || $claimConflict) {
            throw ResourceDomainException::conflict('Zwolniony termin ma już konflikt zasobu. Odśwież kalendarz.');
        }

        $entries = DB::table('calendar_waitlist_entries as w')
            ->join('students as s', static function ($join): void {
                $join->on('s.id', '=', 'w.student_id')->on('s.organization_id', '=', 'w.organization_id');
            })
            ->join('course_enrollments as c', static function ($join): void {
                $join->on('c.student_id', '=', 'w.student_id')->on('c.organization_id', '=', 'w.organization_id');
            })
            ->where('w.organization_id', $membership['organization_id'])
            ->where('w.status', 'waiting')
            ->whereNotExists(static function ($activeOffers): void {
                $activeOffers->selectRaw('1')->from('calendar_cancelled_lesson_offers as active_offer')
                    ->whereColumn('active_offer.organization_id', 'w.organization_id')
                    ->whereColumn('active_offer.waitlist_entry_id', 'w.id')
                    ->where('active_offer.status', 'offered')->where('active_offer.expires_at', '>', now());
            })
            ->whereNull('s.archived_at')
            ->whereNull('c.completed_at')
            ->whereNull('c.interrupted_at')
            ->whereNull('c.cancelled_at')
            ->where('c.driving_category_id', $course->driving_category_id)
            ->where('w.driving_category_id', $course->driving_category_id)
            ->where(static function ($preferences) use ($cancelled): void {
                $preferences->whereNull('w.preferred_from')->orWhere('w.preferred_from', '<=', $cancelled->ends_at);
            })
            ->where(static function ($preferences) use ($cancelled): void {
                $preferences->whereNull('w.preferred_until')->orWhere('w.preferred_until', '>=', $cancelled->starts_at);
            })
            ->where(static function ($preferences) use ($cancelled): void {
                $preferences->whereNull('w.preferred_instructor_id')->orWhere('w.preferred_instructor_id', $cancelled->instructor_id);
            })
            ->where(static function ($preferences) use ($cancelled): void {
                $preferences->whereNull('w.preferred_vehicle_id')->orWhere('w.preferred_vehicle_id', $cancelled->vehicle_id);
            })
            ->whereNotExists(static function ($duplicates) use ($cancelled): void {
                $duplicates->selectRaw('1')->from('training_sessions as existing')
                    ->whereColumn('existing.organization_id', 'w.organization_id')
                    ->whereColumn('existing.course_enrollment_id', 'c.id')
                    ->where('existing.status', 'planned')
                    ->whereRaw("tstzrange(existing.starts_at, existing.ends_at, '[)') && tstzrange(?::timestamptz, ?::timestamptz, '[)')", [$cancelled->starts_at, $cancelled->ends_at]);
            })
            ->orderBy('w.position')->orderBy('w.created_at')->orderBy('w.id')
            ->limit(100)
            ->get(['w.id as waitlist_entry_id', 'w.position', 'w.preferred_from', 'w.preferred_until', 'w.preferred_instructor_id', 'w.preferred_vehicle_id', 'w.note',
                's.id as student_id', 's.first_name', 's.last_name', 'c.id as course_enrollment_id']);

        return response()->json([
            'cancelled_lesson' => [
                'id' => $cancelled->id,
                'course_enrollment_id' => $cancelled->course_enrollment_id,
                'starts_at' => $cancelled->starts_at,
                'ends_at' => $cancelled->ends_at,
                'instructor_id' => $cancelled->instructor_id,
                'vehicle_id' => $cancelled->vehicle_id,
                'location_id' => $cancelled->location_id,
                'version' => (int) $cancelled->version,
            ],
            'data' => $entries,
            'meta' => ['limit' => 100, 'booking_created' => false],
        ]);
    }

    public function offerCancelledLesson(Request $request, string $sessionId): JsonResponse
    {
        $membership = $this->membership($request);
        $input = $this->validate($request, ['waitlist_entry_id' => ['required', 'uuid']]);
        $authSessionId = (string) $request->session()->get('auth_session_id');
        $this->tenants->requireOrganizationPermission($authSessionId, $membership['organization_id'], 'training_sessions.create');

        $offer = DB::transaction(function () use ($membership, $input, $sessionId, $request): array {
            $lesson = DB::table('training_sessions')->where('organization_id', $membership['organization_id'])
                ->where('id', $sessionId)->where('session_type', 'practical')->lockForUpdate()->first();
            if ($lesson === null || $lesson->status !== 'cancelled' || $lesson->starts_at <= now()) {
                throw ResourceDomainException::conflict('Zwolniona jazda nie jest już dostępna.');
            }
            $entry = DB::table('calendar_waitlist_entries')->where('organization_id', $membership['organization_id'])
                ->where('id', $input['waitlist_entry_id'])->lockForUpdate()->first();
            if ($entry === null || $entry->status !== 'waiting') {
                throw ResourceDomainException::conflict('Kandydat nie oczekuje już w kolejce.');
            }
            if (($entry->preferred_from !== null && $entry->preferred_from > $lesson->starts_at)
                || ($entry->preferred_until !== null && $entry->preferred_until < $lesson->ends_at)
                || ($entry->preferred_instructor_id !== null && $entry->preferred_instructor_id !== $lesson->instructor_id)
                || ($entry->preferred_vehicle_id !== null && $entry->preferred_vehicle_id !== $lesson->vehicle_id)) {
                throw ResourceDomainException::conflict('Zwolniony termin nie mieści się już w preferowanym oknie kandydata.');
            }
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?), hashtext(?))', [$membership['organization_id'], 'calendar_waitlist_fifo']);
            $earlier = DB::table('calendar_waitlist_entries')->where('organization_id', $membership['organization_id'])
                ->whereIn('status', ['waiting', 'offered'])->where('id', '!=', $entry->id)
                ->where(static function ($q) use ($entry): void {
                    $q->where('position', '<', $entry->position)
                        ->orWhere(static function ($t) use ($entry): void {
                            $t->where('position', $entry->position)->where('created_at', '<', $entry->created_at);
                        })
                        ->orWhere(static function ($t) use ($entry): void {
                            $t->where('position', $entry->position)->where('created_at', $entry->created_at)->where('id', '<', $entry->id);
                        });
                })->exists();
            if ($earlier) {
                throw ResourceDomainException::conflict('Najpierw obsłuż wcześniejsze zgłoszenie FIFO.');
            }
            $course = DB::table('course_enrollments')->where('organization_id', $membership['organization_id'])
                ->where('id', $lesson->course_enrollment_id)->whereNull('completed_at')->whereNull('interrupted_at')->whereNull('cancelled_at')->first();
            $candidateCategoryId = $this->activeCourseCategory($membership['organization_id'], (string) $entry->student_id);
            $candidateCourse = DB::table('course_enrollments')->where('organization_id', $membership['organization_id'])
                ->where('student_id', $entry->student_id)->whereNull('completed_at')->whereNull('interrupted_at')->whereNull('cancelled_at')
                ->where('driving_category_id', $candidateCategoryId)->first();
            if ($course === null || $candidateCourse === null || $course->driving_category_id !== $entry->driving_category_id) {
                throw ResourceDomainException::conflict('Kurs lub kategoria kandydata zmieniły się.');
            }
            $studentConflict = DB::table('training_sessions')->where('organization_id', $membership['organization_id'])
                ->where('course_enrollment_id', $candidateCourse->id)->where('status', 'planned')
                ->whereRaw("tstzrange(starts_at, ends_at, '[)') && tstzrange(?::timestamptz, ?::timestamptz, '[)')", [$lesson->starts_at, $lesson->ends_at])->exists();
            $resourceConflict = DB::table('training_sessions')->where('organization_id', $membership['organization_id'])->where('status', 'planned')
                ->whereRaw("tstzrange(starts_at, ends_at, '[)') && tstzrange(?::timestamptz, ?::timestamptz, '[)')", [$lesson->starts_at, $lesson->ends_at])
                ->where(static function ($q) use ($lesson): void {
                    $q->where('instructor_id', $lesson->instructor_id);
                    if ($lesson->vehicle_id !== null) {
                        $q->orWhere('vehicle_id', $lesson->vehicle_id);
                    }
                })->exists();
            $claimConflict = DB::table('calendar_resource_claims')->where('organization_id', $membership['organization_id'])
                ->whereRaw("tstzrange(starts_at, ends_at, '[)') && tstzrange(?::timestamptz, ?::timestamptz, '[)')", [$lesson->starts_at, $lesson->ends_at])
                ->where(static function ($q) use ($lesson, $entry): void {
                    $q->where('student_id', $entry->student_id)->orWhere('instructor_id', $lesson->instructor_id);
                    if ($lesson->vehicle_id !== null) {
                        $q->orWhere('vehicle_id', $lesson->vehicle_id);
                    }
                })->exists();
            if ($studentConflict || $resourceConflict || $claimConflict) {
                throw ResourceDomainException::conflict('Kandydat lub zasoby nie są już dostępne w tym terminie.');
            }
            if (DB::table('calendar_cancelled_lesson_offers')->where('organization_id', $membership['organization_id'])
                ->where('status', 'offered')->where('expires_at', '>', now())
                ->where(static function ($q) use ($lesson, $entry): void {
                    $q->where('training_session_id', $lesson->id)->orWhere('waitlist_entry_id', $entry->id);
                })->exists()) {
                throw ResourceDomainException::conflict('Ta zwolniona jazda ma już aktywną ofertę.');
            }
            $now = now();
            $row = [
                'id' => (string) Str::uuid7(), 'organization_id' => $membership['organization_id'],
                'waitlist_entry_id' => $entry->id, 'training_session_id' => $lesson->id,
                'course_enrollment_id' => $candidateCourse->id, 'student_id' => $entry->student_id,
                'source_session_version' => (int) $lesson->version, 'starts_at' => $lesson->starts_at, 'ends_at' => $lesson->ends_at,
                'instructor_id' => $lesson->instructor_id, 'vehicle_id' => $lesson->vehicle_id, 'location_id' => $lesson->location_id,
                'status' => 'offered', 'offered_by_membership_id' => $membership['id'], 'offered_at' => $now,
                'expires_at' => $now->copy()->addMinutes($this->offerTtlMinutes($membership['organization_id'])), 'responded_by_membership_id' => null, 'responded_at' => null,
                'created_at' => $now, 'updated_at' => $now,
            ];
            DB::table('calendar_cancelled_lesson_offers')->insert($row);
            $this->event($membership, (string) $entry->id, 'lesson_offer_created', [], $row, $request);

            return $row;
        });

        return response()->json(['offer' => $offer, 'booking_created' => false], 201);
    }

    public function acceptCancelledLessonOffer(Request $request, string $offerId): JsonResponse
    {
        $membership = $this->membership($request);
        $sessionId = $request->session()->get('auth_session_id');
        if (! is_string($sessionId) || ! Str::isUuid($sessionId)) {
            throw new AuthenticationException('Authenticated application session required.');
        }
        $requestId = (string) ($request->attributes->get('request_id') ?? Str::uuid7());

        $result = DB::transaction(function () use ($membership, $sessionId, $offerId, $requestId, $request): array {
            $offer = DB::table('calendar_cancelled_lesson_offers')->where('organization_id', $membership['organization_id'])
                ->where('id', $offerId)->lockForUpdate()->first();
            if ($offer === null) {
                throw ResourceDomainException::notFound();
            }
            // Resolve the tenant-scoped resource before checking action permissions so
            // identifiers belonging to another OSK remain indistinguishable from missing IDs.
            $this->tenants->requireOrganizationPermission($sessionId, $membership['organization_id'], 'calendar.book_for_student');
            $this->tenants->requireOrganizationPermission($sessionId, $membership['organization_id'], 'training_sessions.create');
            if ($offer->status !== 'offered') {
                throw ResourceDomainException::conflict('Oferta nie jest już aktywna.');
            }
            if (Carbon::parse((string) $offer->expires_at)->lessThanOrEqualTo(now())) {
                DB::table('calendar_cancelled_lesson_offers')->where('id', $offerId)->update([
                    'status' => 'expired', 'responded_by_membership_id' => $membership['id'], 'responded_at' => now(), 'updated_at' => now(),
                ]);
                $this->event($membership, (string) $offer->waitlist_entry_id, 'lesson_offer_expired', (array) $offer, ['status' => 'expired'], $request);

                return ['expired' => true];
            }
            $lesson = DB::table('training_sessions')->where('organization_id', $membership['organization_id'])
                ->where('id', $offer->training_session_id)->lockForUpdate()->first();
            if ($lesson === null || $lesson->status !== 'cancelled' || (int) $lesson->version !== (int) $offer->source_session_version
                || $lesson->starts_at !== $offer->starts_at || $lesson->ends_at !== $offer->ends_at
                || $lesson->instructor_id !== $offer->instructor_id || $lesson->vehicle_id !== $offer->vehicle_id || $lesson->location_id !== $offer->location_id) {
                throw ResourceDomainException::conflict('Odwołana jazda została przywrócona lub zmieniona. Oferta jest nieaktualna.');
            }
            $entry = DB::table('calendar_waitlist_entries')->where('organization_id', $membership['organization_id'])
                ->where('id', $offer->waitlist_entry_id)->lockForUpdate()->first();
            $course = DB::table('course_enrollments')->where('organization_id', $membership['organization_id'])
                ->where('id', $offer->course_enrollment_id)->where('student_id', $offer->student_id)
                ->whereNull('completed_at')->whereNull('interrupted_at')->whereNull('cancelled_at')->lockForUpdate()->first();
            if ($entry === null || $entry->status !== 'waiting' || $course === null || $entry->student_id !== $offer->student_id
                || ($entry->preferred_from !== null && $entry->preferred_from > $offer->starts_at)
                || ($entry->preferred_until !== null && $entry->preferred_until < $offer->ends_at)
                || ($entry->preferred_instructor_id !== null && $entry->preferred_instructor_id !== $offer->instructor_id)
                || ($entry->preferred_vehicle_id !== null && $entry->preferred_vehicle_id !== $offer->vehicle_id)
                || $entry->driving_category_id !== $course->driving_category_id
                || $this->activeCourseCategory($membership['organization_id'], (string) $offer->student_id) !== (string) $entry->driving_category_id) {
                throw ResourceDomainException::conflict('Kandydat nie spełnia już warunków oferty.');
            }
            $studentConflict = DB::table('training_sessions')->where('organization_id', $membership['organization_id'])
                ->where('course_enrollment_id', $course->id)->where('status', 'planned')
                ->whereRaw("tstzrange(starts_at, ends_at, '[)') && tstzrange(?::timestamptz, ?::timestamptz, '[)')", [$offer->starts_at, $offer->ends_at])->exists();
            $resourceConflict = DB::table('training_sessions')->where('organization_id', $membership['organization_id'])->where('status', 'planned')
                ->whereRaw("tstzrange(starts_at, ends_at, '[)') && tstzrange(?::timestamptz, ?::timestamptz, '[)')", [$offer->starts_at, $offer->ends_at])
                ->where(static function ($q) use ($offer): void {
                    $q->where('instructor_id', $offer->instructor_id);
                    if ($offer->vehicle_id !== null) {
                        $q->orWhere('vehicle_id', $offer->vehicle_id);
                    }
                })->exists();
            if ($studentConflict || $resourceConflict) {
                throw ResourceDomainException::conflict('Termin został zajęty przez inną jazdę.');
            }

            $created = $this->training->create($sessionId, (string) $course->id, [
                'session_type' => 'practical', 'starts_at' => (string) $offer->starts_at, 'ends_at' => (string) $offer->ends_at,
                'instructor_id' => (string) $offer->instructor_id,
                'vehicle_id' => $offer->vehicle_id === null ? null : (string) $offer->vehicle_id,
                'location_id' => $offer->location_id === null ? null : (string) $offer->location_id,
            ], $requestId);
            $now = now();
            DB::table('calendar_cancelled_lesson_offers')->where('id', $offerId)->update([
                'status' => 'accepted', 'responded_by_membership_id' => $membership['id'], 'responded_at' => $now, 'updated_at' => $now,
            ]);
            $before = (array) $entry;
            DB::table('calendar_waitlist_entries')->where('id', $entry->id)->update(['status' => 'accepted', 'closed_at' => $now, 'updated_at' => $now]);
            $after = (array) DB::table('calendar_waitlist_entries')->where('id', $entry->id)->first();
            $this->event($membership, (string) $entry->id, 'lesson_offer_accepted', $before, [...$after, 'offer_id' => $offerId, 'training_session_id' => $created['id']], $request);

            return ['expired' => false, 'offer' => ['id' => $offerId, 'status' => 'accepted'], 'entry' => $this->entryWithConsentEvidence($membership['organization_id'], (string) $entry->id), 'training_session' => $created];
        });
        if ($result['expired']) {
            return response()->json(['message' => 'Oferta wygasła i nie może zostać zaakceptowana.'], 409);
        }

        return response()->json($result, 201);
    }

    public function rejectCancelledLessonOffer(Request $request, string $offerId): JsonResponse
    {
        $membership = $this->membership($request);

        return DB::transaction(function () use ($membership, $offerId, $request): JsonResponse {
            $offer = DB::table('calendar_cancelled_lesson_offers')->where('organization_id', $membership['organization_id'])
                ->where('id', $offerId)->lockForUpdate()->first();
            if ($offer === null) {
                throw ResourceDomainException::notFound();
            }
            if ($offer->status !== 'offered') {
                throw ResourceDomainException::conflict('Oferta nie jest już aktywna.');
            }
            $now = now();
            $expired = $offer->expires_at <= $now;
            DB::table('calendar_cancelled_lesson_offers')->where('id', $offerId)->update([
                'status' => $expired ? 'expired' : 'rejected', 'responded_by_membership_id' => $membership['id'],
                'responded_at' => $now, 'updated_at' => $now,
            ]);
            if (! $expired) {
                $before = (array) DB::table('calendar_waitlist_entries')->where('organization_id', $membership['organization_id'])
                    ->where('id', $offer->waitlist_entry_id)->lockForUpdate()->first();
                DB::table('calendar_waitlist_entries')->where('organization_id', $membership['organization_id'])
                    ->where('id', $offer->waitlist_entry_id)->where('status', 'waiting')
                    ->update(['status' => 'rejected', 'closed_at' => $now, 'updated_at' => $now]);
                $after = (array) DB::table('calendar_waitlist_entries')->where('organization_id', $membership['organization_id'])
                    ->where('id', $offer->waitlist_entry_id)->first();
                $this->event($membership, (string) $offer->waitlist_entry_id, 'lesson_offer_rejected', $before, [...$after, 'offer_id' => $offerId], $request);
            } else {
                $this->event($membership, (string) $offer->waitlist_entry_id, 'lesson_offer_expired', (array) $offer, ['status' => 'expired'], $request);
            }

            return response()->json(['id' => $offerId, 'status' => $expired ? 'expired' : 'rejected']);
        });
    }

    public function suggestions(Request $request, string $entryId): JsonResponse
    {
        $membership = $this->membership($request);
        $this->expireWaitlistOffers($membership, $request);
        $entry = DB::table('calendar_waitlist_entries')
            ->where('organization_id', $membership['organization_id'])
            ->where('id', $entryId)
            ->where('status', 'waiting')
            ->first();
        if ($entry === null) {
            abort(404);
        }
        $currentCategoryId = $this->activeCourseCategory($membership['organization_id'], (string) $entry->student_id);
        if ($currentCategoryId !== (string) $entry->driving_category_id) {
            throw ResourceDomainException::conflict('Kategoria aktywnego kursu zmieniła się od chwili zgłoszenia.');
        }

        $slotQuery = $this->availableSlotsQuery($membership['organization_id'], (string) $entry->student_id, (string) $entry->driving_category_id);
        if ($entry->preferred_from !== null) {
            $slotQuery->where('availability_slots.starts_at', '>=', $entry->preferred_from);
        }
        if ($entry->preferred_until !== null) {
            $slotQuery->where('availability_slots.ends_at', '<=', $entry->preferred_until);
        }
        $slotQuery = $this->applyEntryPreferences($slotQuery, $entry);
        $slots = $slotQuery
            ->orderBy('availability_slots.starts_at')
            ->limit(100)
            ->get(['availability_slots.id', 'availability_slots.starts_at', 'availability_slots.ends_at',
                'availability_slots.instructor_id', 'availability_slots.vehicle_id', 'availability_slots.location_id',
                'availability_slots.version']);

        return response()->json(['data' => $slots, 'meta' => ['limit' => 100]]);
    }

    public function accept(Request $request, string $entryId): JsonResponse
    {
        $membership = $this->membership($request);
        $session = $request->session()->get('auth_session_id');
        if (is_string($session) === false || Str::isUuid($session) === false) {
            throw new AuthenticationException('Authenticated application session required.');
        }
        $key = trim((string) $request->header('Idempotency-Key'));
        if (Str::isUuid($key) === false) {
            throw ValidationException::withMessages(['Idempotency-Key' => ['Wymagany jest UUID Idempotency-Key.']]);
        }
        $requestId = (string) ($request->attributes->get('request_id') ?? Str::uuid7());

        $result = $this->idempotency->execute(
            $membership['organization_id'],
            'calendar.waitlist.accept',
            $key,
            ['entry_id' => $entryId],
            function () use ($membership, $session, $entryId, $requestId): array {
                return DB::transaction(function () use ($membership, $session, $entryId, $requestId): array {
                    $entry = DB::table('calendar_waitlist_entries')
                        ->where('organization_id', $membership['organization_id'])
                        ->where('id', $entryId)
                        ->lockForUpdate()
                        ->first();
                    if ($entry === null) {
                        throw ResourceDomainException::notFound();
                    }
                    if ($entry->status !== 'offered' || $entry->assigned_slot_id === null) {
                        throw ResourceDomainException::conflict('Zgłoszenie nie ma aktywnej propozycji terminu.');
                    }
                    if ($entry->offer_expires_at === null || $entry->offer_expires_at <= now()) {
                        $beforeExpired = (array) $entry;
                        DB::table('calendar_waitlist_entries')->where('id', $entryId)->update([
                            'status' => 'waiting', 'assigned_slot_id' => null, 'assigned_by_membership_id' => null,
                            'assigned_at' => null, 'offer_expires_at' => null, 'updated_at' => now(),
                        ]);
                        $afterExpired = (array) DB::table('calendar_waitlist_entries')->where('id', $entryId)->first();
                        $this->event($membership, $entryId, 'expired', $beforeExpired, $afterExpired, request());

                        return ['status' => 409, 'resource_type' => 'calendar_waitlist_entry', 'resource_id' => $entryId,
                            'body' => ['message' => 'Oferta wygasła. Zgłoszenie wróciło na pierwotne miejsce w kolejce.']];
                    }

                    $offer = DB::table('calendar_waitlist_events')
                        ->where('organization_id', $membership['organization_id'])
                        ->where('waitlist_entry_id', $entryId)
                        ->where('event_type', 'offered')
                        ->orderByDesc('occurred_at')
                        ->orderByDesc('id')
                        ->first();
                    $snapshot = $offer === null ? null : json_decode((string) $offer->after_state, true);
                    $expectedVersion = is_array($snapshot) && isset($snapshot['slot_version']) && is_numeric($snapshot['slot_version'])
                        ? (int) $snapshot['slot_version']
                        : 0;
                    if ($expectedVersion < 1) {
                        throw ResourceDomainException::conflict('Brak wersji slotu z chwili przedstawienia propozycji.');
                    }

                    $currentCategoryId = $this->activeCourseCategory($membership['organization_id'], (string) $entry->student_id);
                    if ($currentCategoryId !== (string) $entry->driving_category_id) {
                        throw ResourceDomainException::conflict('Kategoria aktywnego kursu zmieniła się od chwili zgłoszenia.');
                    }
                    $slotQuery = $this->availableSlotsQuery($membership['organization_id'], (string) $entry->student_id, (string) $entry->driving_category_id);
                    $slotQuery = $this->applyEntryPreferences($slotQuery, $entry);
                    $slot = $slotQuery->where('availability_slots.id', $entry->assigned_slot_id)
                        ->lockForUpdate()
                        ->first();
                    if ($slot === null || (int) $slot->version !== $expectedVersion
                        || (string) $slot->status !== 'available'
                        || $slot->booked_student_id !== null
                        || $slot->training_session_id !== null
                        || $slot->starts_at <= now()) {
                        throw ResourceDomainException::conflict('Termin zmienił się od chwili propozycji. Wyszukaj dostępność ponownie.');
                    }

                    // The existing booking service repeats resource/tenant validation and writes
                    // the resource claims under the same database transaction.
                    $booked = $this->slots->book(
                        $session,
                        (string) $slot->id,
                        (string) $entry->student_id,
                        $requestId,
                        '"v'.$expectedVersion.'"',
                    );

                    $before = (array) $entry;
                    DB::table('calendar_waitlist_entries')->where('id', $entryId)->update([
                        'status' => 'accepted',
                        'assigned_slot_id' => null,
                        'assigned_by_membership_id' => null,
                        'assigned_at' => null,
                        'offer_expires_at' => null,
                        'closed_at' => now(),
                        'updated_at' => now(),
                    ]);
                    $after = (array) DB::table('calendar_waitlist_entries')->where('id', $entryId)->first();
                    $this->event($membership, $entryId, 'accepted', $before, [...$after, 'booked_slot_id' => (string) $slot->id], request());

                    return [
                        'status' => 201,
                        'resource_type' => 'calendar_waitlist_entry',
                        'resource_id' => $entryId,
                        'body' => ['entry' => $this->entryWithConsentEvidence($membership['organization_id'], $entryId), 'booking' => $booked],
                    ];
                });
            },
        );

        return response()->json($result['body'], $result['status']);
    }

    public function reprioritize(Request $request, string $entryId): JsonResponse
    {
        $membership = $this->membership($request);
        $input = $this->validate($request, [
            'position' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        return DB::transaction(function () use ($membership, $entryId, $input, $request): JsonResponse {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?), hashtext(?))', [$membership['organization_id'], 'calendar_waitlist_fifo']);
            $entry = DB::table('calendar_waitlist_entries')
                ->where('organization_id', $membership['organization_id'])
                ->where('id', $entryId)
                ->lockForUpdate()
                ->first();
            if ($entry === null) {
                throw ResourceDomainException::notFound();
            }
            if ($entry->status !== 'waiting') {
                throw ResourceDomainException::conflict('Priorytet można zmienić wyłącznie dla wpisu oczekującego.');
            }

            $queue = DB::table('calendar_waitlist_entries')
                ->where('organization_id', $membership['organization_id'])
                ->whereIn('status', ['waiting', 'offered'])
                ->orderBy('position')->orderBy('created_at')->orderBy('id')
                ->lockForUpdate()
                ->get();
            $count = $queue->count();
            $target = (int) $input['position'];
            if ($target > $count) {
                throw ValidationException::withMessages(['position' => ['Pozycja musi mieścić się w aktualnej kolejce.']]);
            }
            $ordered = $queue->all();
            $currentIndex = null;
            foreach ($ordered as $index => $row) {
                if ((string) $row->id === $entryId) {
                    $currentIndex = $index;
                    break;
                }
            }
            if ($currentIndex === null) {
                throw ResourceDomainException::conflict('Wpis nie należy już do aktywnej kolejki.');
            }
            $currentPosition = $currentIndex + 1;
            if ($target === $currentPosition) {
                return response()->json(['id' => $entryId, 'position' => $currentPosition, 'changed' => false]);
            }

            $moving = array_splice($ordered, $currentIndex, 1)[0];
            array_splice($ordered, $target - 1, 0, [$moving]);
            $now = now();
            foreach ($ordered as $index => $row) {
                $newPosition = $index + 1;
                $oldPosition = $currentIndex === $index && (string) $row->id === $entryId
                    ? $currentPosition
                    : (int) $row->position;
                if ($oldPosition === $newPosition) {
                    continue;
                }
                $before = (array) $row;
                DB::table('calendar_waitlist_entries')->where('organization_id', $membership['organization_id'])
                    ->where('id', $row->id)->update(['position' => $newPosition, 'updated_at' => $now]);
                $after = (array) DB::table('calendar_waitlist_entries')->where('organization_id', $membership['organization_id'])
                    ->where('id', $row->id)->first();
                $this->event($membership, (string) $row->id, 'updated', $before, [
                    ...$after,
                    'priority_change' => [
                        'from' => $oldPosition,
                        'to' => $newPosition,
                        'reason' => trim((string) $input['reason']),
                        'requested_entry_id' => $entryId,
                    ],
                ], $request);
            }

            return response()->json(['id' => $entryId, 'position' => $target, 'changed' => true]);
        });
    }

    public function reject(Request $request, string $entryId): JsonResponse
    {
        $membership = $this->membership($request);

        return DB::transaction(function () use ($membership, $entryId, $request): JsonResponse {
            $entry = DB::table('calendar_waitlist_entries')->where('organization_id', $membership['organization_id'])
                ->where('id', $entryId)->lockForUpdate()->first();
            if ($entry === null) {
                throw ResourceDomainException::notFound();
            }
            if ($entry->status !== 'offered') {
                throw ResourceDomainException::conflict('Wpis nie ma aktywnej oferty.');
            }
            $before = (array) $entry;
            DB::table('calendar_waitlist_entries')->where('organization_id', $membership['organization_id'])->where('id', $entryId)
                ->update(['status' => 'rejected', 'assigned_slot_id' => null, 'assigned_by_membership_id' => null,
                    'assigned_at' => null, 'offer_expires_at' => null, 'closed_at' => now(), 'updated_at' => now()]);
            $after = (array) DB::table('calendar_waitlist_entries')->where('organization_id', $membership['organization_id'])
                ->where('id', $entryId)->first();
            $this->event($membership, $entryId, 'rejected', $before, $after, $request);

            return response()->json($this->entryWithConsentEvidence($membership['organization_id'], $entryId));
        });
    }

    public function close(Request $request, string $entryId): JsonResponse
    {
        $membership = $this->membership($request);

        return DB::transaction(function () use ($membership, $entryId, $request): JsonResponse {
            $entry = DB::table('calendar_waitlist_entries')->where('organization_id', $membership['organization_id'])->where('id', $entryId)->lockForUpdate()->first();
            if ($entry === null) {
                abort(404);
            }
            if (in_array($entry->status, ['waiting', 'offered'], true) === false) {
                throw ValidationException::withMessages(['status' => ['Zgłoszenie jest już zamknięte.']]);
            }
            $before = (array) $entry;
            DB::table('calendar_waitlist_entries')->where('id', $entryId)->update([
                'status' => 'cancelled', 'assigned_slot_id' => null, 'assigned_by_membership_id' => null,
                'assigned_at' => null, 'offer_expires_at' => null, 'closed_at' => now(), 'updated_at' => now(),
            ]);
            $after = (array) DB::table('calendar_waitlist_entries')->where('id', $entryId)->first();
            $this->event($membership, $entryId, 'cancelled', $before, $after, $request);

            return response()->json($this->entryWithConsentEvidence($membership['organization_id'], $entryId));
        });
    }

    /**
     * Persist lazy expiry whenever the office reads the queue or cancelled-lesson candidates.
     *
     * @param  array{id:string,organization_id:string,user_id:string,status:string,is_owner:bool,version:int,authorization_version:int}  $membership
     */
    private function expireCancelledLessonOffers(array $membership, Request $request): void
    {
        DB::transaction(function () use ($membership, $request): void {
            $offers = DB::table('calendar_cancelled_lesson_offers')
                ->where('organization_id', $membership['organization_id'])
                ->where('status', 'offered')
                ->where('expires_at', '<=', now())
                ->lockForUpdate()
                ->get();
            foreach ($offers as $offer) {
                DB::table('calendar_cancelled_lesson_offers')->where('id', $offer->id)->update([
                    'status' => 'expired',
                    'responded_by_membership_id' => $membership['id'],
                    'responded_at' => now(),
                    'updated_at' => now(),
                ]);
                $this->event($membership, (string) $offer->waitlist_entry_id, 'lesson_offer_expired', (array) $offer, ['status' => 'expired'], $request);
            }
        });
    }

    public function settings(Request $request): JsonResponse
    {
        $membership = $this->membership($request);

        return response()->json(['offer_ttl_minutes' => $this->offerTtlMinutes($membership['organization_id'])]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $membership = $this->membership($request);
        $input = $this->validate($request, ['offer_ttl_minutes' => ['required', 'integer', 'min:15', 'max:1440']]);
        $now = now();
        DB::table('calendar_waitlist_settings')->updateOrInsert(
            ['organization_id' => $membership['organization_id']],
            ['offer_ttl_minutes' => (int) $input['offer_ttl_minutes'], 'updated_by_membership_id' => $membership['id'],
                'created_at' => $now, 'updated_at' => $now],
        );

        return response()->json(['offer_ttl_minutes' => (int) $input['offer_ttl_minutes']]);
    }

    private function offerTtlMinutes(string $organizationId): int
    {
        $ttl = DB::table('calendar_waitlist_settings')->where('organization_id', $organizationId)->value('offer_ttl_minutes');

        return $ttl === null ? 120 : (int) $ttl;
    }

    private function validatePreferences(string $organizationId, string $categoryId, ?string $instructorId, ?string $vehicleId): void
    {
        if ($instructorId !== null && ! DB::table('staff_profiles as staff')
            ->join('staff_type_assignments as st', 'st.staff_profile_id', '=', 'staff.id')
            ->join('staff_category_assignments as sc', 'sc.staff_profile_id', '=', 'staff.id')
            ->where('staff.organization_id', $organizationId)->where('staff.id', $instructorId)
            ->whereNull('staff.archived_at')->where('st.staff_type_code', 'Instructor')
            ->where('sc.driving_category_id', $categoryId)->exists()) {
            throw ValidationException::withMessages(['preferred_instructor_id' => ['Wybrany instruktor nie prowadzi aktywnej kategorii kursu w tej organizacji.']]);
        }
        if ($vehicleId !== null && ! DB::table('vehicles as v')
            ->join('vehicle_category_assignments as vc', 'vc.vehicle_id', '=', 'v.id')
            ->where('v.organization_id', $organizationId)->where('v.id', $vehicleId)
            ->whereNull('v.archived_at')->where('vc.driving_category_id', $categoryId)->exists()) {
            throw ValidationException::withMessages(['preferred_vehicle_id' => ['Wybrany pojazd nie obsługuje aktywnej kategorii kursu w tej organizacji.']]);
        }
    }

    private function applyEntryPreferences(Builder $query, object $entry): Builder
    {
        $preferences = (array) $entry;
        $instructorId = $preferences['preferred_instructor_id'] ?? null;
        $vehicleId = $preferences['preferred_vehicle_id'] ?? null;

        if ($instructorId !== null) {
            $query->where('availability_slots.instructor_id', $instructorId);
        }
        if ($vehicleId !== null) {
            $query->where('availability_slots.vehicle_id', $vehicleId);
        }

        return $query;
    }

    /** @param  array{id:string,organization_id:string,user_id:string,status:string,is_owner:bool,version:int,authorization_version:int}  $membership */
    private function expireWaitlistOffers(array $membership, Request $request): void
    {
        DB::transaction(function () use ($membership, $request): void {
            $entries = DB::table('calendar_waitlist_entries')
                ->where('organization_id', $membership['organization_id'])
                ->where('status', 'offered')
                ->where('offer_expires_at', '<=', now())
                ->lockForUpdate()->get();
            foreach ($entries as $entry) {
                $before = (array) $entry;
                DB::table('calendar_waitlist_entries')->where('organization_id', $membership['organization_id'])
                    ->where('id', $entry->id)->update([
                        'status' => 'waiting', 'assigned_slot_id' => null, 'assigned_by_membership_id' => null,
                        'assigned_at' => null, 'offer_expires_at' => null, 'updated_at' => now(),
                    ]);
                $after = (array) DB::table('calendar_waitlist_entries')->where('organization_id', $membership['organization_id'])
                    ->where('id', $entry->id)->first();
                $this->event($membership, (string) $entry->id, 'expired', $before, [...$after, 'expired_offer_at' => $entry->offer_expires_at], $request);
            }
        });
    }

    private function activeCourseCategory(string $organizationId, string $studentId): string
    {
        $courses = DB::table('course_enrollments')
            ->where('organization_id', $organizationId)
            ->where('student_id', $studentId)
            ->whereNull('completed_at')
            ->whereNull('interrupted_at')
            ->whereNull('cancelled_at')
            ->lockForUpdate()
            ->get(['driving_category_id']);
        $course = $courses->first();
        if ($courses->count() !== 1 || $course === null) {
            throw ValidationException::withMessages([
                'student_id' => ['Kursant musi mieć dokładnie jeden aktywny kurs z kategorią prawa jazdy.'],
            ]);
        }

        $categoryId = (string) $course->driving_category_id;
        if (DB::table('driving_categories')->where('id', $categoryId)->where('active', true)->exists() === false) {
            throw ValidationException::withMessages([
                'student_id' => ['Kategoria aktywnego kursu nie jest dostępna.'],
            ]);
        }

        return $categoryId;
    }

    private function availableSlotsQuery(string $organizationId, string $studentId, string $categoryId): Builder
    {
        $timezone = CalendarOrganizationTimezone::forOrganization($organizationId);

        return DB::table('availability_slots')
            ->where('availability_slots.organization_id', $organizationId)
            ->where('availability_slots.status', 'available')
            ->whereNull('availability_slots.booked_student_id')
            ->whereNull('availability_slots.booked_at')
            ->whereNull('availability_slots.training_session_id')
            ->whereNotNull('availability_slots.instructor_id')
            ->where('availability_slots.starts_at', '>', now())
            ->whereExists(static function ($category) use ($categoryId, $timezone): void {
                $category->selectRaw('1')
                    ->from('driving_categories')
                    ->where('driving_categories.id', $categoryId)
                    ->where('driving_categories.active', true)
                    ->whereRaw('(driving_categories.valid_from IS NULL OR driving_categories.valid_from <= (availability_slots.starts_at AT TIME ZONE ?)::date)', [$timezone])
                    ->whereRaw('(driving_categories.valid_to IS NULL OR driving_categories.valid_to >= (availability_slots.ends_at AT TIME ZONE ?)::date)', [$timezone]);
            })
            ->whereExists(static function ($instructor) use ($categoryId): void {
                $instructor->selectRaw('1')
                    ->from('staff_profiles as staff')
                    ->join('staff_type_assignments as staff_type', 'staff_type.staff_profile_id', '=', 'staff.id')
                    ->join('staff_category_assignments as staff_category', 'staff_category.staff_profile_id', '=', 'staff.id')
                    ->whereColumn('staff.organization_id', 'availability_slots.organization_id')
                    ->whereColumn('staff.id', 'availability_slots.instructor_id')
                    ->whereNull('staff.archived_at')
                    ->where('staff_type.staff_type_code', 'Instructor')
                    ->where('staff_category.driving_category_id', $categoryId);
            })
            ->where(static function ($vehicle) use ($categoryId): void {
                $vehicle->whereNull('availability_slots.vehicle_id')
                    ->orWhereExists(static function ($assignedVehicle) use ($categoryId): void {
                        $assignedVehicle->selectRaw('1')
                            ->from('vehicles')
                            ->join('vehicle_category_assignments as vehicle_category', 'vehicle_category.vehicle_id', '=', 'vehicles.id')
                            ->whereColumn('vehicles.organization_id', 'availability_slots.organization_id')
                            ->whereColumn('vehicles.id', 'availability_slots.vehicle_id')
                            ->whereNull('vehicles.archived_at')
                            ->where('vehicle_category.driving_category_id', $categoryId);
                    });
            })
            ->where(static function ($location): void {
                $location->whereNull('availability_slots.location_id')
                    ->orWhereExists(static function ($assignedLocation): void {
                        $assignedLocation->selectRaw('1')
                            ->from('locations')
                            ->whereColumn('locations.organization_id', 'availability_slots.organization_id')
                            ->whereColumn('locations.id', 'availability_slots.location_id')
                            ->whereNull('locations.archived_at');
                    });
            })
            ->whereNotExists(static function ($claims) use ($studentId): void {
                $claims->selectRaw('1')
                    ->from('calendar_resource_claims as claims')
                    ->whereColumn('claims.organization_id', 'availability_slots.organization_id')
                    ->whereRaw("tstzrange(claims.starts_at, claims.ends_at, '[)') && tstzrange(availability_slots.starts_at, availability_slots.ends_at, '[)')")
                    ->where(static function ($resources) use ($studentId): void {
                        $resources->where('claims.student_id', $studentId)
                            ->orWhereColumn('claims.instructor_id', 'availability_slots.instructor_id')
                            ->orWhereColumn('claims.vehicle_id', 'availability_slots.vehicle_id')
                            ->orWhereColumn('claims.location_id', 'availability_slots.location_id');
                    });
            });
    }

    public function placeRetentionLegalHold(Request $request, string $entryId): JsonResponse
    {
        $membership = $this->membership($request);
        $input = $this->validate($request, [
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        app(CalendarWaitlistRetentionService::class)->setLegalHold(
            $membership['organization_id'], $entryId, $membership['id'], true, $input['reason'],
        );

        return response()->json(['entry_id' => $entryId, 'legal_hold' => true]);
    }

    public function releaseRetentionLegalHold(Request $request, string $entryId): JsonResponse
    {
        $membership = $this->membership($request);

        app(CalendarWaitlistRetentionService::class)->setLegalHold(
            $membership['organization_id'], $entryId, $membership['id'], false,
        );

        return response()->json(['entry_id' => $entryId, 'legal_hold' => false]);
    }

    /** @return array{id:string,organization_id:string,user_id:string,status:string,is_owner:bool,version:int,authorization_version:int} */
    private function membership(Request $request): array
    {
        $session = $request->session()->get('auth_session_id');
        if (is_string($session) === false || Str::isUuid($session) === false) {
            throw new AuthenticationException('Authenticated application session required.');
        }
        $membership = $this->tenants->activeMembershipForSession($session);
        $this->tenants->requireOrganizationPermission($session, $membership['organization_id'], 'calendar.manage.organization');
        $this->tenants->requireOrganizationPermission($session, $membership['organization_id'], 'students.view');

        return $membership;
    }

    /**
     * @param  array<string,mixed>  $rules
     * @return array<string,mixed>
     */
    private function validate(Request $request, array $rules): array
    {
        if (array_diff(array_keys($request->all()), array_keys($rules)) !== []) {
            throw ValidationException::withMessages(['request' => ['Unknown request fields.']]);
        }

        return Validator::make($request->all(), $rules)->validate();
    }

    /**
     * @param  array<string,mixed>  $membership
     * @param  array<string,mixed>  $before
     * @param  array<string,mixed>  $after
     */
    /**
     * @return array<string, mixed>
     */
    private function entryWithConsentEvidence(string $organizationId, string $entryId): array
    {
        $entry = DB::table('calendar_waitlist_entries as w')
            ->leftJoin('calendar_waitlist_consent_evidence as ce', static function ($join): void {
                $join->on('ce.organization_id', '=', 'w.organization_id')->on('ce.waitlist_entry_id', '=', 'w.id');
            })
            ->where('w.organization_id', $organizationId)->where('w.id', $entryId)
            ->select([
                'w.*',
                'ce.evidence_type as consent_evidence_type',
                'ce.evidence_reference as consent_evidence_reference',
                'ce.text_version as consent_text_version',
                'ce.event_at as consented_at',
            ])->first();
        if ($entry === null) {
            throw new \LogicException('Waitlist entry disappeared while constructing its API response.');
        }

        return (array) $entry;
    }

    /**
     * @param  array{id:string,organization_id:string,user_id:string,status:string,is_owner:bool,version:int,authorization_version:int}  $membership
     * @param  array<string,mixed>  $before
     * @param  array<string,mixed>  $after
     */
    private function event(array $membership, string $entryId, string $type, array $before, array $after, Request $request): void
    {
        // Contact identifiers and free-text notes are not copied into the 36-month audit stream.
        $before = array_diff_key($before, array_flip(['student_id', 'course_enrollment_id', 'note']));
        $after = array_diff_key($after, array_flip(['student_id', 'course_enrollment_id', 'note']));
        DB::table('calendar_waitlist_events')->insert([
            'id' => (string) Str::uuid7(), 'organization_id' => $membership['organization_id'],
            'waitlist_entry_id' => $entryId, 'actor_membership_id' => $membership['id'],
            'event_type' => $type, 'before_state' => json_encode($before, JSON_THROW_ON_ERROR),
            'after_state' => json_encode($after, JSON_THROW_ON_ERROR),
            'request_id' => (string) ($request->attributes->get('request_id') ?? Str::uuid7()), 'occurred_at' => now(),
        ]);
    }
}
