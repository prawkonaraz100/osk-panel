# A22.2 — Owner cockpit: recorded-slot occupancy and internal exam outcomes

**Status: contract proposal only.** A22.1 is implemented in PR #384. CRM remains **NIE WYDAWAĆ** and A21 remains `BLOCKED_EXTERNAL_EVIDENCE`. This proposal does not activate any school, grant permissions, deploy, or authorize release.

## Goal

Extend the existing read-only owner cockpit with two independently authorized domains:

1. truthful occupancy of explicitly recorded availability slots;
2. internal-exam outcomes based on immutable terminal attempt evidence.

This is deliberately not a claim about total employee working time, full vehicle utilization, course completion probability, or statutory training outcomes.

## Existing endpoint and period

- Reuse `GET /api/v1/owner-cockpit`; do not add another endpoint.
- Reuse A22.1 inclusive OSK-local date range, adjacent equal-length comparison range, organization IANA timezone, currency-independent count metrics, and one report `as_of` timestamp.
- Every time boundary is converted independently from the organization timezone to UTC.
- Current and comparison windows are non-overlapping.
- No new table, migration, background job, external provider, notification channel, or write action.

## Domain 1 — occupancy of recorded availability slots

### Canonical source

`availability_slots` is the business source. Its closed lifecycle is `available`, `booked`, `cancelled`. `calendar_resource_claims` is only a technical conflict projection and is not an occupancy ledger. `training_sessions` is not substituted for recorded availability.

### Definition

For each selected period and comparison period, calculate two independent organization-wide aggregates:

- instructor slot occupancy;
- vehicle slot occupancy.

For each resource class:

- **denominator:** sum of the period-overlapping minutes of availability slots with that resource assigned and status `available` or `booked`;
- **numerator:** sum of the same clipped minutes for slots with status `booked`;
- **occupancy:** numerator / denominator × 100, rounded to two decimals;
- `cancelled` slots are excluded from both numerator and denominator;
- a slot crossing a period boundary contributes only its overlap with that period;
- one slot may contribute once to the instructor aggregate and once to the vehicle aggregate; the two aggregates are separate resource classes and must never be added together.

Zero denominator returns a null percentage and the state `no_comparison_basis`, not 0%. Missing or unreadable source data returns `unavailable`, never zero.

### Mandatory labels and limits

Use the label **„Obłożenie zapisanych okien dostępności”**. Do not label this metric „wykorzystanie całego czasu pracy” or „pełne obłożenie floty”. It excludes ungenerated work hours, unpublished working patterns, manually planned sessions without an availability slot, and any capacity not represented by an availability slot. A22.2 must show this limitation adjacent to the metric.

No instructor or vehicle names, IDs, individual schedules, student names, or booking details are returned. This is an organization-wide aggregate only.

## Domain 2 — internal-exam outcomes

### Canonical source

- `internal_exam_attempts`: exact course, student, exam part, attempt sequence, status and immutable lifecycle timestamps;
- `internal_exam_results`: one immutable result per completed `passed` or `failed` attempt, including the frozen `passed` decision;
- `course_enrollments`: tenant and course context only.

The attempt's current status and its matching immutable result must agree. Do not recalculate historical pass/fail from the current question bank or current scoring configuration.

### Period cohorts and rates

Report separately by exam part (`theory`, `practical`) and by driving category where the source category is present.

**First-attempt pass rate**

- denominator: distinct course/exam-part first attempts (the minimum `course_attempt_sequence` within each exact course and exam-part cohort; the sequence itself is course-global) whose `finished_at` is inside the selected period, whose current attempt status is `passed` or `failed`, and which have the matching immutable result;
- numerator: denominator attempts whose immutable result has `passed = true`;
- invalidated, technical-abort, in-progress, created, missing-result, or inconsistent attempts are excluded from numerator and denominator and counted in an explicit excluded-evidence diagnostic, never silently treated as failures.

**All-valid-attempt pass rate**

