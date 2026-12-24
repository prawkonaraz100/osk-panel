<?php

namespace App\Modules\CalendarTraining;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

final class CalendarWaitlistRetentionService
{
    private const SYSTEM_ACTOR = 'calendar_waitlist_retention';

    private const LOCK_KEY = 78136415920427;

    public function setLegalHold(string $organizationId, string $entryId, string $membershipId, bool $enabled, ?string $reason = null): void
    {
        if ($enabled && (trim((string) $reason) === '' || mb_strlen((string) $reason) > 1000)) {
            throw new InvalidArgumentException('A nonblank legal-hold reason of at most 1000 characters is required.');
        }

        DB::transaction(function () use ($organizationId, $entryId, $membershipId, $enabled, $reason): void {
            $actor = DB::table('organization_memberships')
                ->where('id', $membershipId)->where('organization_id', $organizationId)->exists();
            if (! $actor) {
                throw new LogicException('Legal hold actor must be a membership of the entry organization.');
            }

            $entry = DB::table('calendar_waitlist_entries')
                ->where('organization_id', $organizationId)->where('id', $entryId)
                ->lockForUpdate()->first();
            if ($entry === null) {
                throw new LogicException('Waitlist entry is not available in the requested organization.');
            }
            if ((bool) $entry->retention_legal_hold === $enabled) {
                return;
            }

            $now = now();
            DB::table('calendar_waitlist_entries')
                ->where('organization_id', $organizationId)->where('id', $entryId)
                ->update($enabled ? [
                    'retention_legal_hold' => true,
                    'retention_legal_hold_reason' => trim((string) $reason),
                    'retention_legal_hold_set_at' => $now,
                    'retention_legal_hold_set_by_membership_id' => $membershipId,
                    'retention_legal_hold_cleared_at' => null,
                    'updated_at' => $now,
                ] : [
                    'retention_legal_hold' => false,
                    'retention_legal_hold_reason' => null,
                    'retention_legal_hold_set_at' => null,
                    'retention_legal_hold_set_by_membership_id' => null,
                    'retention_legal_hold_cleared_at' => $now,
                    'updated_at' => $now,
                ]);

            DB::table('calendar_waitlist_events')->insert([
                'id' => (string) Str::uuid7(), 'organization_id' => $organizationId,
                'waitlist_entry_id' => $entryId, 'actor_kind' => 'organization_membership',
                'actor_membership_id' => $membershipId, 'actor_system_key' => null,
                'event_type' => $enabled ? 'retention_hold_placed' : 'retention_hold_released',
                'before_state' => json_encode(['legal_hold' => (bool) $entry->retention_legal_hold], JSON_THROW_ON_ERROR),
                'after_state' => json_encode([
                    'legal_hold' => $enabled,
                    'reason' => $enabled ? trim((string) $reason) : $entry->retention_legal_hold_reason,
                    'changed_at' => $now->toIso8601String(),
                ], JSON_THROW_ON_ERROR),
                'request_id' => 'retention:legal-hold:'.Str::uuid7(), 'occurred_at' => $now,
            ]);
        }, 1);
    }

    /**
     * @return array{candidate_count:int,skipped_hold_count:int}
     */
    public function preview(string $dataClass, mixed $cutoff, ?string $organizationId): array
    {
        $query = $this->candidateQuery($dataClass, $cutoff, $organizationId);
        $held = $this->heldQuery($dataClass, $cutoff, $organizationId)->count();

        return ['candidate_count' => $query->count(), 'skipped_hold_count' => $held];
    }

