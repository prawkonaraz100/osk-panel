<?php

namespace App\Modules\CalendarTraining;

use App\Modules\IdentityTenant\TenantAuthorizer;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class CalendarWaitlistController
{
    public function __construct(private readonly TenantAuthorizer $tenants) {}

    public function index(Request $request): JsonResponse
    {
        $membership = $this->membership($request);
        $query = DB::table('calendar_waitlist_entries as w')
            ->join('students as s', function ($join): void {
                $join->on('s.id', '=', 'w.student_id')->on('s.organization_id', '=', 'w.organization_id');
            })
            ->where('w.organization_id', $membership['organization_id'])
            ->orderByRaw("CASE WHEN w.status = 'waiting' THEN 0 WHEN w.status = 'offered' THEN 1 ELSE 2 END")
            ->orderBy('w.position')->orderBy('w.created_at')->orderBy('w.id')
            ->select(['w.id','w.student_id','s.first_name','s.last_name','w.preferred_from','w.preferred_until','w.status','w.position','w.note','w.assigned_slot_id','w.created_at','w.updated_at','w.closed_at']);
        $rows = $query->limit(250)->get();

        return response()->json(['data' => $rows, 'meta' => ['limit' => 250]]);
    }

    public function store(Request $request): JsonResponse
    {
        $membership = $this->membership($request);
        $input = $this->validate($request, [
            'student_id' => ['required','uuid'],
            'preferred_from' => ['sometimes','nullable','date'],
            'preferred_until' => ['sometimes','nullable','date','after:preferred_from'],
            'note' => ['sometimes','nullable','string','max:1000'],
        ]);
        $studentExists = DB::table('students')->where('organization_id', $membership['organization_id'])->where('id', $input['student_id'])->exists();
        if (! $studentExists) {
            throw ValidationException::withMessages(['student_id' => ['Kursant nie należy do aktywnej organizacji.']]);
        }

        return DB::transaction(function () use ($membership, $input, $request): JsonResponse {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?), hashtext(?))', [$membership['organization_id'], 'calendar_waitlist_fifo']);
            $existing = DB::table('calendar_waitlist_entries')->where('organization_id', $membership['organization_id'])
                ->where('student_id', $input['student_id'])->whereIn('status', ['waiting','offered'])->exists();
            if ($existing) {
                throw ValidationException::withMessages(['student_id' => ['Kursant ma już aktywne zgłoszenie oczekujące.']]);
            }
            $position = (int) DB::table('calendar_waitlist_entries')->where('organization_id', $membership['organization_id'])->max('position') + 1;
            $id = (string) Str::uuid7();
            $now = now();
            $row = [
                'id' => $id, 'organization_id' => $membership['organization_id'], 'student_id' => $input['student_id'],
                'preferred_from' => $input['preferred_from'] ?? null, 'preferred_until' => $input['preferred_until'] ?? null,
                'status' => 'waiting', 'position' => $position, 'note' => $input['note'] ?? null,
                'assigned_slot_id' => null, 'assigned_by_membership_id' => null, 'assigned_at' => null,
                'created_by_membership_id' => $membership['id'], 'created_at' => $now, 'updated_at' => $now, 'closed_at' => null,
            ];
            DB::table('calendar_waitlist_entries')->insert($row);
            $this->event($membership, $id, 'created', [], $row, $request);
            return response()->json($row, 201);
        });
    }


    public function update(Request $request, string $entryId): JsonResponse
    {
        $membership = $this->membership($request);
        $input = $this->validate($request, [
            'student_id' => ['sometimes','required','uuid'],
            'preferred_from' => ['sometimes','nullable','date'],
            'preferred_until' => ['sometimes','nullable','date','after:preferred_from'],
            'note' => ['sometimes','nullable','string','max:1000'],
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
            if (isset($input['student_id'])) {
                $studentExists = DB::table('students')
                    ->where('organization_id', $membership['organization_id'])
                    ->where('id', $input['student_id'])->exists();
                if (! $studentExists) {
                    throw ValidationException::withMessages(['student_id' => ['Kursant nie należy do aktywnej organizacji.']]);
                }
                $duplicate = DB::table('calendar_waitlist_entries')
                    ->where('organization_id', $membership['organization_id'])
                    ->where('student_id', $input['student_id'])
                    ->where('id', '!=', $entryId)->whereIn('status', ['waiting', 'offered'])->exists();
                if ($duplicate) {
                    throw ValidationException::withMessages(['student_id' => ['Kursant ma już aktywne zgłoszenie oczekujące.']]);
                }
            }

            $before = (array) $entry;
            $changes = array_intersect_key($input, array_flip(['student_id', 'preferred_from', 'preferred_until', 'note']));
            $changes['updated_at'] = now();
            DB::table('calendar_waitlist_entries')->where('id', $entryId)->update($changes);
            $after = (array) DB::table('calendar_waitlist_entries')->where('id', $entryId)->first();
            $this->event($membership, $entryId, 'updated', $before, $after, $request);

            return response()->json($after);
        });
    }

    public function offer(Request $request, string $entryId): JsonResponse
    {
        $membership = $this->membership($request);
        $input = $this->validate($request, ['slot_id' => ['required','uuid']]);

        return DB::transaction(function () use ($membership, $input, $entryId, $request): JsonResponse {
            $entry = DB::table('calendar_waitlist_entries')->where('organization_id', $membership['organization_id'])->where('id', $entryId)->lockForUpdate()->first();
            $slot = DB::table('availability_slots')->where('organization_id', $membership['organization_id'])->where('id', $input['slot_id'])->sharedLock()->first();
            if ($entry === null || $slot === null || $entry->status !== 'waiting') {
                abort(404);
            }
            if ($slot->starts_at <= now()) {
                throw ValidationException::withMessages(['slot_id' => ['Termin musi przypadać w przyszłości.']]);
            }
            $before = (array) $entry;
            DB::table('calendar_waitlist_entries')->where('id', $entryId)->update([
                'status' => 'offered', 'assigned_slot_id' => $slot->id,
                'assigned_by_membership_id' => $membership['id'], 'assigned_at' => now(), 'updated_at' => now(),
            ]);
            $after = (array) DB::table('calendar_waitlist_entries')->where('id', $entryId)->first();
            $this->event($membership, $entryId, 'offered', $before, $after, $request);

            return response()->json(['entry' => $after, 'slot' => ['id' => $slot->id, 'starts_at' => $slot->starts_at, 'ends_at' => $slot->ends_at], 'booking_created' => false]);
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
            if (! in_array($entry->status, ['waiting','offered'], true)) {
                throw ValidationException::withMessages(['status' => ['Zgłoszenie jest już zamknięte.']]);
            }
            $before = (array) $entry;
            DB::table('calendar_waitlist_entries')->where('id', $entryId)->update([
                'status' => 'cancelled', 'assigned_slot_id' => null, 'assigned_by_membership_id' => null,
                'assigned_at' => null, 'closed_at' => now(), 'updated_at' => now(),
            ]);
            $after = (array) DB::table('calendar_waitlist_entries')->where('id', $entryId)->first();
            $this->event($membership, $entryId, 'cancelled', $before, $after, $request);

            return response()->json($after);
        });
    }

    /** @return array{id:string,organization_id:string,user_id:string,status:string,is_owner:bool,version:int,authorization_version:int} */
    private function membership(Request $request): array
    {
        $session = $request->session()->get('auth_session_id');
        if (! is_string($session) || ! Str::isUuid($session)) {
            throw new AuthenticationException('Authenticated application session required.');
        }
        $membership = $this->tenants->activeMembershipForSession($session);
        $this->tenants->requireOrganizationPermission($session, $membership['organization_id'], 'calendar.manage.organization');
        return $membership;
    }

    /** @param array<string,mixed> $rules @return array<string,mixed> */
    private function validate(Request $request, array $rules): array
    {
        if (array_diff(array_keys($request->all()), array_keys($rules)) !== []) {
            throw ValidationException::withMessages(['request' => ['Unknown request fields.']]);
        }

        return Validator::make($request->all(), $rules)->validate();
    }

    /** @param array<string,mixed> $before @param array<string,mixed> $after */
    private function event(array $membership, string $entryId, string $type, array $before, array $after, Request $request): void
    {
        DB::table('calendar_waitlist_events')->insert([
            'id' => (string) Str::uuid7(), 'organization_id' => $membership['organization_id'],
            'waitlist_entry_id' => $entryId, 'actor_membership_id' => $membership['id'],
            'event_type' => $type, 'before_state' => json_encode($before, JSON_THROW_ON_ERROR),
            'after_state' => json_encode($after, JSON_THROW_ON_ERROR),
            'request_id' => (string) ($request->attributes->get('request_id') ?? Str::uuid7()), 'occurred_at' => now(),
        ]);
    }
}
