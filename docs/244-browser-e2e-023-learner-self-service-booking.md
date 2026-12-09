# BROWSER-E2E-023 — learner self-service booking lifecycle

Status: CANDIDATE. Branch `e2e/learner-booking-golden-path-001`. This slice adds one real-browser golden path for the learner-facing booking workspace `/moje-jazdy`.

## Scenario

1. Register a fresh synthetic OSK owner through the public registration UI and authenticate through the real login UI.
2. A guarded local-only CLI fixture uses the newly created owner's active session and existing domain services to create one synthetic student, one category-B instructor, one course enrollment, one independent learner login, one future availability slot and its published learner offer. The fixture writes no business rows directly; it refuses to run outside the isolated loopback PostgreSQL browser runtime with both sample-data and learner-booking flags enabled.
3. Sign in as the learner using the separate learner credentials and open `/moje-jazdy`.
4. Verify the course and published offer appear from the real API, book through the visible confirmation dialog, and assert the exact `If-Match` version, UUID idempotency key, server receipt and persisted booking history.
5. Reload and verify the booking remains exactly once in the server-backed history and the offer is no longer available.
6. Cancel through the visible learner action, assert the version transition and cancellation response, reload, and verify the terminal cancelled history remains present with no formal training session created.

## Trust boundaries

- No mocked API responses, intercepted requests, cookie/session impersonation, or direct database writes to business tables.
- The owner is registered by the real UI. The fixture uses domain services under that exact owner's active authenticated session to establish deterministic prerequisite data; the learner then authenticates through the real login UI.
- The learner uses an independent learning account, not the OSK owner account.
- The test runs only against the isolated local PostgreSQL browser harness. It does not enable learner booking in production, alter production data, or invoke PKK/PWPW/payment providers.
- Existing domain tests remain authoritative for cross-tenant isolation, stale-version rejection, transaction rollback, idempotent replay, resource claims and concurrency. This browser slice does not claim two-learner race coverage, rescheduling, waitlist, notifications, or complete administrator availability-management coverage.
- No application runtime, migration, API contract, CI workflow or deployment changes.

## Acceptance

Candidate acceptance requires exact-head PR CI and post-merge `main` CI, including PostgreSQL, Chromium, contracts/traceability, backend/frontend quality, secret scan and release-artifact generation. A green test is evidence for this one learner UI path, not production readiness.

CI note: browser-only schema diagnostics are retained in the isolated run artifact when the learner booking history projection reports unavailable.
