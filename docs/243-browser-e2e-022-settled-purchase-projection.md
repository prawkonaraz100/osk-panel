# BROWSER-E2E-022 — settled purchase and fulfillment projections

Status: CANDIDATE. Refs #110. Fully verified base `b4d122b295a48a75875572d7912a20b013635805`, merged PR #138; CI #781 (47016786457) 7/7 PASS, API Contract #563 (47016786387) PASS, Chromium 21/21, PHP 391/6464, restore and release artifact PASS.

## Actual browser coverage of #110 at base

| Minimum | Browser evidence |
| --- | --- |
| Authentication/password recovery and sample Terms registration | launch-auth.spec.js, password-recovery.spec.js |
| Organization settings | organization-student-course.spec.js |
| Student, CourseEnrollment, manual local PKK | organization-student-course.spec.js, resources-calendar.spec.js |
| Atomic initial license | commerce-lifecycle.spec.js E2E-020 |
| License/exam purchase and pending history | commerce-purchase.spec.js E2E-014/015 |
| Populated dashboard after initial assignment | E2E-020; license available 2 to 1 |
| **Settled purchase history and post-fulfillment dashboard** | **MISSING**: no browser assertions for paid_processing/completed, booking date or purchased inventory |
| Representative exam and formal document | commerce-lifecycle.spec.js E2E-017; resources-calendar.spec.js E2E-019 |
| Representative authorization/error/idempotency | tenant-permissions.spec.js E2E-021, stale versions, reset, critical command replays |

## New coverage

Reuse existing real checkout helpers to create two orders (2 sample licenses, 3 sample internal exams). Verify both order rows and immutable snapshots, separate booking date, absent pay action, dashboard and real inventory reads. Transition from payment_pending (0/0 stock), to canonical settlement + pending fulfillment (0/0), to fulfilled (2 licenses/3 exams); compare exact IDs, per-item grant ordinals, ledger +1 events, no activation, no reserved or consumed exam units. Repeated navigation/reload must not mutate orders, booking dates, grants or ledger.

## Scope and trust boundary

Existing CommerceDashboardService creates only a local pending attempt; provider confirmation/reconciliation and fulfillment execution are explicitly deferred (docs/130, specs/traceability/implementation/CommerceDashboard.yml, DB-COM-002/005). There is no production settlement endpoint or external integration to exercise. A CLI-only fixture supplies synthetic trusted reconciliation facts and exact fulfillment grants for the two real UI-created orders of the exact dedicated synthetic owner, only in explicitly enabled loopback local sample PostgreSQL. It validates sample catalog codes/quantities, pending full-value bank transfer, tenant and order lineage; refuses existing inventory on mutating phases. It uses existing schema and trigger checks, never disables them. The real browser reads actual projections; no intercepted responses, client status overrides, fake provider calls or test-only production routes. No claim that reconciliation/fulfillment execution, provider callbacks or duplicate payment processing is tested. Existing order creation replay assertions remain unchanged. No production code, migrations, CI configuration, PKK/PWPW or deployment changes.

This closes the identified browser projection gap only after exact-head and post-merge green validation. Remaining closure requires a refreshed coverage/fix audit and an immutable final RC with artifact hash, separate external evidence #106, no go-live claim.
