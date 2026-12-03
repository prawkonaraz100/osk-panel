# BROWSER-E2E-020 — initial learning access on Student create

Status: BLOCKED_BY_UI_GAP / TEST-FIRST CANDIDATE. Refs #110. Base `2f7d2dbfe86cbef28c1c30fe689c989e5a82d16d`, merged PR #136; Implementation CI #776 (47004366593) **7/7 PASS**, Chromium **19/19**, PHP **391 / 6464 assertions**, restore and release artifact PASS, API Contract #559 (47004366576) PASS.

## Actual browser coverage audit at base

| #110 minimum path | Actual browser evidence |
| --- | --- |
| Authentication and password recovery | launch-auth.spec.js, password-recovery.spec.js: login, delivered link, one-time reset, revoked session, old/new password |
| Registration and sample Terms | launch-auth.spec.js: discovery, registration, disabled sample resolver fails closed |
| Organization settings | organization-student-course.spec.js: read/update, stale version 409 |
| Student and CourseEnrollment, manual local PKK | organization-student-course.spec.js: create Student, add course, atomic initial_course and masked PKK |
| Initial learning access at Student create | MISSING: no browser test, no control or initial_license payload |
| License and exam purchases | commerce-purchase.spec.js: authoritative pricing, order, replay, pending inventory unchanged |
| Purchase history and dashboard | history persisted and empty dashboard covered; populated dashboard mutation projection partial |
| Representative exam | commerce-lifecycle.spec.js: attempt, local station access/start and exact consumption |
| Representative formal document | resources-calendar.spec.js E2E-019: real PDF hashes, print, 60 min credit, stale state, immutable R1/R2 |
| Authorization/error/idempotency | representative unauthorized/session/version/conflict/replay cases; dedicated cross-tenant/permission UI checks remain |

Additional resource/calendar paths are covered. 004B assigns to an already-created student using POST /license-assignments. It does NOT prove initial_license inside POST /students.

## Concrete blocker

specs/screens/student-create.yml (license_assignment.confirmed_semantics and orchestration), docs/36-student-create-form.md (AC-STU-CREATE-04–08), API CreateInitialLicenseAssignmentRequest and StudentService::create already require/implement atomic initial_license. LearningAccessCoreTest::test_student_create_initial_license_is_atomic_and_server_binds_new_student_id covers backend success and rollback. However StudentCourseWorkspace.vue saveStudent only sends initial_course; its create drawer contains a note telling the operator to assign the license after creation. StudentsCourses traceability's UI wording is therefore not proof of actual materialization.

## Candidate E2E-020

Real UI registration, existing isolated two-unit stock fixture with a new exact synthetic tenant, new student drawer with optional initial assignment controls. Test requires one browser POST /students with exact initial_license data and separate contact/login identity; no follow-up POST to license-assignments or learning-accounts. Verify one student/account/assignment, same-key replay, exact unit consumed from available pool without activation, profile history after reload, duplicate learning identifier rejection 409 RESOURCE_VERSION_CONFLICT with full rollback, and real dashboard inventory 2 -> 1. No direct writes except initial test stock. Proposed accessible labels and product selection express the documented existing requirement; implementation may use equivalent accessible controls with corresponding test selectors, not bypass the UI.

This is an ordinary executable acceptance test, not skipped, not marked expected-failure, and not mocked. Expect RED at the missing initial license control on the current runtime. Later assertions are candidate scope, not passed evidence. This PR changes test code/fixture/documentation only, preserving the user's no-production-change instruction. Do not merge a failing candidate. A follow-up authorized UI implementation is necessary using the existing transaction/API and permission guards; do not implement two-step creation. No real credentials, production runtime/schema, CI gates, PKK/PWPW changes. Do not close #110 until all required coverage, fixes and immutable final RC are accepted.