    /**
     * @return array{candidate_count:int,redacted_count:int,skipped_hold_count:int,result:string}
     */
    public function execute(
        string $dataClass,
        string $policyVersion,
        string $reason,
        ?string $organizationId,
        mixed $cutoff,
        mixed $startedAt,
        int $maxRows,
    ): array {
        if (! in_array($dataClass, ['calendar_waitlist_contact', 'calendar_waitlist_consent_evidence', 'calendar_waitlist_audit_evidence'], true)) {
            throw new InvalidArgumentException('Unsupported calendar waitlist retention class.');
        }

        return DB::transaction(function () use ($dataClass, $policyVersion, $reason, $organizationId, $cutoff, $startedAt, $maxRows): array {
            $lock = DB::selectOne('select pg_try_advisory_xact_lock(?) as acquired', [self::LOCK_KEY]);
            if (! in_array($lock?->acquired, [true, 1, '1', 't', 'true'], true)) {
                throw new LogicException('Another calendar waitlist retention executor holds the PostgreSQL advisory lock.');
            }
            DB::statement("SET LOCAL app.retention_executor = 'on'");

            $query = $this->candidateQuery($dataClass, $cutoff, $organizationId);
            $candidateCount = (clone $query)->count();
            $skippedHoldCount = $this->heldQuery($dataClass, $cutoff, $organizationId)->count();

            if ($candidateCount > $maxRows) {
                $this->insertRun($policyVersion, $dataClass, $cutoff, $organizationId, $reason, $candidateCount, 0, $skippedHoldCount, $startedAt, now(), 'partial_requires_review');

                return ['candidate_count' => $candidateCount, 'redacted_count' => 0, 'skipped_hold_count' => $skippedHoldCount, 'result' => 'partial_requires_review'];
            }

            if ($dataClass === 'calendar_waitlist_contact') {
                $orderColumn = 'w.id';
            } elseif ($dataClass === 'calendar_waitlist_consent_evidence') {
                $orderColumn = 'ce.id';
            } else {
                $orderColumn = 'e.id';
            }
            $rows = $query->orderBy($orderColumn)->lockForUpdate()->get();
            if ($rows->count() !== $candidateCount || $rows->count() > $maxRows) {
                throw new LogicException('Waitlist retention candidate set changed after row locking.');
            }

            $redacted = 0;
            foreach ($rows as $row) {
                if ($dataClass === 'calendar_waitlist_contact') {
                    $changed = DB::table('calendar_waitlist_entries')
                        ->where('organization_id', $row->organization_id)->where('id', $row->id)
                        ->whereNull('contact_anonymized_at')->where('retention_legal_hold', false)
                        ->whereNotNull('student_id')
                        ->update([
                            'student_id' => null, 'note' => null,
                            'contact_anonymized_at' => DB::raw('clock_timestamp()'), 'updated_at' => now(),
                        ]);
                    if ($changed !== 1) {
                        throw new LogicException('Waitlist contact retention lost its locked candidate.');
                    }
                    $offerRows = DB::table('calendar_cancelled_lesson_offers')
                        ->where('organization_id', $row->organization_id)
                        ->where('waitlist_entry_id', $row->id)
                        ->whereNotNull('student_id')->lockForUpdate()->get(['id']);
                    foreach ($offerRows as $offerRow) {
                        $offerChanged = DB::table('calendar_cancelled_lesson_offers')
                            ->where('organization_id', $row->organization_id)->where('id', $offerRow->id)
                            ->whereNotNull('student_id')->update([
                                'student_id' => null, 'course_enrollment_id' => null, 'updated_at' => now(),
                            ]);
                        if ($offerChanged !== 1) {
                            throw new LogicException('Cancelled lesson offer contact retention lost its locked candidate.');
                        }
                    }
                    $entryId = (string) $row->id;
                    $orgId = (string) $row->organization_id;
                    $eventType = 'contact_anonymized';
                    $before = ['student_reference_present' => true, 'note_present' => $row->note !== null, 'cancelled_offer_contact_rows' => $offerRows->count()];
                    $after = ['student_reference_present' => false, 'note_present' => false, 'cancelled_offer_contact_rows_redacted' => $offerRows->count(), 'contact_anonymized_at' => now()->toIso8601String()];
                } elseif ($dataClass === 'calendar_waitlist_consent_evidence') {
                    $changed = DB::table('calendar_waitlist_consent_evidence')
                        ->where('organization_id', $row->organization_id)->where('id', $row->id)
                        ->whereNull('redacted_at')
                        ->whereExists(function ($entry): void {
                            $entry->selectRaw('1')->from('calendar_waitlist_entries as w')
                                ->whereColumn('w.organization_id', 'calendar_waitlist_consent_evidence.organization_id')
                                ->whereColumn('w.id', 'calendar_waitlist_consent_evidence.waitlist_entry_id')
                                ->where('w.retention_legal_hold', false);
                        })
                        ->update([
                            'evidence_type' => 'redacted', 'evidence_reference' => null,
                            'text_version' => null, 'captured_by_membership_id' => null,
                            'redacted_at' => DB::raw('clock_timestamp()'), 'updated_at' => now(),
                        ]);
                    if ($changed !== 1) {
                        throw new LogicException('Waitlist consent evidence retention lost its locked candidate.');
                    }
                    $entryId = (string) $row->waitlist_entry_id;
                    $orgId = (string) $row->organization_id;
                    $eventType = 'consent_evidence_anonymized';
                    $before = ['evidence_type' => $row->evidence_type, 'event_at' => (string) $row->event_at];
                    $after = ['evidence_type' => 'redacted', 'redacted_at' => now()->toIso8601String()];
                } else {
                    $changed = DB::table('calendar_waitlist_events')
                        ->where('organization_id', $row->organization_id)->where('id', $row->id)
                        ->whereNull('redacted_at')
                        ->whereExists(function ($entry): void {
                            $entry->selectRaw('1')->from('calendar_waitlist_entries as w')
                                ->whereColumn('w.organization_id', 'calendar_waitlist_events.organization_id')
                                ->whereColumn('w.id', 'calendar_waitlist_events.waitlist_entry_id')
                                ->where('w.retention_legal_hold', false);
                        })
                        ->update([
                            'actor_kind' => 'redacted', 'actor_membership_id' => null, 'actor_system_key' => null,
                            'before_state' => json_encode(['redacted' => true], JSON_THROW_ON_ERROR),
                            'after_state' => json_encode(['redacted' => true], JSON_THROW_ON_ERROR),
                            'redacted_at' => DB::raw('clock_timestamp()'),
                        ]);
                    if ($changed !== 1) {
                        throw new LogicException('Waitlist audit evidence retention lost its locked candidate.');
                    }
                    $entryId = (string) $row->waitlist_entry_id;
                    $orgId = (string) $row->organization_id;
                    $eventType = 'audit_evidence_redacted';
                    $before = ['redacted_event_id' => $row->id, 'event_type' => $row->event_type];
                    $after = ['redacted' => true];
                }

                if ($dataClass !== 'calendar_waitlist_audit_evidence') {
                    DB::table('calendar_waitlist_events')->insert([
                        'id' => (string) Str::uuid7(), 'organization_id' => $orgId,
                        'waitlist_entry_id' => $entryId, 'actor_kind' => 'system',
                        'actor_membership_id' => null, 'actor_system_key' => self::SYSTEM_ACTOR,
                        'event_type' => $eventType,
                        'before_state' => json_encode($before, JSON_THROW_ON_ERROR),
                        'after_state' => json_encode($after, JSON_THROW_ON_ERROR),
                        'request_id' => 'retention:calendar-waitlist', 'occurred_at' => now(),
                    ]);
                }
                $redacted++;
            }

            $this->insertRun($policyVersion, $dataClass, $cutoff, $organizationId, $reason, $candidateCount, $redacted, $skippedHoldCount, $startedAt, now(), 'completed');

            return ['candidate_count' => $candidateCount, 'redacted_count' => $redacted, 'skipped_hold_count' => $skippedHoldCount, 'result' => 'completed'];
        }, 1);
    }

