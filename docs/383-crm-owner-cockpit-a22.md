# A22.1 — CRM owner cockpit: period-comparable sales and cash-flow overview

**Status: implementation contract proposal; CRM remains NIE WYDAWAĆ.** This slice advances the A22 gap from `docs/osk-crm-release-review.md`. It does not close A22, authorize release, change access for any OSK, or modify A21.

## Goal

Give an authorized OSK owner/operator one read-only management view that joins the existing sales funnel and actual student cash-flow report without creating a second source of truth. This first slice covers comparable-period sales and cash flow. Capacity utilization, exam outcomes, receivables aging and cost attribution remain explicit later A22 slices; they must not be shown as zero or inferred from missing data.

## Included in A22.1

- Select an inclusive OSK-local reporting period and an optional immediately preceding period of equal calendar-day length.
- Show the current period and comparison period side by side, with absolute and percentage change. When the comparison denominator is zero, show "Brak podstawy do porównania", never infinity or a fabricated 0%.
- Show lead acquisition count, distinct leads that reached qualified/offer/enrolled stages, explicit conversion count, and conversion rate with the denominator visible.
- Show actual received student payments, active recorded organization expenses and net cash flow using the existing finance report definitions.
- Preserve source breakdowns (lead source/category and expense category) where the existing authoritative services already expose them; no speculative joins.
- Show the exact selected dates, organization IANA timezone, currency and an "as of" timestamp.
- Provide independent loading/error/empty states per data domain. Failure of sales data must not hide valid finance data and vice versa.
- Read-only navigation to the existing sales and finance workspaces; no mutation from the cockpit.

## Metric definitions — mandatory

- Reporting dates are inclusive civil dates in the organization's IANA timezone. Each date boundary is converted independently to UTC; do not assume a day is 24 hours.
- Lead acquisition denominator: distinct non-archived leads whose `created_at` falls inside the selected OSK-local period.
- Stage reach: distinct leads from that acquisition cohort that reached the named stage in immutable lifecycle history by the report's `as_of` instant. A lead counts once per stage; current status is not a substitute for historical reach.
- Converted: distinct cohort leads with an explicit successful lead-to-student conversion recorded by `as_of`. Conversion rate denominator is acquired cohort leads, including zero-conversion cohorts.
- Received: non-reversed student payments on non-cancelled charges, grouped by actual `paid_at` in the selected OSK-local period. This is cash received, not invoiced revenue.
- Expenses: non-cancelled organization expense records grouped by `incurred_on`. This is recorded cost, not a complete accounting expense ledger.
- Net cash flow: received student payments minus recorded organization expenses. It is not accounting profit, tax reporting or a statutory financial statement.
- Empty period: return all expected periods/months with numeric zero only for metrics whose source is confirmed complete; separately expose missing/unavailable source data. Never treat missing data as zero.
- Comparison: equal inclusive number of local calendar days, with previous period ending the day before the selected period begins. No overlap.
- Currency: PLN only while both source authorities are PLN; never aggregate mixed currencies.

## Authorization and privacy

- Reuse existing organization-scoped permissions only. Sales metrics require `sales_leads.view` and `sales_lead_tasks.view`; finance metrics require `student_finance.view` and `organization_expenses.view`.
- Each domain projection must independently re-authorize the current active membership and tenant. Do not fetch a broad cross-domain dataset and filter it in Vue.
- Missing access to one domain hides that domain and its navigation; it must not reveal counts, labels, errors or timing that disclose its records.
- No new role preset, permission grant, owner auto-grant, feature activation, saved shared view or background job.
- Do not expose student names, contact details, lead notes, payment references or raw identifiers in aggregate output.
- All aggregates are organization-scoped and use server-owned `organization_id`; client-supplied tenant identifiers are forbidden.

## Excluded

- Capacity/instructor/vehicle utilization and exam pass rates (later A22 slices with separately defined denominators and permissions).
- Receivables aging, debt warnings, forecasts, targets and probability weighting.
- Import/export, bulk actions, persistent segmentation, public forms, communication templates, email/SMS/push, paid providers, AI or predictive scoring.
- Any write action, CRM activation, production/demo deployment, PKK/PWPW work or modification of A21 external evidence.

## Acceptance

1. PostgreSQL tests prove tenant isolation, inclusive local-day boundaries, DST-short/long days, stable cohort denominators, distinct stage reach and conversion counting.
2. Finance tests prove reversed payments and cancelled charges are excluded, cancelled expenses are excluded, refunds/reversals do not double count, and cash flow matches source ledgers.
3. Comparison tests prove equal-length adjacent windows, zero denominator behavior, empty periods and missing-source distinction.
4. Permission tests prove each domain is independently hidden/denied after grant revocation or membership switch; no cross-tenant aggregates.
5. Chromium tests cover period selection, comparison, independent domain failures/retries, empty states, accessible labels and navigation.
6. API contract and implementation traceability are added before runtime implementation. Full Implementation CI and API Contract Gate must pass on the same final SHA before merge.

## Delivery sequence

1. A22.1 contract review and API/security/traceability mapping.
2. Read-only backend projections and PostgreSQL policy/query tests.
3. Accessible Vue owner cockpit and Chromium end-to-end coverage.
4. Exact-head Implementation CI + API Contract Gate.
5. A22.2 capacity and training outcomes; A22.3 receivables and cost attribution only after metric definitions are verified.

No release decision is implied by any merge in this sequence.
