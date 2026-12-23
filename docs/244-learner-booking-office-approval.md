# Learner driving-slot requests with office approval

Status: implementation in progress on `feat/learner-booking-office-approval`. This document defines the next learner-booking slice; it does not activate the feature or grant permissions.

## Product decision

A learner submits a request for one explicitly published slot within one of their own active courses. A request is not a booking and does not create a training session, resource claim, attendance, training-hour credit, or financial entry. The office makes the final decision.

The organization-level `learner_booking.enabled` opt-in remains default-off and owner/admin controlled; the global `LEARNER_BOOKING_ENABLED` environment setting remains an emergency kill switch (TRUE by default, not an activation switch). No OSK is enabled by this change. New office review capability is default-deny and must be granted explicitly through the existing permission governance. Never trust organization, student, course, staff, instructor, vehicle, or location identifiers supplied by the learner as authority.

## Request lifecycle

- `pending`: learner request created; no resource is reserved.
- `approved`: office approved after a fresh atomic validation; the selected slot is booked and its existing resource claims/course binding/lifecycle/audit are committed in the same transaction.
- `rejected`: office declined with a required reason; no resource mutation.
- `withdrawn`: learner withdrew their own pending request; no resource mutation.
- `conflict`: office attempted approval but fresh validation found the slot unavailable or any instructor, vehicle, location/yard, student, course, publication, version, or eligibility conflict. The decision is durable and auditable; no partial booking/claim is allowed.

Only `pending` may transition to `approved`, `rejected`, or `withdrawn`; an approval conflict transitions to `conflict`. Terminal states are immutable. Decisions are versioned and idempotent. A repeated command returns only the original safe receipt after re-authorizing the current actor and target; changed payload with the same idempotency key is rejected.

## Security and tenancy

- Learner identity/course scope is re-derived from the dedicated authenticated learner session on every read and write, including idempotency replay. Learner may submit only for an active course returned by the existing scope authorizer and an exact current published offer for that course.
- Office queue and decision endpoints require an active staff membership in the same organization plus a dedicated permission such as `calendar.review_learner_booking_requests`; no implicit owner/admin bypass unless the existing permission model explicitly resolves it. New permission is not seeded as a grant.
- Same-tenant and cross-tenant IDOR, staff-vs-learner context, revoked session, disabled organization, stale publication/version, and replay identity must fail closed without leaking records.
- Office approval locks organization, learner/student/course, target slot and shared resource claims in the canonical lock order; revalidates current publication, exact slot version, course eligibility, active instructor category, vehicle and location/yard eligibility, and non-overlap for instructor, vehicle, location and learner. It reuses `ScheduleClaimService`, existing lifecycle, audit/outbox and course-binding behavior rather than creating a parallel booking path.
- Pending requests do not reserve the slot. Competing pending requests may exist; only one approval can win the serialized resource/slot transaction. Other requests remain pending until explicitly rejected or resolved as conflict by an office decision.
- All transitions write immutable request history and organization-scoped audit attribution. No notification delivery/projector, SMS, e-mail, push, paid provider, or external integration is part of this package.

## API and UI scope

- Learner: list own requests in the selected course; submit a request against `publication_id`, `slot_id`, and exact `If-Match` version with UUID `Idempotency-Key`; withdraw own pending request; see explicit status and decision reason/timestamps.
- Office: bounded/filterable pending queue scoped to active organization; inspect safe request details; approve or reject with exact request version and idempotency key; rejection requires a reason. Approval response distinguishes approved from conflict and never reports success if the booking transaction did not commit.
- Learner UI: clear pending/approved/rejected/withdrawn/conflict states, loading/empty/error/retry, safe stale-offer refresh, no double submit.
- Office UI: queue count, filters, request detail, approve/reject confirmation, required rejection reason, stale/conflict feedback and audit/history view.
- Do not silently retain the existing immediate-book action as an alternate learner path once request/approval flow is enabled. Existing staff publication and formalization remain unchanged.

## Persistence and migration

Use an isolated, reviewed controlled migration plan consistent with the repository's Stage-5 migration governance. Persist request identity, organization, learner/student, course enrollment, exact publication/slot/version snapshot, lifecycle status, requester, decision actor, reason, idempotency identity, timestamps and immutable transition history. Enforce same-tenant foreign keys, unique/idempotent command constraints and immutable terminal history at the database boundary. Do not edit historical migration plans or run production/demo migrations. No destructive down migration.

