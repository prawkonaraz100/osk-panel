# Public OSK inquiries — controlled intake and office review

## Scope

The public form creates a row in the independent \`public_inquiries\` queue only. It never creates a \`sales_leads\` row or a student. The office must explicitly accept the request before a lead is created.

## Independent feature gate

- \`public_inquiry_access.enabled\` defaults to \`false\`.
- The public URL carries a 48-character random token in its URL fragment (never sent to the web server); the form sends it in an API header and only its SHA-256 hash is stored.
- The owner or an administrator with the explicit \`organization.settings.manage\` permission can enable/disable the gate and rotate the token.
- The token is returned only when first generated or explicitly rotated. GET never returns it.
- Disabling public intake does not change \`organization_feature_access.sales_crm\`.
- The review queue is independent of the Sales CRM feature gate. Accepting an inquiry additionally passes \`SalesCrmOrganizationAccess\` and \`sales_leads.create\`.

## User interfaces

- `/zapytanie#token` is the public form. It collects first name, last name, phone or e-mail, optional message, and explicit contact consent. It confirms that submission is not course enrolment.
- `/zapytania` is the office workspace for the independent gate, one-time token display/rotation, and pending queue review. It is not gated by Sales CRM; accepting a request remains gated by Sales CRM.

## Public submission

\`POST /api/v1/public/inquiries/{publicToken}\` is rate-limited to five requests per minute. It requires first name, last name, explicit consent, and at least one of phone/e-mail. A caller-supplied idempotency key is mandatory. Reusing the key with the same payload returns the same inquiry; changing the payload returns 409. The response contains only the opaque inquiry ID and pending state.

No e-mail, SMS, push, payment, or paid provider is called.

## Office review

The authenticated office queue is tenant-scoped and requires an explicit \`organization.settings.manage\` grant and organization scope. A staff member can reject with a reason or accept. Acceptance creates the sales lead and updates the inquiry in one transaction; the unique organization/idempotency constraint, row lock, and terminal state prevent duplicate lead creation. Rejection never creates a lead. Lifecycle events are append-only.

## Data and migration safety

The schema is governed by \`specs/database/public-inquiries.yml\` and its own Stage-5 plan:
\`database/migration-plan/stage5-public-inquiries-plan.json\`. It has separate preflight, expand, and validate phases, a shared advisory lock, manual-review resume classification, and no automatic destructive down. It is not discovered by default Laravel migration execution.

## Release boundary

This API capability is not a release approval. No school is enabled automatically; no production or demo deployment is performed by this change.
