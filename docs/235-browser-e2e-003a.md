# BROWSER-E2E-003A — resources and scheduling
Status: CANDIDATE. Refs #110. Base verified main `eefc2ac39a2211b61982a8f685908246400a4610`, Implementation CI #756 7/7 PASS (including release artifact). Acceptance requires exact-head PR CI and post-merge CI.

Five new Chromium tests, total 12 if passing:
- E2E-008 location create/edit and reload, version/ETag boundary (specs/screens/locations.yml; docs/72-school-locations-create-form.md; docs/73-school-locations-edit-form.md).
- E2E-009 instructor create/edit, category B and location assignment, no implicit panel login (specs/screens/staff-create.yml; specs/screens/staff-edit.yml).
- E2E-010 vehicle create/edit and preserved category/location (specs/screens/vehicle-create.yml; specs/screens/vehicle-edit.yml).
- E2E-011 formal practical driving lesson through calendar, local Warsaw date/time conversion, one persisted planned training-session projection (specs/screens/calendar-add-event.yml; docs/125-core-v1-calendar-training-hour-ledger-closure.md).
- E2E-012 overlapping instructor/vehicle/location with different student rejected (409 CALENDAR_RESOURCE_CONFLICT), adjacent interval permitted, only successful sessions visible/persisted (docs/adr/0008-calendar-resource-conflict-boundary.md).

Each test registers its own synthetic owner; calendar fixtures create resources and formal courses through real UI. No mocks, direct database fixtures, or application changes. Browser clock is fixed for calendar only; server clock is unchanged. Planned sessions are not completed hours. The training session attendance/completion interface is absent on this baseline; TRAINING-SESSION-UI-001 then BROWSER-E2E-003B must cover it separately before claiming 13 browser paths. Conflict scenario tests shared instructor/vehicle/location together, not each independently; individual resource guarantees remain covered by backend tests. PKK/PWPW provider integration remains frozen. No production readiness claim.

## CI #757 correction

Initial CI: five non-browser gates PASS; Chromium 10/12 PASS (all seven existing scenarios and three resource scenarios). Both calendar tests stopped before POST at the duration-field accessible-name locator. Use the existing exact duration placeholder `01:00` within the dialog. Also align the success assertion with the actual `.flash.success` element (which has no status role). All POST, resource-conflict, interval, and persistence assertions remain. No production code change; rerun full CI.