## Required verification

- PostgreSQL feature tests: learner own-course authorization; other-student and cross-tenant denial; disabled organization/global kill switch; default-deny office permission; request idempotency and payload mismatch; immutable state transitions; required rejection reason; learner-only withdrawal; stale publication/version; concurrent approvals for one slot; instructor/vehicle/location/student overlap; rollback leaves no slot mutation, claim, binding, audit or partial history; approval creates exactly one booking/course binding and no training-hour credit.
- Chromium E2E: real learner submits and withdraws request; office queue sees only own organization; authorized office approves/rejects; learner sees resulting state; stale/conflict retry; responsive and keyboard behavior; disabled OSK and unauthorized office remain blocked.
- Backend Pint/PHPStan, frontend lint/typecheck/build, Implementation CI, browser-e2e, PostgreSQL runtime, API Contract Gate, secret scan and traceability all remain required. Never weaken, skip, or relabel a gate.
- Draft remains until the complete current-head CI and API Contract Gate are green. No production/demo deployment. Sales CRM remains NOT RELEASED.


## Rozszerzenie przestrzeni biura — filtry i historia decyzji

Panel biura udostępnia filtr po istniejących statusach wniosków (pending, approved, rejected, withdrawn, conflict, all) oraz liczniki statusów dla aktywnej organizacji. Każda pozycja prezentuje chronologiczną, append-only historię przejść wraz z wersją, rodzajem aktora, powodem i czasem. Projekcja historii jest ograniczona do aktora z istniejącym learner_booking_requests.review; nie ujawnia identyfikatorów aktorów ani danych osobowych kursanta. Nie powstaje nowy endpoint ani grant. Decyzja zatwierdzenia wymaga jawnego potwierdzenia; zatwierdzenie nadal rewaliduje slot i zasoby atomowo po stronie serwera.

Test Chromium obejmuje licznik i filtr statusów, odczyt historii utworzenia, zatwierdzenie przez UI oraz ponowny odczyt historii z zapisem aktora biura. API contract opisuje agregaty statusów i pola historii. CRM pozostaje **NIE WYDAWAĆ**; A21 pozostaje BLOCKED_EXTERNAL_EVIDENCE.


## Browser acceptance follow-up — withdrawal and rejection

The real-browser suite now exercises both remaining terminal paths in the same isolated OSK/course workflow:

- the learner submits a pending request, explicitly withdraws it, sees the `withdrawn` state, and can still see the unchanged published offer;
- the learner submits a new request for that still-published slot; the authorized office reviewer rejects it through the real queue after supplying the required reason; the queue shows the rejected state, reason and immutable two-event history; the learner sees the same decision.

The browser test verifies the exact withdraw/reject POST routes and successful responses. It adds no booking, claim, training session, permission, grant, activation, notification or provider behavior. The backend feature suite remains responsible for idempotent replay, immutable terminal state and resource/transaction invariants.

## Browser acceptance follow-up — stale publication recovery and mobile keyboard access

The learner request flow now preserves a stale-slot response after it refreshes the schedule projection. A version conflict (409/412/428) clears the pending command, reloads the current offers, and keeps the actionable explanation visible so the learner knows to refresh and choose again; it does not silently retry with a new idempotency key or create a request.

The Chromium acceptance scenario runs at 320 CSS pixels, tabs to the request action, checks its visible focus indicator, submits the request by keyboard, receives a stale-version response, verifies the explanation remains visible after the read refresh, and explicitly refreshes the current offer list. The response is simulated at the browser boundary to exercise the client recovery state; PostgreSQL LearnerBookingScopeCoreTest remains authoritative for stale publication/version rejection, conflict decisions, idempotency, and atomic resource revalidation.

The fixture exposes only synthetic student/instructor identifiers needed by browser acceptance. It remains restricted to the isolated local PostgreSQL browser runtime. No production school is enabled; the per-OSK opt-in remains default-off, the global environment setting remains an emergency kill switch, and office review remains explicit/default-deny. No notification or external provider is introduced.
