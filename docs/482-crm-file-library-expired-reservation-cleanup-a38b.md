# 482. CRM A38B — cleanup of expired upload reservations

**Status: implementation in PR; CRM remains NIE WYDAWAĆ.** This slice closes the abandoned-reservation cleanup gap in the existing purpose-bound UploadsAssets flow. It does not add a file purpose, download endpoint, permission, storage provider, retention policy or user-facing file library.

## Problem

The existing completion endpoint rejects and removes an expired reservation only when a caller attempts completion. A client that abandons an upload leaves a pending `file_assets` row and its temporary object indefinitely. That is avoidable storage residue and leaves the reservation lifecycle incomplete.

## Behavior

- `uploads:reservations:expire` selects only non-deleted `pending` reservations older than the existing configured upload TTL.
- The batch is bounded to 1–500 rows; the scheduled invocation uses 100.
- Each candidate is re-read under a PostgreSQL row lock. Status, deletion state and expiry are checked again after acquiring the lock.
- The stored object key is validated against the exact reservation prefix, organization, purpose, parent binding shape and upload ID before deletion.
- The temporary object is deleted before the row is marked `rejected`. A storage failure leaves the row `pending` and retryable; a database failure after object deletion also leaves it pending, and a later idempotent delete can finish the transition.
- A concurrent completion either wins the row lock and leaves a ready immutable asset, or cleanup wins and the completion sees a rejected reservation. Cleanup never deletes a ready asset or an `assets/` object.
- The command reports candidate, expired and failed counts. Any failed cleanup produces a non-zero command result so operations can observe and retry it.
- A scheduler invokes the bounded command every 15 minutes with overlap protection. It sends no messages and performs no external communication.

## Acceptance

1. PostgreSQL + local S3-compatible runtime prove stale pending reservations become rejected and their temporary objects are removed.
2. Fresh pending reservations and ready immutable assets remain untouched, even when their created_at timestamp is old.
3. A storage deletion failure leaves the row pending and the object intact; a subsequent run safely completes the same cleanup.
4. The row-lock recheck prevents cleanup from racing a successful completion.
5. The key validator fails closed for malformed or cross-organization storage bindings.
6. Existing upload completion, retry, parent authorization, expiry and immutable-object tests remain unchanged.
7. Full Implementation CI and API Contract Gate must pass on the same final SHA before merge.

## Boundaries

No migration, schema change, new permission or grant, owner auto-grant, CRM activation, notes/attachments UI, arbitrary download endpoint, new purpose, paid provider, SMS/e-mail/push, production/demo deployment or PKK/PWPW work. CRM remains **NIE WYDAWAĆ**; A21 remains **BLOCKED_EXTERNAL_EVIDENCE**.
