# 269. CRM office work queue on the main dashboard

## Goal

Give an authorized office operator a compact read-only view of the next CRM actions without replacing the canonical sales workspace or creating a second source of truth.

## Metrics

The dashboard reuses `GET /api/v1/sales/report` and exposes:

- active leads without an assigned owner;
- open contact tasks due today in the organization's IANA timezone;
- overdue open contact tasks;
- leads whose next contact date is overdue;
- active leads without a next step;
- leads with an upcoming contact date.

The task-day query uses a half-open interval from the OSK-local start of today to the OSK-local start of tomorrow, converted independently to UTC. This preserves correct day boundaries across daylight-saving transitions.

## Access and behavior

- The card is rendered only when the current membership has both existing organization-scoped grants: `sales_leads.view` and `sales_lead_tasks.view`.
- The existing report endpoint repeats authorization and tenant checks. No new permission, grant, role preset or activation switch is introduced.
- The projection uses existing lead, task and lifecycle data; it adds no table, migration or persisted dashboard state.
- Every metric links to the existing `/sprzedaz` workspace. No task or lead is changed by viewing the card.
- A report read failure is isolated from the main dashboard and can be retried without reloading the page.
- Without both grants, no CRM card is rendered and the report endpoint remains denied.

## Boundaries

No SMS, e-mail, push, automatic follow-up, external provider, paid service, automatic CRM activation, production/demo deployment or PKK/PWPW change. CRM remains **NIE WYDAWAĆ** and A21 remains `BLOCKED_EXTERNAL_EVIDENCE`.

## Verification

- PostgreSQL feature test covers unassigned active leads and due-today tasks with Europe/Warsaw local-day boundaries.
- Chromium E2E verifies the card is hidden before explicit grants, visible after the existing fixture grants, and displays values from the authoritative report endpoint.
- Full Implementation CI and API Contract Gate remain required on the same final SHA.
