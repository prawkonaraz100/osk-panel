<?php

namespace App\Modules\CalendarTraining;

use App\Modules\ResourcesCore\ResourceDomainException;
use App\Support\OrganizationLocalDateTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class RecurringDrivingLessonSeriesService
{
    public function __construct(
        private readonly TrainingSessionService $training,
        private readonly TrainingSessionScopeAuthorizer $scopeAuthorizer,
    ) {}

    /** @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function create(string $sessionId, array $input, string $requestId): array
    {
        $this->assertSchemaReady();
        $membership = $this->scopeAuthorizer->membership($sessionId);
        $organizationId = $membership['organization_id'];
        $zone = CalendarOrganizationTimezone::forOrganization($organizationId);
        try {
            $startUtc = OrganizationLocalDateTime::toUtc($input['starts_at'], $zone);
            $endUtc = OrganizationLocalDateTime::toUtc($input['ends_at'], $zone);
            $start = CarbonImmutable::parse((string) $startUtc)->setTimezone($zone);
            $end = CarbonImmutable::parse((string) $endUtc)->setTimezone($zone);
        } catch (\Throwable) {
            throw ResourceDomainException::rule('Recurring lesson dates must be valid date-time values.');
        }

        $weeks = (int) $input['weeks'];
        $weekdays = array_values(array_unique($input['weekdays'] ?? [$start->isoWeekday()]));
        sort($weekdays);
        $duration = (int) $start->diffInMinutes($end);
        if ($weeks < 2 || $weeks > 12 || $weekdays === []
            || array_filter($weekdays, static fn (int $day): bool => $day < 1 || $day > 7) !== []
            || ! in_array($start->isoWeekday(), $weekdays, true)
            || $start >= $end || $start->toDateString() !== $end->toDateString()
            || $duration < 15 || $duration > 240) {
            throw ResourceDomainException::rule('A recurring series requires 2–12 weeks, selected weekdays including the first date, and lessons lasting 15–240 minutes.');
        }

        return DB::transaction(function () use ($sessionId, $membership, $organizationId, $input, $requestId, $start, $end, $weeks, $weekdays, $duration, $zone): array {
            DB::table('organizations')->where('id', $organizationId)->lockForUpdate()->firstOrFail();
            $seriesId = (string) Str::uuid7();
            $now = now();
            DB::table('recurring_driving_lesson_series')->insert([
                'id' => $seriesId,
                'organization_id' => $organizationId,
                'course_enrollment_id' => $input['course_enrollment_id'],
                'weeks' => $weeks,
                'weekdays' => json_encode($weekdays, JSON_THROW_ON_ERROR),
                'timezone' => $zone,
                'local_start_time' => $start->format('H:i:s'),
                'duration_minutes' => $duration,
                'instructor_id' => $input['instructor_id'],
                'vehicle_id' => $input['vehicle_id'] ?? null,
                'location_id' => $input['location_id'] ?? null,
                'display_name' => $input['display_name'] ?? null,
                'status' => 'active',
                'version' => 1,
                'created_by_membership_id' => $membership['id'],
                'updated_by_membership_id' => $membership['id'],
                'created_by_user_id' => $membership['user_id'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $created = [];
            $firstWeek = $start->startOfWeek(CarbonImmutable::MONDAY);
            for ($week = 0; $week < $weeks; $week++) {
                foreach ($weekdays as $weekday) {
                    $date = $firstWeek->addWeeks($week)->addDays($weekday - 1);
                    if ($date->toDateString() < $start->toDateString()) {
                        continue;
                    }
                    $occurrenceStart = $date->setTime($start->hour, $start->minute, $start->second);
                    $occurrenceEnd = $date->setTime($end->hour, $end->minute, $end->second);
                    if (! OrganizationLocalDateTime::isUniqueLocalMinute($occurrenceStart, $zone)
                        || ! OrganizationLocalDateTime::isUniqueLocalMinute($occurrenceEnd, $zone)
                        || (int) $occurrenceStart->diffInMinutes($occurrenceEnd) !== $duration) {
                        throw ResourceDomainException::rule('A weekly occurrence falls on an invalid local time or daylight-saving boundary; schedule that date separately.');
                    }

                    $lesson = $this->training->create($sessionId, $input['course_enrollment_id'], [
                        'session_type' => 'practical',
                        'starts_at' => $occurrenceStart->toIso8601String(),
                        'ends_at' => $occurrenceEnd->toIso8601String(),
                        'instructor_id' => $input['instructor_id'],
                        'vehicle_id' => $input['vehicle_id'] ?? null,
                        'location_id' => $input['location_id'] ?? null,
                        'display_name' => $input['display_name'] ?? null,
                    ], $requestId);
                    DB::table('recurring_driving_lesson_series_occurrences')->insert([
                        'organization_id' => $organizationId,
                        'series_id' => $seriesId,
                        'course_enrollment_id' => $input['course_enrollment_id'],
                        'training_session_id' => $lesson['id'],
                        'occurrence_date' => $date->toDateString(),
                        'created_at' => $now,
                    ]);
                    $created[] = $lesson;
                    $this->recordEvent($organizationId, $seriesId, (string) $lesson['id'], $membership, 'occurrence_created', $requestId, null, [
                        'starts_at' => $lesson['starts_at'],
                        'ends_at' => $lesson['ends_at'],
                        'version' => $lesson['version'],
                    ], null);
                }
            }

            $this->recordEvent($organizationId, $seriesId, null, $membership, 'series_created', $requestId, null, [
                'occurrence_count' => count($created),
                'weeks' => $weeks,
                'weekdays' => $weekdays,
            ], null);

            return [
                'series_id' => $seriesId,
                'series_version' => 1,
                'created' => $created,
                'weeks' => $weeks,
            ];
        });
    }

    /** @return list<array<string,mixed>> */
    public function list(string $sessionId): array
    {
        $this->assertSchemaReady();
        $membership = $this->scopeAuthorizer->membership($sessionId);
        $rows = DB::table('recurring_driving_lesson_series')
            ->where('organization_id', $membership['organization_id'])
            ->orderByDesc('created_at')
            ->limit(100)
            ->get();
        $result = [];
        foreach ($rows as $row) {
            $series = $this->presentSeries($row);
            $occurrences = $this->occurrenceRows($membership['organization_id'], (string) $row->id);
            if ($occurrences === []) {
                continue;
            }
            $visible = true;
            foreach ($occurrences as $occurrence) {
                try {
                    $this->scopeAuthorizer->requireSessionTarget($sessionId, 'training_sessions.view', (string) $occurrence->training_session_id);
                } catch (ResourceDomainException) {
                    $visible = false;
                    break;
                }
            }
            if ($visible) {
                $series['occurrence_count'] = count($occurrences);
                $series['planned_future_count'] = count(array_filter($occurrences, fn ($item): bool => $this->editable((object) $item)));
                $result[] = $series;
            }
        }

        return $result;
    }

    /** @return array<string,mixed> */
    public function show(string $sessionId, string $seriesId): array
    {
        $this->assertSchemaReady();
        $membership = $this->scopeAuthorizer->membership($sessionId);
        $series = $this->seriesRow($membership['organization_id'], $seriesId);
        $occurrences = $this->occurrenceRows($membership['organization_id'], $seriesId);
        foreach ($occurrences as $occurrence) {
            $this->scopeAuthorizer->requireSessionTarget($sessionId, 'training_sessions.view', (string) $occurrence->training_session_id);
        }

        return $this->presentSeries($series) + ['occurrences' => array_map(fn ($row): array => $this->presentOccurrence($row), $occurrences)];
    }

    /** @param list<array<string,mixed>> $updates
     * @return array<string,mixed>
     */
    public function preview(string $sessionId, string $seriesId, string $operation, array $updates, ?string $reason = null): array
    {
        $this->assertSchemaReady();
        $this->assertSelection($updates);
        $membership = $this->scopeAuthorizer->membership($sessionId);
        $series = $this->seriesRow($membership['organization_id'], $seriesId);
        $results = [];
        foreach ($updates as $update) {
            $row = $this->linkedSession($membership['organization_id'], $seriesId, (string) $update['training_session_id']);
            $result = [
                'training_session_id' => (string) $row->id,
                'current_version' => (int) $row->version,
                'expected_version' => (int) $update['version'],
                'before' => [
                    'starts_at' => (string) $row->starts_at, 'ends_at' => (string) $row->ends_at, 'status' => (string) $row->status,
                    'instructor_id' => (string) $row->instructor_id, 'vehicle_id' => $row->vehicle_id === null ? null : (string) $row->vehicle_id,
                    'location_id' => $row->location_id === null ? null : (string) $row->location_id,
                ],
                'eligible' => false,
                'conflicts' => [],
                'document_checks' => ['blocked' => false, 'blockers' => [], 'warnings' => []],
                'reason' => null,
            ];
            if (! $this->editable($row)) {
                $result['reason'] = $this->immutableReason($row);
                $result['message'] = 'Only future planned occurrences without attendance, credits or terminal lifecycle may be changed.';
                $results[] = $result;

                continue;
            }
            if ((int) $row->version !== (int) $update['version']) {
                $result['reason'] = 'stale_version';
                $results[] = $result;

                continue;
            }
            if ($operation === 'reschedule') {
                try {
                    $check = $this->training->preflightUpdate(
                        $sessionId,
                        (string) $row->id,
                        (string) $update['starts_at'],
                        (string) $update['ends_at'],
                        (string) $update['instructor_id'],
                        $update['vehicle_id'] ?? null,
                        $update['location_id'] ?? null,
                    );
                    $result['eligible'] = (bool) $check->available;
                    $result['conflicts'] = $check->conflicts;
                    $result['document_checks'] = $check->document_checks;
                } catch (ResourceDomainException $exception) {
                    if ($exception->httpStatus !== 409) {
                        throw $exception;
                    }
                    $result['reason'] = 'course_or_domain_state_conflict';
                    $result['message'] = $exception->getMessage();
                }
                $result['after'] = [
                    'starts_at' => (string) $update['starts_at'],
                    'ends_at' => (string) $update['ends_at'],
                    'instructor_id' => (string) $update['instructor_id'],
                    'vehicle_id' => $update['vehicle_id'] ?? null,
                    'location_id' => $update['location_id'] ?? null,
                ];
                if (! $result['eligible'] && $result['reason'] === null) {
                    $result['reason'] = 'resource_or_document_conflict';
                }
            } else {
                $this->scopeAuthorizer->requireSessionTarget($sessionId, 'training_sessions.cancel', (string) $row->id);
                $credits = DB::table('training_hour_ledger_entries')->where('organization_id', $membership['organization_id'])
                    ->where('training_session_id', $row->id)->where('entry_type', 'credit')->exists();
                $result['eligible'] = ! $credits;
                $result['reason'] = $credits ? 'credited_session_cannot_be_cancelled' : null;
                $result['after'] = ['status' => 'cancelled', 'reason' => $reason];
            }
            $results[] = $result;
        }

        return [
            'series_id' => $seriesId,
            'series_version' => (int) $series->version,
            'operation' => $operation,
            'requested_count' => count($updates),
            'eligible_count' => count(array_filter($results, static fn (array $row): bool => $row['eligible'])),
            'blocked_count' => count(array_filter($results, static fn (array $row): bool => ! $row['eligible'])),
            'can_confirm' => $results !== [] && count(array_filter($results, static fn (array $row): bool => ! $row['eligible'])) === 0,
            'results' => $results,
        ];
    }

    /** @param list<array<string,mixed>> $updates
     * @return array<string,mixed>
     */
    public function reschedule(string $sessionId, string $seriesId, int $expectedSeriesVersion, array $updates, string $requestId): array
    {
        $this->assertSchemaReady();
        $this->assertSelection($updates);
        $membership = $this->scopeAuthorizer->membership($sessionId);
        usort($updates, static fn (array $left, array $right): int => strcmp((string) $left['training_session_id'], (string) $right['training_session_id']));

        return DB::transaction(function () use ($sessionId, $seriesId, $expectedSeriesVersion, $updates, $requestId, $membership): array {
            DB::table('organizations')->where('id', $membership['organization_id'])->lockForUpdate()->firstOrFail();
            $series = $this->seriesRow($membership['organization_id'], $seriesId, true);
            $this->assertSeriesVersion($series, $expectedSeriesVersion, $membership['organization_id'], $seriesId, $updates);
            DB::table('course_enrollments')->where('organization_id', $membership['organization_id'])->where('id', $series->course_enrollment_id)->lockForUpdate()->firstOrFail();
            $this->lockAndValidateSelection($sessionId, $membership['organization_id'], $seriesId, $updates, 'reschedule');
            $results = [];
            foreach ($updates as $update) {
                $before = $this->linkedSession($membership['organization_id'], $seriesId, (string) $update['training_session_id'], true);
                $this->assertEditableVersion($before, (int) $update['version']);
                try {
                    $after = $this->training->update($sessionId, (string) $before->id, [
                        'starts_at' => (string) $update['starts_at'],
                        'ends_at' => (string) $update['ends_at'],
                        'instructor_id' => (string) $update['instructor_id'],
                        'vehicle_id' => $update['vehicle_id'] ?? null,
                        'location_id' => $update['location_id'] ?? null,
                    ], $requestId, '"v'.(int) $update['version'].'"', false);
                } catch (ResourceDomainException $exception) {
                    if ($exception->httpStatus === 409) {
                        throw new RecurringLessonSeriesConflictException(
                            $this->atomicConflictResults($membership['organization_id'], $updates, (string) $before->id, $exception->getMessage()),
                            $exception->getMessage(),
                        );
                    }
                    throw $exception;
                }
                $this->recordEvent($membership['organization_id'], $seriesId, (string) $before->id, $membership, 'occurrence_rescheduled', $requestId, null, [
                    'starts_at' => $after['starts_at'], 'ends_at' => $after['ends_at'], 'version' => $after['version'],
                ], [
                    'starts_at' => (string) $before->starts_at, 'ends_at' => (string) $before->ends_at, 'version' => (int) $before->version,
                ]);
                $results[] = $after;
            }
            DB::table('recurring_driving_lesson_series')->where('organization_id', $membership['organization_id'])->where('id', $seriesId)
                ->update(['version' => (int) $series->version + 1, 'updated_by_membership_id' => $membership['id'], 'updated_at' => now()]);
            $this->recordEvent($membership['organization_id'], $seriesId, null, $membership, 'series_rescheduled', $requestId, null, [
                'updated_count' => count($results), 'series_version' => (int) $series->version + 1,
            ], ['series_version' => (int) $series->version]);

            return ['series_id' => $seriesId, 'series_version' => (int) $series->version + 1, 'updated_count' => count($results), 'updated' => $results];
        });
    }

    /** @param list<array<string,mixed>> $updates
     * @return array<string,mixed>
     */
    public function cancelOccurrences(string $sessionId, string $seriesId, int $expectedSeriesVersion, array $updates, string $reason, string $requestId): array
    {
        $this->assertSchemaReady();
        $this->assertSelection($updates);
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 1000) {
            throw ResourceDomainException::rule('A non-empty cancellation reason of at most 1000 characters is required.');
        }
        $membership = $this->scopeAuthorizer->membership($sessionId);
        usort($updates, static fn (array $left, array $right): int => strcmp((string) $left['training_session_id'], (string) $right['training_session_id']));

        return DB::transaction(function () use ($sessionId, $seriesId, $expectedSeriesVersion, $updates, $reason, $requestId, $membership): array {
            DB::table('organizations')->where('id', $membership['organization_id'])->lockForUpdate()->firstOrFail();
            $series = $this->seriesRow($membership['organization_id'], $seriesId, true);
            $this->assertSeriesVersion($series, $expectedSeriesVersion, $membership['organization_id'], $seriesId, $updates);
            DB::table('course_enrollments')->where('organization_id', $membership['organization_id'])->where('id', $series->course_enrollment_id)->lockForUpdate()->firstOrFail();
            $this->lockAndValidateSelection($sessionId, $membership['organization_id'], $seriesId, $updates, 'cancel');
            $results = [];
            foreach ($updates as $update) {
                $before = $this->linkedSession($membership['organization_id'], $seriesId, (string) $update['training_session_id'], true);
                $this->assertEditableVersion($before, (int) $update['version']);
                try {
                    $after = $this->training->cancel($sessionId, (string) $before->id, $reason, $requestId, false);
                } catch (ResourceDomainException $exception) {
                    if ($exception->httpStatus === 409) {
                        throw new RecurringLessonSeriesConflictException(
                            $this->atomicConflictResults($membership['organization_id'], $updates, (string) $before->id, $exception->getMessage()),
                            $exception->getMessage(),
                        );
                    }
                    throw $exception;
                }
                $this->recordEvent($membership['organization_id'], $seriesId, (string) $before->id, $membership, 'occurrence_cancelled', $requestId, $reason, [
                    'status' => 'cancelled', 'version' => $after['version'],
                ], ['status' => (string) $before->status, 'version' => (int) $before->version]);
                $results[] = $after;
            }
            DB::table('recurring_driving_lesson_series')->where('organization_id', $membership['organization_id'])->where('id', $seriesId)
                ->update(['version' => (int) $series->version + 1, 'updated_by_membership_id' => $membership['id'], 'updated_at' => now()]);
            $this->recordEvent($membership['organization_id'], $seriesId, null, $membership, 'series_occurrences_cancelled', $requestId, $reason, [
                'cancelled_count' => count($results), 'series_version' => (int) $series->version + 1,
            ], ['series_version' => (int) $series->version]);

            return ['series_id' => $seriesId, 'series_version' => (int) $series->version + 1, 'cancelled_count' => count($results), 'cancelled' => $results];
        });
    }

    private function assertSchemaReady(): void
    {
        foreach (['recurring_driving_lesson_series', 'recurring_driving_lesson_series_occurrences', 'recurring_driving_lesson_series_events'] as $table) {
            if (! Schema::hasTable($table)) {
                throw ResourceDomainException::conflict('Recurring driving lesson series are unavailable until the controlled Stage-5 migration is applied.');
            }
        }
    }

    /** @return list<\stdClass> */
    private function occurrenceRows(string $organizationId, string $seriesId): array
    {
        return array_values(DB::table('recurring_driving_lesson_series_occurrences as o')
            ->join('training_sessions as ts', function ($join): void {
                $join->on('ts.id', '=', 'o.training_session_id')->on('ts.organization_id', '=', 'o.organization_id');
            })
            ->where('o.organization_id', $organizationId)->where('o.series_id', $seriesId)
            ->select(['o.training_session_id as training_session_id', 'o.occurrence_date', 'ts.*'])
            ->orderBy('o.occurrence_date')->orderBy('ts.starts_at')
            ->get()->all());
    }

    private function seriesRow(string $organizationId, string $seriesId, bool $lock = false): \stdClass
    {
        $query = DB::table('recurring_driving_lesson_series')->where('organization_id', $organizationId)->where('id', $seriesId);
        if ($lock) {
            $query->lockForUpdate();
        }
        $row = $query->first();
        if ($row === null) {
            throw ResourceDomainException::notFound();
        }

        return $row;
    }

    private function linkedSession(string $organizationId, string $seriesId, string $trainingSessionId, bool $lock = false): \stdClass
    {
        $query = DB::table('recurring_driving_lesson_series_occurrences as o')
            ->join('training_sessions as ts', function ($join): void {
                $join->on('ts.id', '=', 'o.training_session_id')->on('ts.organization_id', '=', 'o.organization_id');
            })
            ->where('o.organization_id', $organizationId)->where('o.series_id', $seriesId)->where('ts.id', $trainingSessionId)
            ->select(['ts.*', 'o.training_session_id as training_session_id', 'o.occurrence_date']);
        if ($lock) {
            $query->lockForUpdate();
        }
        $row = $query->first();
        if ($row === null) {
            throw ResourceDomainException::notFound();
        }

        return $row;
    }

    private function editable(\stdClass $row): bool
    {
        if ((string) $row->status !== 'planned' || CarbonImmutable::parse((string) $row->starts_at)->lessThanOrEqualTo(now())) {
            return false;
        }

        if (DB::table('training_session_attendance')->where('organization_id', $row->organization_id)
            ->where('training_session_id', $row->id)->exists()) {
            return false;
        }

        return ! $this->hasCredit($row);
    }

    private function hasCredit(\stdClass $row): bool
    {
        return DB::table('training_hour_ledger_entries')->where('organization_id', $row->organization_id)
            ->where('training_session_id', $row->id)->where('entry_type', 'credit')->exists();
    }

    private function immutableReason(\stdClass $row): string
    {
        if ((string) $row->status !== 'planned') {
            return 'terminal_or_completed';
        }
        if (CarbonImmutable::parse((string) $row->starts_at)->lessThanOrEqualTo(now())) {
            return 'past_occurrence';
        }
        if (DB::table('training_session_attendance')->where('organization_id', $row->organization_id)->where('training_session_id', $row->id)->exists()) {
            return 'attendance_already_recorded';
        }

        return $this->hasCredit($row) ? 'credited_occurrence' : 'occurrence_not_mutable';
    }

    private function assertEditableVersion(\stdClass $row, int $version): void
    {
        if (! $this->editable($row)) {
            throw ResourceDomainException::conflict('Only future planned occurrences without attendance or terminal lifecycle may be changed.');
        }
        if ((int) $row->version !== $version) {
            throw ResourceDomainException::conflict('A recurring lesson occurrence changed since preview.');
        }
    }

    /** @param list<array<string,mixed>> $updates */
    private function assertSeriesVersion(\stdClass $series, int $expected, string $organizationId, string $seriesId, array $updates): void
    {
        if ((int) $series->version === $expected) {
            return;
        }
        $results = [];
        foreach ($updates as $update) {
            $row = $this->linkedSession($organizationId, $seriesId, (string) $update['training_session_id']);
            $results[] = [
                'training_session_id' => (string) $row->id,
                'current_version' => (int) $row->version,
                'expected_version' => (int) $update['version'],
                'eligible' => false,
                'reason' => 'stale_series_version',
                'conflicts' => [],
                'document_checks' => ['blocked' => false, 'blockers' => [], 'warnings' => []],
            ];
        }
        throw new RecurringLessonSeriesConflictException($results, 'The recurring lesson series changed since preview.');
    }

    /**
     * @param  list<array<string,mixed>>  $updates
     */
    private function assertSelection(array $updates): void
    {
        if ($updates === [] || count($updates) > 24) {
            throw ResourceDomainException::rule('Select between 1 and 24 series occurrences.');
        }

        $seen = [];
        foreach ($updates as $update) {
            $id = $update['training_session_id'] ?? null;
            $version = $update['version'] ?? null;
            if (! is_string($id) || ! Str::isUuid($id) || ! is_int($version) || $version < 1) {
                throw ResourceDomainException::rule('Every selected occurrence requires a UUID and a positive version.');
            }
            if (isset($seen[$id])) {
                throw ResourceDomainException::rule('A series occurrence may appear only once.');
            }
            $seen[$id] = true;
        }
    }

    /** @param list<array<string,mixed>> $updates */
    private function lockAndValidateSelection(string $sessionId, string $organizationId, string $seriesId, array $updates, string $operation): void
    {
        if ($updates === [] || count($updates) > 24) {
            throw ResourceDomainException::rule('Select between 1 and 24 series occurrences.');
        }
        usort($updates, static fn (array $left, array $right): int => strcmp((string) $left['training_session_id'], (string) $right['training_session_id']));
        $ids = array_column($updates, 'training_session_id');
        if (count(array_unique($ids)) !== count($ids)) {
            throw ResourceDomainException::rule('A series occurrence may appear only once.');
        }
        $results = [];
        foreach ($updates as $update) {
            $row = $this->linkedSession($organizationId, $seriesId, (string) $update['training_session_id'], true);
            $this->scopeAuthorizer->requireSessionTarget($sessionId, $operation === 'cancel' ? 'training_sessions.cancel' : 'training_sessions.edit', (string) $row->id);
            $result = [
                'training_session_id' => (string) $row->id,
                'current_version' => (int) $row->version,
                'expected_version' => (int) $update['version'],
                'eligible' => false,
                'reason' => null,
                'conflicts' => [],
                'document_checks' => ['blocked' => false, 'blockers' => [], 'warnings' => []],
            ];
            if (! $this->editable($row)) {
                $result['reason'] = $this->immutableReason($row);
            } elseif ((int) $row->version !== (int) $update['version']) {
                $result['reason'] = 'stale_version';
            } elseif ($operation === 'reschedule') {
                try {
                    $check = $this->training->preflightUpdate($sessionId, (string) $row->id, (string) $update['starts_at'], (string) $update['ends_at'],
                        (string) $update['instructor_id'], $update['vehicle_id'] ?? null, $update['location_id'] ?? null);
                    $result['eligible'] = (bool) $check->available;
                    $result['conflicts'] = $check->conflicts;
                    $result['document_checks'] = $check->document_checks;
                    if (! $result['eligible']) {
                        $result['reason'] = 'resource_or_document_conflict';
                    }
                } catch (ResourceDomainException $exception) {
                    if ($exception->httpStatus !== 409) {
                        throw $exception;
                    }
                    $result['reason'] = 'course_or_domain_state_conflict';
                    $result['message'] = $exception->getMessage();
                }
            } else {
                $credits = DB::table('training_hour_ledger_entries')->where('organization_id', $organizationId)
                    ->where('training_session_id', $row->id)->where('entry_type', 'credit')->exists();
                $result['eligible'] = ! $credits;
                if ($credits) {
                    $result['reason'] = 'credited_occurrence';
                }
            }
            $results[] = $result;
        }
        if (array_filter($results, static fn (array $result): bool => ! $result['eligible']) !== []) {
            throw new RecurringLessonSeriesConflictException($results, 'At least one selected occurrence is stale, immutable or blocked; no occurrence was changed.');
        }
    }

    /** @param list<array<string,mixed>> $updates
     * @return list<array<string,mixed>>
     */
    private function atomicConflictResults(string $organizationId, array $updates, string $failedId, string $message): array
    {
        $results = [];
        foreach ($updates as $update) {
            $id = (string) $update['training_session_id'];
            $row = DB::table('training_sessions')->where('organization_id', $organizationId)->where('id', $id)->first(['version']);
            $results[] = [
                'training_session_id' => $id,
                'current_version' => $id === $failedId ? (int) ($row->version ?? $update['version']) : (int) $update['version'],
                'expected_version' => (int) $update['version'],
                'eligible' => false,
                'reason' => $id === $failedId ? 'revalidation_conflict' : 'rolled_back_with_series',
                'message' => $id === $failedId ? $message : 'This occurrence was not committed because the selected series operation rolled back atomically.',
                'conflicts' => [],
                'document_checks' => ['blocked' => false, 'blockers' => [], 'warnings' => []],
            ];
        }

        return $results;
    }

    /** @param array{id:string,organization_id:string,user_id:string} $membership
     * @param  array<string,mixed>|null  $after
     * @param  array<string,mixed>|null  $before
     */
    private function recordEvent(string $organizationId, string $seriesId, ?string $trainingSessionId, array $membership, string $eventType, string $requestId, ?string $reason, ?array $after, ?array $before): void
    {
        DB::table('recurring_driving_lesson_series_events')->insert([
            'id' => (string) Str::uuid7(), 'organization_id' => $organizationId, 'series_id' => $seriesId,
            'training_session_id' => $trainingSessionId, 'actor_membership_id' => $membership['id'],
            'actor_user_id' => $membership['user_id'], 'event_type' => $eventType, 'request_id' => $requestId,
            'reason' => $reason, 'before_state' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'after_state' => $after === null ? null : json_encode($after, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }

    /** @return array<string,mixed> */
    private function presentSeries(\stdClass $row): array
    {
        $student = DB::table('course_enrollments as c')
            ->join('students as s', function ($join): void {
                $join->on('s.id', '=', 'c.student_id')->on('s.organization_id', '=', 'c.organization_id');
            })
            ->join('driving_categories as d', 'd.id', '=', 'c.driving_category_id')
            ->where('c.organization_id', $row->organization_id)->where('c.id', $row->course_enrollment_id)
            ->first(['s.first_name', 's.last_name', 'd.code as driving_category_code']);

        return [
            'id' => (string) $row->id, 'course_enrollment_id' => (string) $row->course_enrollment_id,
            'student_name' => $student === null ? null : trim((string) $student->first_name.' '.(string) $student->last_name),
            'driving_category_code' => $student === null ? null : (string) $student->driving_category_code,
            'weeks' => (int) $row->weeks, 'weekdays' => json_decode((string) $row->weekdays, true) ?: [],
            'timezone' => (string) $row->timezone, 'local_start_time' => (string) $row->local_start_time,
            'duration_minutes' => (int) $row->duration_minutes, 'instructor_id' => (string) $row->instructor_id,
            'vehicle_id' => $row->vehicle_id === null ? null : (string) $row->vehicle_id,
            'location_id' => $row->location_id === null ? null : (string) $row->location_id,
            'display_name' => $row->display_name === null ? null : (string) $row->display_name,
            'status' => (string) $row->status, 'version' => (int) $row->version,
            'created_at' => (string) $row->created_at, 'updated_at' => (string) $row->updated_at,
        ];
    }

    /** @return array<string,mixed> */
    private function presentOccurrence(\stdClass $row): array
    {
        $editable = $this->editable($row);
        $reason = $editable ? null : $this->immutableReason($row);

        return [
            'training_session_id' => (string) $row->id, 'occurrence_date' => (string) $row->occurrence_date,
            'starts_at' => (string) $row->starts_at, 'ends_at' => (string) $row->ends_at,
            'instructor_id' => (string) $row->instructor_id, 'vehicle_id' => $row->vehicle_id === null ? null : (string) $row->vehicle_id,
            'location_id' => $row->location_id === null ? null : (string) $row->location_id,
            'status' => (string) $row->status, 'version' => (int) $row->version, 'editable' => $editable, 'immutable_reason' => $reason,
        ];
    }
}
