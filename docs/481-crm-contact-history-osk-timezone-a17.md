# 481. CRM contact history — OSK timezone (A17)

## Operator workflow

In Sprzedaż → wybierz zapytanie → Historia kontaktów, event time, follow-up time and recorded time are shown in the active OSK timezone. The panel names that timezone. When entering or correcting a contact, enter the date and time as they apply at the school, not at the computer's physical location.

The display includes the UTC offset so the two occurrences of a repeated autumn clock time cannot be confused. If a local time did not exist during the spring clock change, or occurred twice during the autumn change, the form explains the problem and does not send a write. Choose a different unambiguous time.

## Implementation boundary

- Reuses the authoritative organization IANA timezone already returned in the lead-list metadata.
- Converts local wall time to one UTC instant in the browser, independent of browser timezone.
- Preserves seconds for historical contact event and follow-up times.
- Rejects malformed, nonexistent and ambiguous local wall times.
- Keeps the existing tenant-scoped contacts API, permission checks, versioning, idempotency, append-only corrections and database schema unchanged.
- Does not send SMS, e-mail, push or any external communication.

## Traceability and tests

- Screen contract: specs/screens/sales-crm-leads.yml#contact_history_timezone.
- Implementation traceability: specs/traceability/implementation/SalesCrm.yml.
- Pure time conversion and DST tests: tests/js/sales-crm-time.test.mjs.
- PostgreSQL/API invariant: existing SalesCrmLeadsApiCoreTest::test_contacts_are_versioned_idempotent_append_only_and_scoped, extended to pin UTC persistence.
- Chromium golden path: tests/Browser/specs/sales-crm.spec.js, America/Los_Angeles browser against Europe/Warsaw OSK, including successful write and fail-closed DST cases.

## Release boundary

This is an implementation-only CRM improvement. CRM remains NIE WYDAWAĆ. No OSK is enabled, no production or demo is touched, no external provider or paid service is introduced, and no new permission is granted. A17 remains open for its remaining projections and independent operator acceptance; A21 remains BLOCKED_EXTERNAL_EVIDENCE.
