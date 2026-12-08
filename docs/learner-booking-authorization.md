# Learner booking — first authorization slice

Status: proposed own-product extension; implementation in this PR limited to internal read-only course authorization. No public learner endpoint or booking mutation is enabled. Core V1 and production readiness claims are unchanged.

## Why
The calendar staff APIs authorize an active organization membership and accept a staff-selected student_id. Learner identities already exist via student_learning_accounts and AuthSessionService can issue a durable session with null membership. Do not grant staff membership or reuse the administrative booking controller for a learner.

## First slice: scope resolver
- Resolve the current durable auth session and active user; require its framework-session hash to match the server session, reject revoked sessions.
- Dedicated learner-only context in this MVP: no selected organization membership and no active staff memberships. Dual-role explicit context switching is deferred.
- Course ID is only a target selector. Join the course, current student, organization, active learner account and current login identifier through matching organization/student/user keys. Derive organization and student IDs server-side. No email matching, no authority from client IDs, no license consumption.
- Active organization, non-archived student, active learning account, non-revoked login identifier, and active course (completed/interrupted/cancelled timestamps null) are required. No cross-tenant or other-student existence disclosure: same 404 for inaccessible, terminal, or unknown course.
- Identity/eligibility resolver is a read operation only; it is not sufficient authorization for a mutation. Never persist its returned actor as a reusable grant.
- Authentication failures 401, staff context 403, inaccessible course 404. No public API registration in this slice.
- Tests: create real learning accounts and credentials, verify passwords through AuthSessionService, resolve own course, reject same-organization other student, foreign organization, unknown course, cancelled course, staff context, session hash mismatch and revoked session. No staff grants or slot mutations.

## Next slices — requirements before exposing an endpoint
1. Read-only course selector and paginated course-scoped availability projection. Publish only slots explicitly eligible for learner self-booking; existing staff availability has no verified course-category eligibility binding. Decide staff-controlled per-slot eligibility, compatible instructor/vehicle category and visibility before listing. Only minimal display fields, no other learner IDs, no PESEL/PKK, no raw staff contact data; date range bounded, Warsaw time. Do not expose existing staff list.
2. Atomic learner booking command: derive actor and course from session; never take student_id/organization_id from body. Reauthorize on every invocation including replay; replay identity must be bound to the learner and course (existing ResourceIdempotency keys are organization-scoped). Lock/revalidate active user/session/account/student/course/slot and coordinate with lifecycle lock order. Reuse shared resource claims, version checks, lifecycle and audit; do not synthesize staff membership. Verify actor-without-membership audit support and schema/guard changes first. Persist selected course binding so staff cannot formalize onto a different course. A booking is not completed training and must not credit hours.
3. UI/PWA: learner sign-in and dedicated course picker; show eligible upcoming times, submit once with If-Match and Idempotency-Key, explicit refresh/review after stale or unknown outcomes. Show own booking confirmation and school-side projection; staff retains formalization. No automatic course choice when ambiguous.
4. Cancellation/rescheduling, cutoff rules, waitlist and reminders require explicit policy; existing staff cancel is terminal and does not republish a slot. No AI or PKK/PWPW changes.

## Acceptance before learner write activation
Real PostgreSQL concurrency: two eligible learners race for a single slot, exactly one commits, loser receives safe conflict and no orphan claim. Conflicts with staff and student intervals reject atomically. Duplicate replay returns only own authorized safe response, same key with changed payload rejected, foreign user replay denied even if key known, revoked identity denied. Test stale versions, terminal/suspended/archived state, cross-tenant and same-tenant IDOR, DST, past slots, course eligibility, audit attribution, formalization exactly once, no training-hour credit until completion, responsive browser flow with actual learner and staff credentials.

Traceability: specs/screens/calendar.yml (availability_management_own_product, self_booking gap); docs/06-api-contract.md section 11; docs/08-security-compliance.md section 17; docs/13-acceptance-criteria.md AC-CAL-05; specs/security/permissions.yml (existing staff permissions untouched); specs/database/core-schema.yml (course lifecycle, student/learning account tenant relations); docs/227-current-project-status-authority.md (Core V1 / PKK freeze). Design is an OWN_PRODUCT_DECISION, not competitor evidence.