    private function candidateQuery(string $dataClass, mixed $cutoff, ?string $organizationId): Builder
    {
        if ($dataClass === 'calendar_waitlist_contact') {
            $query = DB::table('calendar_waitlist_entries as w')
                ->whereIn('w.status', ['accepted', 'rejected', 'fulfilled', 'cancelled', 'expired'])
                ->whereNotNull('w.closed_at')->where('w.closed_at', '<=', $cutoff)
                ->whereNotNull('w.student_id')->whereNull('w.contact_anonymized_at')
                ->where('w.retention_legal_hold', false)
                ->whereNotExists(function ($relationship) use ($cutoff): void {
                    $relationship->selectRaw('1')->from('course_enrollments as ce')
                        ->whereColumn('ce.organization_id', 'w.organization_id')
                        ->whereColumn('ce.student_id', 'w.student_id')
                        ->where(function ($terminal) use ($cutoff): void {
                            $terminal->where(function ($active): void {
                                $active->whereNull('ce.completed_at')->whereNull('ce.interrupted_at')->whereNull('ce.cancelled_at');
                            })->orWhere('ce.completed_at', '>', $cutoff)
                                ->orWhere('ce.interrupted_at', '>', $cutoff)
                                ->orWhere('ce.cancelled_at', '>', $cutoff);
                        });
                })
                ->whereNotExists(function ($offer): void {
                    $offer->selectRaw('1')->from('calendar_cancelled_lesson_offers as clo')
                        ->whereColumn('clo.organization_id', 'w.organization_id')
                        ->whereColumn('clo.waitlist_entry_id', 'w.id')->where('clo.status', 'offered');
                });
            if ($organizationId !== null) {
                $query->where('w.organization_id', $organizationId);
            }

            return $query->select(['w.id', 'w.organization_id', 'w.student_id', 'w.note']);
        }

        if ($dataClass === 'calendar_waitlist_consent_evidence') {
            $query = DB::table('calendar_waitlist_consent_evidence as ce')
                ->join('calendar_waitlist_entries as w', function ($join): void {
                    $join->on('w.organization_id', '=', 'ce.organization_id')->on('w.id', '=', 'ce.waitlist_entry_id');
                })
                ->whereNull('ce.redacted_at')->where('ce.event_at', '<=', $cutoff)
                ->where('w.retention_legal_hold', false);
            if ($organizationId !== null) {
                $query->where('ce.organization_id', $organizationId);
            }

            return $query->select(['ce.id', 'ce.organization_id', 'ce.waitlist_entry_id', 'ce.evidence_type', 'ce.event_at']);
        }

        if ($dataClass === 'calendar_waitlist_audit_evidence') {
            $query = DB::table('calendar_waitlist_events as e')
                ->join('calendar_waitlist_entries as w', function ($join): void {
                    $join->on('w.organization_id', '=', 'e.organization_id')->on('w.id', '=', 'e.waitlist_entry_id');
                })
                ->whereNull('e.redacted_at')->where('e.occurred_at', '<=', $cutoff)
                ->where('w.retention_legal_hold', false);
            if ($organizationId !== null) {
                $query->where('e.organization_id', $organizationId);
            }

            return $query->select(['e.id', 'e.organization_id', 'e.waitlist_entry_id', 'e.event_type']);
        }

        throw new InvalidArgumentException('Unsupported calendar waitlist retention class.');
    }

