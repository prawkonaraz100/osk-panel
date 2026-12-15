# A23.2 — owner cockpit formal-document freshness contract

**Status: implementation contract. CRM remains NIE WYDAWAĆ; A21 remains BLOCKED_EXTERNAL_EVIDENCE.**

## Goal

Complete the owner/office operational overview with aggregate freshness of the two canonical formal course documents. A23.1 explicitly deferred this domain because freshness must come from the FormalDocuments authority, not from checking whether a document row exists.

## Canonical authority

Reuse the same current-evidence reconstruction and latest immutable revision comparison as `FormalTrainingDocumentService::freshness()` / `freshnessForType()`:

- `training_record_card`,
- `theory_delivery_journal`.

A document type is **fresh** only when the latest approved immutable revision's `evidence_bundle_hash` exactly equals the current hash rebuilt from the canonical sources used by preview/approval. Missing latest revision is `missing`; a nonmatching latest revision is `regeneration_required`. Do not infer freshness from row presence, revision number, generated timestamp, delivery event, PDF existence or mutable status.

The implementation must reuse/refactor the canonical FormalDocuments evidence builder. It must not duplicate or approximate the evidence source list in the dashboard module.

## Population and metrics

- Population: active, non-archived student course enrollments in the current organization; exclude cancelled, completed and interrupted courses, matching A23.1 active-course semantics.
- Every metric counts distinct course enrollments, not students or document/event rows.
- Per document type, return counts for `fresh`, `missing`, `regeneration_required` and `unavailable`.
- Also return distinct courses with at least one document type requiring regeneration (missing or stale), courses with both types fresh, and courses whose freshness could not be established.
- Counts overlap by design; explicitly label them non-additive.
- A source/evidence failure for a course/type is `unavailable`, never `missing`, `stale` or zero.
- Aggregate counts are exact for the authorized population. Do not silently cap or truncate the population.

## Snapshot and side effects

- Capture one `as_of` UTC instant for the dashboard response and display it with the organization's IANA timezone.
- Freshness is a read-only projection. GET must not write `regeneration_detected`, delivery, audit, outbox, notification or any other lifecycle event.
- A dashboard read must not approve, generate, regenerate, deliver, print, sign or upload a document.
- Do not calculate template freshness by selecting a new template; use the current evidence and latest immutable revision comparison defined by FormalDocuments authority.

## Authorization and privacy

- Domain visible only when the current active membership has the existing organization-scoped/student-scoped `formal_documents.view` grant and its current student visibility scope can be resolved.
- Recheck active membership, grant and student scope on every dashboard request.
- Respect organization versus assigned-student scope exactly as the canonical StudentCourseScopeAuthorizer does; never broaden assigned scope.
- No new permission, role preset, owner/office auto-grant or CRM activation.
- Aggregate-only response: no student/course/document/revision/asset identifiers, names, hashes, delivery events or row-level payloads.
- If permission is absent, omit the domain entirely. If the permission exists but any canonical source is unreadable, return unavailable state rather than a partial or fabricated zero.

## API and UI

- Extend only existing `GET /api/v1/dashboard` with optional `formal_document_freshness`.
- No new endpoint, table, migration, job, persistence or provider.
- The dashboard card has independent loading/error/unavailable/empty/retry states. Retry repeats only the existing dashboard GET and updates only this domain.
- Show counts per document type, overall affected-course counts, `as_of`, timezone and a plain-language explanation that stale/missing documents require review/regeneration in the existing course document workspace.
- Navigation uses existing `/kursanci` only. No write action or automatic follow-up is added.
- Do not claim statutory electronic signature or delivery completion from freshness.

## Explicit exclusions

Document approval/generation/delivery workflows; upload transport; signed scans; new permissions or grants; student-level drill-down; debt/receivables; alert thresholds, prioritization, escalation or automated follow-up; SMS/e-mail/push; paid providers; production/demo deployment; PKK/PWPW; any change to A21 evidence.

## Acceptance

1. PostgreSQL tests compare the aggregate with the exact canonical per-course FormalDocuments freshness result for both document types.
2. Cover no revision, exact matching hash, stale hash, multiple historical revisions, course/source corrections, and one type fresh while the other is stale.
3. Cover unavailable evidence sources separately from missing/stale documents; unavailable must never be reported as zero or stale.
4. Prove distinct-course counting, no cross-tenant leakage, assigned-student scope, permission denial/revocation and membership switch.
5. Prove dashboard GET does not append formal document events, audit/outbox, notifications or regeneration events.
6. Chromium verifies permission-based omission, all metric labels, aggregate-only response, timestamp/timezone, unavailable state and domain-local retry.
7. Update API contract, screen specification and traceability. Full Implementation CI and API Contract Gate must pass on the same final SHA before merge.

No release decision is implied by this contract or its implementation.
