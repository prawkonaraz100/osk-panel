# Calendar recurring driving lesson series lifecycle

Status: implementation in PR #601. CRM remains NOT FOR RELEASE. A17 remains OPEN and A21 remains BLOCKED_EXTERNAL_EVIDENCE.

## Operator workflow

1. Create a weekly series from the calendar's existing Zaplanuj cykliczne jazdy action. The service persists one tenant-scoped series identity and a link for every canonical TrainingSession occurrence.
2. Open Zarządzaj seriami jazd. Choose a series from the list to inspect all occurrences, including completed, cancelled and past history.
3. Select only occurrences explicitly marked as editable. For rescheduling, set each selected local start/end and resource assignment. For cancellation, provide a non-empty reason.
4. Choose Sprawdź wybrane terminy. This is read-only and reports per occurrence whether it is eligible, stale, blocked by a resource claim or blocked by required document validity. No claim is reserved and no TrainingSession is changed by preview.
5. Review the exact occurrence count and every blocker. Potwierdź i wykonaj is enabled only while the preview still matches the selection and input.
6. Confirmation rechecks all current versions and domain constraints under transaction/locks. The entire selection commits or rolls back. The panel displays authoritative per-occurrence status/version and refreshes the calendar projection.

## Domain and safety invariants

- training_sessions remains the only canonical lesson/lifecycle/attendance/claim record. Series tables store grouping, local schedule intent and immutable audit events only.
- Series, occurrences, events, course, resources and actor memberships are organization-scoped with composite foreign keys.
- Only future planned occurrences without attendance or issued training-hour credits are eligible. Past, completed, cancelled, attended or credited lessons remain immutable and are shown as history.
- Reschedule uses TrainingSessionService preflightUpdate() and update(), preserving course, resource, document, claim, optimistic-version and canonical audit rules.
- Cancellation requires a reason and uses TrainingSessionService cancel(). It never edits lifecycle timestamps directly.
- A single conflicting/stale/ineligible selected occurrence prevents every write in the requested operation.
- Preview has no side effects. Confirmation requires an expected series version and each occurrence version.
- Every confirmation requires a UUID Idempotency-Key; replay of the same key/payload returns the original response, while key reuse with a different payload conflicts.
- No notifications are emitted. No SMS, e-mail, push, paid provider, payment, learner self-service booking, automatic publication, automatic OSK activation or permission grant is introduced.

## Stage-5 migration

The additive schema is registered under S5CAL-RECURRING-SERIES, with explicit preflight, expand, and validate phases and manual-review restart classification. It is not discovered by ordinary Laravel migrate. Validate and execute only with the exact identities in Stage5CalendarRecurringSeriesMigrationPlan; retain the execution journal and require a reviewed resume after interruption.

## Verification

- Feature/policy: CalendarRecurringDrivingLessonCoreTest, CalendarRecurringLessonSeriesSchemaTest.
- Browser: resources-calendar.spec.js recurring-series management flow.
- Contracts: specs/api/paths/pkk-calendar.yaml operations are marked x-runtime-status: implemented.
- Traceability: specs/traceability/implementation/CalendarTraining.yml.
