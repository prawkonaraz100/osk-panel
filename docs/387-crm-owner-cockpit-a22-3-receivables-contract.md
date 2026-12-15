# A22.3 — Owner cockpit: receivables aging and cost-attribution boundary

**Status: contract proposal. CRM remains NIE WYDAWAĆ; A21 remains BLOCKED_EXTERNAL_EVIDENCE.** This contract does not activate any OSK, grant permissions, authorize release, change PKK/PWPW, or permit external communications or paid services.

## Goal

Extend the existing read-only owner cockpit with a truthful, organization-wide snapshot of outstanding student receivables. Define the boundary for cost attribution without inventing relationships that the existing ledgers do not store.

## Existing endpoint and period

- Reuse `GET /api/v1/owner-cockpit`; no new endpoint.
- Reuse A22.1 inclusive OSK-local selected period and immediately preceding equal-length comparison period.
- Receivables are point-in-time balances at the selected period's inclusive local end instant and at the comparison period's inclusive local end instant. They are not cash received during the period.
- Convert each local end-of-day boundary independently to UTC; never assume a 24-hour day.
- Reuse the report's single `as_of` instant for the current snapshot and derive the comparison cutoff from the prior period's local end.
- Keep existing sales, finance, capacity and training-outcome domains independently authorized and independently available.

## Canonical sources and historical reconstruction

- `student_charges`: organization, student, optional exact course enrollment, amount in integer minor units, currency, due_at (nullable SQL `date` representing an OSK-local civil date), created_at and cancelled_at.
- `student_payments`: organization, exact charge/student relation, amount in integer minor units, paid_at and reversed_at.
- The organization scope always comes from the active authenticated membership. Client-supplied organization IDs are forbidden.
- Use only ledger records that existed by the snapshot cutoff.
- A charge is included when created at or before the cutoff and not cancelled at or before the cutoff.
- A payment reduces a charge balance only when paid at or before the cutoff and not reversed at or before the cutoff. A payment reversed after the cutoff remains part of the historical snapshot; one reversed on or before the cutoff does not.
- Do not use current mutable status labels as a substitute for timestamped ledger facts.
- Do not include platform commerce orders/payments, cancelled charges, reversed payments, or expenses in receivables.

## Metric definitions

For each snapshot:

- **Outstanding amount:** sum of each included charge's original amount minus eligible non-reversed payments, in integer grosze. A negative charge balance is an integrity error, not a negative receivable.
- **Not due:** outstanding balance on charges with a non-null due_at later than the snapshot's OSK-local civil date. Charges without due_at are reported only in the separate no-due-date bucket. Keep the no-due-date amount separately visible; do not silently classify it as overdue.
- **Due today:** outstanding balance with due_at equal to the snapshot's OSK-local civil date.
- **Overdue 1–30 days:** outstanding balance where the due date is 1 through 30 local calendar days before the snapshot date.
- **Overdue 31–60 days:** 31 through 60 local calendar days before the snapshot date.
- **Overdue 61–90 days:** 61 through 90 local calendar days before the snapshot date.
- **Overdue more than 90 days:** outstanding balance where the due date is more than 90 local calendar days before the snapshot date.
- **Charge count:** distinct included charges with positive outstanding balance in each bucket. A charge appears in exactly one bucket.
- A charge with zero outstanding balance contributes to no open-balance bucket. A null due_at is not assumed to be not-due or overdue.
- Amounts and counts are returned per bucket and in total; no student name, contact, charge ID, course ID, title, payment reference or row-level data is returned.
- A zero amount is a genuine zero only when all required ledger sources are readable. Missing/unreadable sources return `unavailable`, never zero.
- Comparison shows absolute amount/count changes and percentage changes only when the comparison denominator is non-zero. Otherwise show `no_comparison_basis`, never infinity or a fabricated 0%.

## Authorization and activation

- Add one dedicated permission: `owner_cockpit.receivables.view`.
- Organization scope only; default deny.
- Exclude it from owner registration, role templates and all automatic grants.
- Require an explicit, audited owner/authorized-administrator grant through the existing permission-management workflow.
- Recheck active membership, organization scope and the exact permission on every request.
- Revocation or membership switch immediately hides the domain and denies its isolated read.
- Do not infer access from `is_owner`, `student_finance.view`, `organization_expenses.view`, or any other broad finance permission.
- Do not execute receivables queries before the dedicated domain permission is confirmed.

## Cost-attribution boundary — no speculative allocation

The current organization expense ledger records organization, category, description, amount and incurred date, but does not establish a canonical relation to a specific course enrollment, student, instructor or vehicle. The existing course-cost-to-charge origin is a student receivable mechanism; it is not evidence that an organization expense was incurred for that course.

Therefore this slice MUST NOT:
- allocate expenses to courses, students, instructors, vehicles or branches;
- divide category totals by lesson minutes, revenue, headcount or any invented allocation key;
- label cash-flow differences as profit or course margin;
- infer vehicle/instructor costs from expense descriptions or category labels.

A future cost-attribution slice requires an explicit source-of-truth relation and owner-approved allocation policy, with its own contract and data lineage. Existing A22.1 recorded expense totals by category remain unchanged and must not be presented as attributed costs.

## UI and failure behavior

- Show the label `Należności — stan na koniec okresu` with the exact snapshot date and OSK timezone.
- Display not-due, due-today, each overdue bucket, no-due-date amount, total outstanding and charge counts.
- Show current and comparison snapshots side by side, including absolute changes; percentage change only with a non-zero comparison basis.
- Keep independent loading, unavailable, empty and retry states. Failure of receivables must not hide sales, finance, capacity or exam metrics.
- Retry repeats only the receivables read.
- Read-only navigation may link to the existing student finance workspace; it must not reveal student/charge identifiers or mutate records.
- Never call an overdue bucket a debt warning or trigger follow-up. This is a factual report, not an alarm or communication workflow.

## Explicit exclusions

No new table/migration, endpoint, background job, write action, invoice/VAT/accounting report, export, cost allocation, forecast, target, debt reminder, SMS/e-mail/push, paid provider, AI, automatic activation, auto-grant, production/demo deployment or PKK/PWPW work. No change to A21 external evidence.

## Acceptance

1. PostgreSQL proves historical cutoff reconstruction for charge creation/cancellation and payment paid/reversal timestamps, including events occurring after the snapshot.
2. Tests cover partial payments, zero balances, null due dates, all aging boundaries (today, 1/30/31/60/61/90/91 local days), DST-short/long days, integer minor-unit totals and tenant isolation.
3. Integrity tests fail closed on negative balances, duplicate/inconsistent ledger relations, missing required source tables and mixed currencies.
4. Permission tests prove independent default-deny, no owner-registration auto-grant, cross-tenant denial, immediate revocation and membership-switch behavior.
5. Chromium proves snapshot dates, each bucket, comparison semantics, unavailable versus zero, isolated retry, no row-level identifiers and independent coexistence with all other cockpit domains.
6. API contract, permission catalogue, owner-registration exclusion, traceability, screen specification and this metric contract are updated before implementation.
7. Full Implementation CI and API Contract Gate pass on the same final SHA before merge.

## Delivery sequence

1. Contract review and source-ledger verification.
2. Read-only historical receivables projection on the existing endpoint.
3. Dedicated default-deny permission and explicit audited activation path (no automatic grant).
4. PostgreSQL, authorization and Chromium coverage.
5. Exact-head Implementation CI + API Contract Gate.

No release decision is implied by this contract or any implementation merge.
