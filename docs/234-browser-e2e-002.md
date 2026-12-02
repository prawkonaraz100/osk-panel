# BROWSER-E2E-002 — organization, student and course golden paths

Status: CANDIDATE / CI validation required. Refs #110.
Base main: c3470fc0e6fa0164f22d5f79169439232fd24f7f (PR #129).
Acceptance requires successful post-merge foundation CI #753 and exact candidate CI.

## Scope and evidence

- Real registered synthetic owners, separate organizations per test, no application mocks or direct DB fixtures.
- Settings: read, read-only email, accepted sample Terms history, versioned/idempotent save, stale-version conflict and reload; no PKK provider calls.
- Student: manual no-PESEL declaration and birth date; persist first; add category B course through UI with manual PKK, verify 45/60-minute declared-hour conversion and masked response after reload; editing does not reveal the original PKK.
- Initial course: add student and first course in one UI submission; verify one persisted course. This checks the successful orchestration, not a rollback fault injection.
- Instructor fixture uses the existing real authenticated POST /api/v1/staff with CSRF and idempotency. Instructor UI coverage is deferred to the next tranche.
- Generate an independent random lookup key in the disposable CI environment (not a committed credential); local reproduction additionally requires `printf 'SENSITIVE_IDENTIFIER_LOOKUP_KEY=%s\\n' "$(php -r 'echo bin2hex(random_bytes(32));')" >> .env` before browser bootstrap, once per fresh checkout. Never use real PKK or real personal data.

## Traceability

| Authority | Runtime | Browser evidence |
| --- | --- | --- |
| specs/screens/settings.yml; docs/18-settings-screen.md; docs/192-core-v1-organization-settings-closure.md | GET/PATCH organization/settings; If-Match, idempotency | version increment, read-only email, stale 409, reload |
| specs/screens/student-create.yml; docs/36-student-create-form.md | POST students; GET student | no-PESEL profile and initial course |
| specs/screens/student-add-course.yml; specs/screens/course-edit.yml; docs/35-student-add-course-form.md | POST/GET course-enrollments | separate course, masked local PKK, edit input blank |
| specs/legal/editable-training-requirements.yml; specs/legal/training-theory-exemptions.yml | declared hours and formal course rules | 1350 theory / 1800 practical declared minutes; no credit or training completion claim |

The existing backend tests remain the authority for encryption at rest, tenant isolation, rollback, formal ledger and policy semantics. This is additive browser coverage only. No app, schema, API or security rule changes. PKK/PWPW provider integration remains FROZEN_UNTIL_EXPLICIT_UNFREEZE. Initial license assignment, full reset happy path, commerce, document and other golden paths remain open; no production readiness claimed.

## CI #754 diagnostic and candidate correction

Foundation CI #753 completed 7/7 PASS on the base main, including release artifact. Candidate #754 completed 5/6 gates; original 4 browser tests passed. The three new scenarios failed in the harness: email locator did not resolve; two successful HTTP 201 student creations navigated away before Chromium could read the POST body. Corrected the email input locator and assert student persistence via authenticated GET on the resulting detail URL (retain POST status and request checks). No application or domain changes. Re-run all gates on the corrected candidate.
