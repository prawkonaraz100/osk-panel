# OSK operating system / CRM roadmap — product proposal (2026-12-08)

Status: proposed roadmap; product owner direction confirmed on 2026-12-08: strong OSK CRM first, AI deferred. Detailed implementation requirements remain subject to design and acceptance. This document does not reopen Core V1 closure, change legal/domain authority or authorize deployment. A scope-specific design/permission/API/test spec must precede implementation of each new capability.

## Verified baseline

- main: `b340c727ebbf8de6709add61b9b96c30dc5df6a3`; [CI #799](https://github.com/prawkonaraz100/osk-panel/actions/runs/47121514789) 7/7, 399 PHP tests / 6713 assertions, Chromium 26/26, isolated restore PASS.
- [Immutable artifact](https://github.com/prawkonaraz100/osk-panel/actions/runs/47121514789/artifacts/15730718286), inner tar.gz SHA-256 `00dae32e58a23eca21ade5b5951cdb97d8a4f46f6039b7d947887700192e47f8` verified independently. Artifact is not a deployment.
- [#110](https://github.com/prawkonaraz100/osk-panel/issues/110) accepted minimum UI productization completed. [#106](https://github.com/prawkonaraz100/osk-panel/issues/106) remains open, nine external evidence classes unproven; pinned to a different historical artifact; do not retarget without authorization.
- #140 dashboard fix and #145 dual-renderer compatibility are merged. V1 default, existing V2 supported. Existing demo host access blocked; deployed commit unknown. Do not write to demo or production.
- #146 `17f42426ed454c7855ee74f1218ede672a6a0a98`, [CI #802](https://github.com/prawkonaraz100/osk-panel/actions/runs/47125595183) 6/6, 399 PHP tests / 6713 assertions, Chromium 27/27. Draft, not merged. Actual theory completion and stale ETag 409 recovery, 15+20=35 minutes, no blind retry. Planning new theory sessions still missing from UI.
- #141 first-document wording: separate draft, older base, fresh regression needed. #142 B activation: conflict, renderer/service already on main; isolate future fresh-catalog activation if explicitly approved; used V1 remains immutable. #143 and #144 CI-only historical proof: retain, never merge; proposed archival/closure only by owner. No PR state or code changes in this audit.

## Product goal and truth boundary

A vertical CRM/operations platform for driving schools, not a generic ERP. Own the complete customer lifecycle from enquiry through training, payment, exam and alumni referral; reduce calls, empty slots, arrears and administrative work. The core is an admin application, not yet a full customer acquisition, self-service and business-management CRM.

**Current product scope: CRM without AI.** No LLM integration, AI assistant, model-based scoring, prediction or recommendation engine in this roadmap. Conventional automation (explicit rules, reminders, scheduled jobs, templates, calculated KPIs and operator-controlled workflows) remains in scope. Reconsider AI only after a separate product-owner decision; no AI scaffolding or dependency now.

Status meanings: **core** = implemented runtime/UI with representative tests where available; **partial** = foundation/API or limited UI, not complete workflow; **unverified** = no sufficient evidence of a complete feature in inspected artifact/routes; **external** = real providers/target/policy still required. Test counts are not feature percentages.

| Area | Baseline | Target / gap |
|---|---|---|
| Identity / access | core: tenant isolation, RBAC, session/recovery | invitations/activation journeys, multi-membership UX, MFA/passkey assessment, mobile role views |
| Sales CRM | unverified: no dedicated lead/pipeline workflow in inspected modules/routes | enquiries, sources, consent, pipeline, follow-up, offers, enrolment conversion, lost reasons |
| Customer 360 | partial: student, course, finance, learning and progress | unified timeline, communication, tasks, tags, segmentation, guardian relationship with explicit authorization |
| Self-service onboarding | partial: admin creates course; registration is OSK account | public course offers, enrolment, contract/signature workflow, deposit, document requests, guardian when applicable |
| Scheduling | partial: availability, booking, formalization, overlap guards; admin driving UI | instructor availability UI, recurring availability, booking rules, self-service, waitlist, cancellation/reschedule, notification |
| Training | partial: practical completion tested; existing theory completion draft | theory planning/group attendance, instructor mobile view, corrections, competency feedback and course completion |
| Learning/exams | core/partial: access/license/exam inventory and representative execution | integrated learner experience, reliable data handoff, remedial recommendations, outcome tracking; no unverified official exam feed |
| Finance | partial: charges, payments, reversals, summary; OSK platform orders separate | packages/installments, receivables, automated reconciliation, receipts/invoices via verified integration, refunds, costs/profit, accountant export |
| Fleet/staff | partial: staff, vehicles, locations, vehicle documents, permissions | maintenance, insurance/inspection reminders, downtime, mileage/fuel/costs, working time, settlement/payroll export |
| Communication | partial: audit/activity/notifications/outbox | consent-aware email/SMS/push, templates, inbound contact history, delivery state, retries, opt-out |
| Documents / compliance | partial: immutable PDF revisions, formal records, local PKK | completion UX, access/download, retention, versioned real legal docs; PWPW explicitly frozen |
| Management reporting and automation | partial: dashboard projections and outbox | calculated KPIs, deterministic action queue, configurable reminders, reporting and drill-down into source records; no AI |
| Integrations / migration | partial: versioned API | CSV import dry run/dedup/rollback, export, verified webhooks, calendar sync, provider adapters |
| Production | external: CI and restore harness only | hosted pilot, real backup/PITR, monitoring/paging, secrets, pricing/terms, support and SLA |

## Market benchmark (public vendor claims, not hands-on verification)

Reviewed 2026-12-08: [Centrum OSK](https://centrumosk.pl/funkcje) advertises booking, notifications and payments; [OSKAdmin](https://oskadmin.pl/aplikacja/dla-kursantow) mobile schedule, reports and self-service; [mojeosk](https://www.moje-osk.pl/) web/PWA booking and payments ledger; [jazda OSK](https://osk.jazda.io/) discovery and online acquisition; [Drivioo](https://www.drivioo.pl/) learner/instructor/admin workflows, payments and analytics; [Driving School Manager](https://drivingschoolmanager.com/features) UK public sites, portals, scheduling and payments. These are comparison dimensions, not audited parity or superiority. No competitor code/assets copied.

## Prioritized delivery plan

- **P0 / stabilization (next):** independent review #146; fresh-base #141 validation; settle #142 intent; preserve #143/#144 evidence; regain isolated demo access. Pilot release acceptance only with actual UI smoke and rollback plan. No automatic merges, deployments or new provider activation.
- **P1 / booking MVP:** use existing AvailabilitySlotService and conflict/claim invariants. First admin/instructor UI for publish/edit/book/cancel/formalize; then learner identity and course-scoped self-service PWA; then reminders, waitlist and mobile instructor workflow. Two learners race for a single slot: one succeeds, loser gets actionable conflict, no orphan claims; deny foreign tenant and foreign student; Warsaw DST; cancel/reschedule, audit and idempotency; formalization produces exactly one session. No reuse of admin credentials by learners. Decide cancellation windows, instructor/vehicle assignment and eligibility before writes.
- **P1 / CRM acquisition:** lead/contact model separate from formal student and enrolment, intake forms, pipeline, tasks and conversion without duplicate customer. Consent and attribution, import validation, public offers and enquiry handoff. No unsolicited automation or mandatory marketing consent.
- **P1 / money and communication:** course packages and due dates, arrears dashboard; email/SMS/push delivery with opt-out, outbox deduplication and tenant limits; provider-neutral payment intent plus verified signed webhook, reconciliation/refunds; separate OSK subscription purchases from learner charges. Real invoices/accounting via validated integrations; KSeF applicability to be independently verified before design.
- **P2 / owner cockpit:** costs by car/instructor/course, capacity utilization, overdue amounts, sales conversion and cash-flow schedules based on known receivables and costs. Fleet maintenance and downtime, shift/settlement export; role-specific dashboards and support for branches.
- **P2 / workflow automation:** deterministic action queue (unpaid installment, free capacity, expiring document, training inactivity). Configurable thresholds, opt-out, evidence links, timestamps, deduplication, delivery history and explicit authorization for material actions. No AI or model-based decisions.
- **Parallel external pilot track:** real Terms/pricing and test payment account, stable separate test environment, restore drill, monitoring, user training, legal review for applicable training/document obligations. #106 stays untouched until explicit release retarget and real evidence. PKK/PWPW frozen pending authoritative contract.

## Delivery order and release slices

1. Stabilize the existing Core: review #146, validate #141, complete theory planning UI and establish a verified isolated demo. Keep PDF V1 default and PWPW frozen.
2. Booking MVP: school/instructor availability UI, then learner self-service and cancellation rules. Reuse existing backend before extending schema or API.
3. Sales CRM: leads, contacts, tasks, pipeline, offers and conversion to existing student/course records. Customer 360 timeline with explicit source-of-truth links.
4. Payments, receivables and communication: installments, due dates, reconciliation, notifications and verified provider integrations.
5. Operational management: mobile instructor workflow, fleet, staff, costs and owner reports. Extend customer self-service and referral workflows according to pilot feedback.

Deliver complete vertical slices through existing PR/CI discipline, not parallel unfinished modules. Release priority remains subject to product-owner acceptance. AI explicitly outside this delivery plan.

## Success measures and acceptance

Baseline with consenting pilot schools before targets: lead-to-enrolment conversion, time-to-first-response, bookings self-served, hours of admin per week, utilization = booked eligible minutes / published eligible minutes, cancellation/no-show rate, arrears aging, gross contribution per course (collected revenue less allocated direct costs with defined rules), days to course completion, support incidents and retention. Do not invent baseline values. Validate both solo OSK and multi-instructor/multi-location workflows. Each milestone has synthetic positive/negative authorization, concurrency, error recovery, audit, immutable records, mobile UX and exact-head CI evidence. No claim of production readiness from CI.

## Architecture recommendation

Retain Laravel/PHP 8.5 modular monolith, Vue 3/TypeScript, PostgreSQL, Redis and S3-compatible storage. Add role-specific PWA surfaces on shared API; no second source of truth. Use outbox/queues for integrations, idempotent jobs, explicit tenant scopes and auditable state transitions. Consider router/state consolidation when shared UI grows; split services only on measured scaling/isolation requirements. Native apps only after PWA pilot identifies material gaps.
