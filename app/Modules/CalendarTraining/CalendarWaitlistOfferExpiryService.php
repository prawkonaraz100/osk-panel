<?php

namespace App\Modules\CalendarTraining;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class CalendarWaitlistOfferExpiryService
{
    private const SYSTEM_ACTOR = 'calendar_waitlist_expiry';

    /**
     * Expire both offer types without requiring an HTTP request. Ordinary
     * offers retain their original position, so they re-enter the same FIFO
     * order. Each row is locked and transitioned only while still offered.
     *
     * @return array{ordinary_expired:int,cancelled_lesson_expired:int,processed:int}
     */
    public function expire(int $limit = 100): array
    {
        if ($limit < 1 || $limit > 500) {
            throw new InvalidArgumentException('Waitlist expiry limit must be between 1 and 500.');
        }

        $now = now();
        $ordinaryOrganizations = DB::table('calendar_waitlist_entries')
            ->where('status', 'offered')->where('offer_expires_at', '<=', $now)
            ->distinct()->pluck('organization_id')->all();
        $cancelledOrganizations = DB::table('calendar_cancelled_lesson_offers')
            ->where('status', 'offered')->where('expires_at', '<=', $now)
            ->distinct()->pluck('organization_id')->all();
        $organizations = array_values(array_unique(array_merge($ordinaryOrganizations, $cancelledOrganizations)));

        $ordinaryExpired = 0;
        $cancelledExpired = 0;
        $remaining = $limit;

        foreach ($organizations as $organizationId) {
            if ($remaining <= 0) {
                break;
            }

            $counts = DB::transaction(function () use ($organizationId, $now, $remaining): array {
                $ordinaryLimit = max(1, intdiv($remaining + 1, 2));
                $ordinary = $this->expireOrdinaryOffers($organizationId, $now, $ordinaryLimit);
                $left = $remaining - $ordinary;

                $cancelled = $left > 0
                    ? $this->expireCancelledLessonOffers($organizationId, $now, $left)
                    : 0;
                $left -= $cancelled;

                if ($left > 0) {
                    $ordinary += $this->expireOrdinaryOffers($organizationId, $now, $left);
                }

                return ['ordinary' => $ordinary, 'cancelled' => $cancelled];
            }, 1);

            $ordinaryExpired += $counts['ordinary'];
            $cancelledExpired += $counts['cancelled'];
            $remaining -= $counts['ordinary'] + $counts['cancelled'];
        }

        return [
            'ordinary_expired' => $ordinaryExpired,
            'cancelled_lesson_expired' => $cancelledExpired,
            'processed' => $ordinaryExpired + $cancelledExpired,
        ];
    }

    private function expireOrdinaryOffers(string $organizationId, mixed $now, int $limit): int
    {
        if ($limit < 1) {
            return 0;
        }

        $entries = DB::table('calendar_waitlist_entries')
            ->where('organization_id', $organizationId)
            ->where('status', 'offered')->where('offer_expires_at', '<=', $now)
            ->orderBy('offer_expires_at')->orderBy('position')->orderBy('id')
            ->limit($limit)->lockForUpdate()->get();
        $expired = 0;

        foreach ($entries as $entry) {
            $before = array_diff_key((array) $entry, array_flip(['student_id', 'course_enrollment_id', 'note']));
            $changed = DB::table('calendar_waitlist_entries')
                ->where('organization_id', $organizationId)->where('id', $entry->id)
                ->where('status', 'offered')->where('offer_expires_at', '<=', $now)
                ->update([
                    'status' => 'waiting', 'assigned_slot_id' => null,
                    'assigned_by_membership_id' => null, 'assigned_at' => null,
                    'offer_expires_at' => null, 'updated_at' => $now,
                ]);
            if ($changed !== 1) {
                continue;
            }

            $after = array_diff_key((array) DB::table('calendar_waitlist_entries')
                ->where('organization_id', $organizationId)->where('id', $entry->id)->first(), array_flip(['student_id', 'course_enrollment_id', 'note']));
            DB::table('calendar_waitlist_events')->insert([
                'id' => (string) Str::uuid7(), 'organization_id' => $organizationId,
                'waitlist_entry_id' => $entry->id, 'actor_kind' => 'system',
                'actor_membership_id' => null, 'actor_system_key' => self::SYSTEM_ACTOR,
                'event_type' => 'expired',
                'before_state' => json_encode($before, JSON_THROW_ON_ERROR),
                'after_state' => json_encode([...$after, 'expired_offer_at' => $entry->offer_expires_at], JSON_THROW_ON_ERROR),
                'request_id' => 'scheduler:calendar-waitlist-expiry', 'occurred_at' => $now,
            ]);
            $expired++;
        }

        return $expired;
    }

    private function expireCancelledLessonOffers(string $organizationId, mixed $now, int $limit): int
    {
        if ($limit < 1) {
            return 0;
        }

        $offers = DB::table('calendar_cancelled_lesson_offers')
            ->where('organization_id', $organizationId)
            ->where('status', 'offered')->where('expires_at', '<=', $now)
            ->orderBy('expires_at')->orderBy('id')
            ->limit($limit)->lockForUpdate()->get();
        $expired = 0;

        foreach ($offers as $offer) {
            $changed = DB::table('calendar_cancelled_lesson_offers')
                ->where('organization_id', $organizationId)->where('id', $offer->id)
                ->where('status', 'offered')->where('expires_at', '<=', $now)
                ->update([
                    'status' => 'expired', 'responded_by_membership_id' => null,
                    'responded_actor_kind' => 'system', 'responded_system_key' => self::SYSTEM_ACTOR,
                    'responded_at' => $now, 'updated_at' => $now,
                ]);
            if ($changed !== 1) {
                continue;
            }

            DB::table('calendar_waitlist_events')->insert([
                'id' => (string) Str::uuid7(), 'organization_id' => $organizationId,
                'waitlist_entry_id' => $offer->waitlist_entry_id, 'actor_kind' => 'system',
                'actor_membership_id' => null, 'actor_system_key' => self::SYSTEM_ACTOR,
                'event_type' => 'lesson_offer_expired',
                'before_state' => json_encode(array_diff_key((array) $offer, array_flip(['student_id', 'course_enrollment_id'])), JSON_THROW_ON_ERROR),
                'after_state' => json_encode([
                    'id' => $offer->id, 'status' => 'expired',
                    'responded_at' => $now->toIso8601String(),
                    'responded_actor_kind' => 'system', 'responded_system_key' => self::SYSTEM_ACTOR,
                ], JSON_THROW_ON_ERROR),
                'request_id' => 'scheduler:calendar-waitlist-expiry', 'occurred_at' => $now,
            ]);
            $expired++;
        }

        return $expired;
    }
}