    private function heldQuery(string $dataClass, mixed $cutoff, ?string $organizationId): Builder
    {
        if ($dataClass === 'calendar_waitlist_contact') {
            $query = DB::table('calendar_waitlist_entries as w')
                ->whereIn('w.status', ['accepted', 'rejected', 'fulfilled', 'cancelled', 'expired'])
                ->whereNotNull('w.closed_at')->where('w.closed_at', '<=', $cutoff)
                ->whereNotNull('w.student_id')->whereNull('w.contact_anonymized_at')
                ->where('w.retention_legal_hold', true)
                ->whereNotExists(function ($relationship) use ($cutoff): void {
                    $relationship->selectRaw('1')->from('course_enrollments as ce')
                        ->whereColumn('ce.organization_id', 'w.organization_id')
                        ->whereColumn('ce.student_id', 'w.student_id')
                        ->where(function ($terminal) use ($cutoff): void {
                            $terminal->where(function ($active): void {
                                $active->whereNull('ce.completed_at')->whereNull('ce.interrupted_at')->whereNull('ce.cancelled_at');
                            })->orWhere('ce.completed_at', '>', $cutoff)
                                ->orWhere('ce.interrupted_at', '>', $cutoff)
                                ->orWhere('ce.cancelled_at', '>', $cutoff);
                        });
                })
                ->whereNotExists(function ($offer): void {
                    $offer->selectRaw('1')->from('calendar_cancelled_lesson_offers as clo')
                        ->whereColumn('clo.organization_id', 'w.organization_id')
                        ->whereColumn('clo.waitlist_entry_id', 'w.id')->where('clo.status', 'offered');
                });
            if ($organizationId !== null) {
                $query->where('w.organization_id', $organizationId);
            }

            return $query;
        }

        $query = DB::table('calendar_waitlist_consent_evidence as ce')
            ->join('calendar_waitlist_entries as w', function ($join): void {
                $join->on('w.organization_id', '=', 'ce.organization_id')->on('w.id', '=', 'ce.waitlist_entry_id');
            })
            ->whereNull('ce.redacted_at')->where('ce.event_at', '<=', $cutoff)
            ->where('w.retention_legal_hold', true);
        if ($organizationId !== null) {
            $query->where('ce.organization_id', $organizationId);
        }

        if ($dataClass === 'calendar_waitlist_audit_evidence') {
            $query = DB::table('calendar_waitlist_events as e')
                ->join('calendar_waitlist_entries as w', function ($join): void {
                    $join->on('w.organization_id', '=', 'e.organization_id')->on('w.id', '=', 'e.waitlist_entry_id');
                })
                ->whereNull('e.redacted_at')->where('e.occurred_at', '<=', $cutoff)
                ->where('w.retention_legal_hold', true);
            if ($organizationId !== null) {
                $query->where('e.organization_id', $organizationId);
            }

            return $query;
        }

        return $query;
    }

    private function insertRun(string $policyVersion, string $dataClass, mixed $cutoff, ?string $organizationId, string $reason, int $candidates, int $redacted, int $held, mixed $startedAt, mixed $completedAt, string $result): void
    {
        DB::table('data_retention_execution_runs')->insert([
            'id' => (string) Str::uuid7(), 'policy_version_reference' => $policyVersion,
            'data_class' => $dataClass, 'cutoff_at' => $cutoff,
            'organization_id' => $organizationId, 'initiated_by_user_id' => null,
            'reason' => trim($reason), 'candidate_count' => $candidates,
            'deleted_or_redacted_count' => $redacted, 'skipped_hold_count' => $held,
            'started_at' => $startedAt, 'completed_at' => $completedAt, 'result' => $result,
        ]);
    }
}
