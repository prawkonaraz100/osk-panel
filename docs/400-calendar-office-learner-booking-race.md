# 400. Calendar — cross-channel office/learner booking race

**Scope:** A13 — Zapisy na jazdy i dostępność.  
**Status:** implementation evidence added; manual operational acceptance remains open.  
**Boundary:** synthetic PostgreSQL fixtures only. No deployment, school activation, external messaging, or paid provider.

## Finding

Sequential booking tests already proved idempotency, version checks, lifecycle history and exact resource claims. Learner-only concurrency coverage also proved that two learner sessions cannot book one published slot. The remaining A13 gap was the shared race boundary between the office booking command and the learner self-service command.

## Regression added

`LearnerBookingScopeCoreTest::test_two_independent_postgres_sessions_contend_for_one_learner_booking` now exercises both winners against the same PostgreSQL slot-row lock:

1. Learner booking wins while its outer transaction keeps the slot row locked. An office booking on a second PostgreSQL connection receives lock-timeout SQLSTATE `55P03`; after commit, a fresh office attempt is rejected against the terminal booked state.
2. Office booking wins on a second published slot while its outer transaction keeps the row locked. A learner booking on the independent connection receives `55P03`; after commit, a fresh learner attempt is rejected.
3. Assertions preserve one booked student, one slot version increment, one exact booking claim set, one lifecycle booking event, and no second learner course binding.
4. Existing learner-vs-learner contention, audit actor, idempotency and no-training-credit assertions remain intact.

The test does not treat lock timeout as a successful booking or retry. It proves both commands serialize through the same row lock and that the losing caller must refresh and issue a new command.

## Still open

- Manual operator acceptance of the schedule in the target OSK workflow.
- Operational checks for slot release, revoked access and per-OSK policy switching.
- This test does not authorize instant learner booking for any OSK. The global emergency kill switch and per-OSK default-off policy remain unchanged.

## Release boundaries

CRM remains **NIE WYDAWAĆ**. A21 remains `BLOCKED_EXTERNAL_EVIDENCE`. No production/demo, automatic school activation, SMS/e-mail/push, payments, paid providers, or PKK/PWPW changes.
