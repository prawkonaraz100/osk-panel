# 493. Kalendarz — ponowne porównanie dostępności po zmianie kryteriów

## Problem

The resource availability comparison runs one read-only request per selected instructor or vehicle. When an operator changed any comparison criterion while those reads were still pending, the component correctly invalidated their result sequence and cleared the displayed results, but it left the shared `loading` flag set. The superseded request's `finally` block intentionally could not clear that flag because its sequence was stale. The compare action then remained disabled indefinitely.

## Correction

- Changing any comparison criterion increments the request sequence, clears prior results and releases the loading state.
- A new comparison can start immediately using the latest criteria, even while superseded reads are still in flight.
- The existing sequence guard prevents late responses from an older comparison from replacing the newer results.
- Existing per-resource errors and retry-only-failed behavior remain unchanged.

## Acceptance

Chromium creates two synthetic published slots, starts a two-resource comparison with deliberately delayed responses, changes the requested duration, and immediately starts a new comparison. The new comparison returns zero matching slots; after the older responses arrive, the displayed zero-result state must remain unchanged.

## Boundaries

Read-only UI concurrency correction using the existing `GET /api/v1/availability-slots` requests. No new endpoint, migration, permission, grant, role, reservation, resource claim, automatic scheduling, notification, provider, payment, production/demo deployment or OSK activation. No SMS/e-mail/push. CRM remains **NIE WYDAWAĆ**; A17 remains **OPEN**; A21 remains **BLOCKED_EXTERNAL_EVIDENCE**.

Full Implementation CI and API Contract Gate must both succeed on the same final head SHA before merge.