- denominator: all attempts whose `finished_at` is inside the selected period, whose current attempt status is `passed` or `failed`, and which have the matching immutable result;
- numerator: denominator attempts whose immutable result has `passed = true`;
- invalidated, technical-abort, in-progress, created, missing-result, or inconsistent attempts are excluded and surfaced separately through the response field `excluded_evidence_count`.

These are attempt-level measures. Do not describe the all-valid-attempt rate as a student-level final pass rate or as a probability of course completion. A course with multiple attempts contributes multiple rows to the all-valid-attempt denominator but at most one first attempt per exam part. The stored `course_attempt_sequence` is global to the course, so first-per-part is derived from its minimum within that course and exam part, not by testing for sequence value 1.

A zero denominator returns a null percentage and `no_comparison_basis`. Counts and denominators must always be displayed beside percentages. No student-level detail or identifiers are returned.

## Authorization and activation

A22.2 uses separate domain permissions, proposed for the implementation slice:

- `owner_cockpit.capacity.view` — organization scope, gates the recorded-slot occupancy domain;
- `owner_cockpit.training_outcomes.view` — organization scope, gates the internal-exam outcomes domain.

Both permissions are **default deny**. They must be excluded from every registration/owner role template and from any automatic role preset. Activation requires an explicit owner/authorized administrator action through the existing permission-management workflow and is audited. Do not infer access from `is_owner`, `calendar.view`, `training_sessions.view`, `exams.view`, or any other broad operational permission.

Each domain independently rechecks the current active membership, organization scope and exact permission on every request. Revocation or membership switch must immediately hide the domain and its navigation. No cross-domain query may run before that domain is authorized.

## Response and UI behavior

- Extend the existing response with independent `capacity` and `training_outcomes` objects.
- Each domain reports `available`, `unavailable`, or `no_comparison_basis` state per metric.
- Current and comparison periods are displayed side by side, with absolute changes and percentage-point changes where a rate exists.
- A failure in one domain must not hide valid A22.1 sales/finance data or the other A22.2 domain.
- Retry is domain-local and repeats only the failed read.
- Empty, unavailable, zero-denominator and genuinely zero-activity states must remain visually distinct.
- Navigation remains read-only and points only to existing calendar, course and exam workspaces.

## Explicit exclusions

- Total employee working time, contractual hours, vehicle utilization outside recorded slots, or inferred capacity.
- Course completion forecasts, probability scores, targets, debt/receivables aging, cost attribution and profit.
- Student names, contact data, notes, identifiers, per-student outcomes or individual instructor rankings.
- New tables/migrations, new endpoints, write actions, imports/exports, bulk actions, external providers, SMS/e-mail/push, paid services, AI or predictive scoring.
- CRM activation, production/demo deployment, PKK/PWPW changes, or any change to A21 evidence.

## Acceptance

1. PostgreSQL tests prove period clipping, DST-short/long days, booked/available/cancelled slot treatment, separate instructor/vehicle denominators, and zero-denominator behavior.
2. Exam tests prove exact course/part cohort selection, immutable result matching, minimum-sequence-per-course-and-exam-part first-attempt semantics, all-valid-attempt semantics, and exclusion of invalidated/technical-abort/inconsistent attempts.
3. Tenant and permission tests prove each domain is independently default-deny, cannot cross organizations, and disappears immediately after permission revocation or membership switch.
4. Chromium covers both period windows, current/comparison counts and rates, separate loading/errors/retries, unavailable versus zero, and no student/resource identifiers in the response or DOM.
5. API contract, permission catalogue, owner-registration exclusion, traceability and screen specification are updated before implementation.
6. Full Implementation CI and API Contract Gate must pass on the same final SHA before merge.

## Delivery sequence

1. Review this A22.2 metric/permission contract.
2. Implement the two read-only projections through the existing owner-cockpit endpoint.
3. Add explicit default-deny permission catalogue entries and ensure owner registration never auto-grants them.
4. Add PostgreSQL, authorization and Chromium coverage.
5. Exact-head Implementation CI + API Contract Gate.

No release decision is implied by a contract or implementation merge.
