# Sales CRM — readable activity history

Status: implemented on the activity-label branch; merge remains gated by all six required Implementation CI checks.

## Scope

Improve readability of the existing lead lifecycle history without changing its source data:

- Display `status_transitioned` as `Zmiana etapu: [previous status] → [new status]`.
- Display existing controlled reason codes using the existing Polish reason-label dictionary.
- Include the reason as `Powód: [label]` when present.
- Format event timestamps with the existing Polish date/time formatter.
- Preserve API ordering and fall back to raw values for unknown future event/reason codes.

## Verification

- Chromium E2E checks qualification, loss with the `Cena` reason, and reopening with `Nowe informacje`.
- PostgreSQL-backed feature test checks the existing activity projection still exposes the persisted reason codes and event types.
- Screen specification and implementation traceability updated.

## Boundaries

- No database or migration changes.
- No new endpoint, permission, role grant or feature flag.
- No changes to event creation, audit/outbox, tenant scope, event order or lifecycle rules.
- No production/demo access or writes; tests use isolated synthetic data.
