# A40 — office CRM accessibility and responsive operation contract

**Status: contract only. CRM remains NIE WYDAWAĆ; A21 remains BLOCKED_EXTERNAL_EVIDENCE.**

## Goal

Close the repository-owned part of A40 for the two highest-frequency office surfaces: the main dashboard (including the A23.1/A23.2 operational cards and CRM work queue) and the calendar (including day/week timelines, instructor/vehicle boards, lesson edit/reschedule and daily-plan print view).

This is an interaction and information-accessibility contract, not a visual redesign. It must preserve existing domain behavior, authorization, tenant scope and explicit confirmation boundaries.

## Scope

### Keyboard operation

- Every action available by pointer has an equivalent keyboard-operable control. Drag-and-drop lesson rescheduling remains optional convenience; the existing explicit edit/reschedule action is the keyboard path and must produce the same editor state.
- Logical tab order follows the visible reading and task order; no keyboard trap outside an intentionally modal dialog.
- Dialogs and drawers move focus to a meaningful heading or first actionable control on open, keep focus within the modal while open, close on Escape where already supported, and restore focus to the invoking control.
- Focus indicators remain visible at every supported theme and are not obscured by sticky headers, scroll containers or calendar columns.
- Calendar navigation shortcuts must not intercept keystrokes while focus is inside inputs, selects, textareas, buttons, editable content or dialogs.

### Screen-reader semantics

- Main landmarks, page headings, dashboard cards, calendar navigation, filters, event lists and daily-plan table expose meaningful accessible names and roles.
- Dynamic loading, retry success/failure, unavailable and empty states are announced through appropriate status/alert semantics without repeatedly announcing unchanged content.
- Calendar events expose their type, local date/time, status and resource context in text; color or position alone is never the only status indicator.
- Repeated DST wall-clock times expose their UTC offset in the accessible name, matching the visible label.
- Icon-only controls have accessible names; decorative icons are hidden from assistive technology.
- Tables retain header associations and a predictable reading order at narrow widths.

### Responsive and zoom behavior

- No page-level horizontal overflow at 320, 360, 640, 768 and 1280 CSS px, including long names, labels, error messages and populated dashboard cards.
- At 200% browser zoom, controls remain operable and content reflows without clipping or loss of actions.
- Calendar-specific horizontal scrolling is allowed inside the explicitly labelled week/resource grid; it must not force the entire page to scroll horizontally.
- At narrow widths, calendar resource boards remain navigable and each event retains a readable, keyboard-accessible detail/edit action.
- Print/PDF daily-plan output excludes interactive controls and preserves readable table headers, date, organization timezone and all rows.

## Existing authority and boundaries

- Reuse existing dashboard and calendar endpoints, projections, permissions, scope authorizers and server-side validation.
- Do not add endpoints, migrations, permissions, role presets, grants, automatic activation, persistence or new background work.
- Do not change A23.1 course-attention metrics, A23.2 canonical document freshness, CRM work-queue semantics, calendar scheduling claims, If-Match behavior or audit lifecycle.
- No new notifications, SMS/e-mail/push, paid providers, payments, PKK/PWPW work, production/demo deployment or CRM activation.
- No change to A21 external evidence. Automated accessibility tests do not count as independent human screen-reader/contrast evidence.

## Acceptance

1. Chromium keyboard tests cover dashboard navigation/cards/retry and calendar navigation, filters, event detail, keyboard lesson rescheduling, modal focus entry/containment/Escape/restoration, and daily-plan print controls.
2. Accessibility assertions cover landmarks, heading hierarchy, accessible names, table headers, status/error announcements and non-color status text.
3. Responsive browser tests cover 320/360/640/768/1280 CSS px and 200% zoom for dashboard and calendar populated/error/empty states.
4. Calendar tests cover both occurrences of a repeated DST wall-clock time and verify visible and accessible offset labels agree.
5. Tests use synthetic data and prove unauthorized dashboard domains remain omitted; accessibility changes must not expose hidden counts or record data.
6. Existing backend, frontend, API Contract Gate, traceability, secret scan, PostgreSQL and browser gates remain enabled and unchanged. Full Implementation CI and API Contract Gate must pass on the same final SHA before merge.
7. Record the remaining manual screen-reader, contrast and real-operator review as external acceptance evidence; do not mark A40 fully closed until that evidence is independently completed.

## Delivery sequence

1. Merge this contract/specification PR after full exact-head CI and API Contract Gate.
2. Implement the shared interaction/accessibility corrections for dashboard and calendar in a separate PR, with no domain or authorization changes.
3. Run exact-head Implementation CI and API Contract Gate; fix any failures at source.
4. Keep CRM **NIE WYDAWAĆ** and A21 **BLOCKED_EXTERNAL_EVIDENCE** until all independent release conditions are satisfied.


## Implementation follow-up — calendar event semantics and DST folds

The calendar implementation must name each event with its type, OSK-local civil date and time, lifecycle status, and available resource context. When two events occupy the same local wall-clock minute on opposite sides of a DST fold, both visible event times and their accessible names include the corresponding UTC offset. The daily-plan table exposes a named table and explicit column-header scope.

The browser regression runs with the device timezone set to `America/Los_Angeles` while the synthetic OSK uses `Europe/Warsaw`. It creates two non-overlapping instants that both display as 02:30 local time on the autumn transition date and verifies that the offsets remain distinguishable in the calendar and assistive-technology names. This is repository-owned automated evidence only; it does not replace independent manual screen-reader, contrast or real-operator review.

## Implementation follow-up — keyboard lifecycle for lesson rescheduling

The existing explicit “Edytuj / przesuń jazdę” action is the keyboard-equivalent path for optional drag-and-drop. The lesson editor now participates in the calendar modal lifecycle: after its authoritative read completes, focus moves to the first enabled field; the close button and all other enabled controls remain in the Tab sequence; Tab and Shift+Tab wrap within the dialog; Escape closes without issuing a write and returns focus to the exact invoking action. The editor dialog itself has a programmatic focus target while its data is loading.

The Chromium regression opens the editor from the instructor week planner using Enter, verifies initial field focus, both ends of the focus loop, Escape without a PATCH, and trigger restoration. Existing If-Match reschedule tests remain unchanged. This automated evidence does not replace independent manual screen-reader, contrast or real-operator review; A40 is not fully closed.

## Implementation follow-up — narrow operator layout and 200% effective zoom

At effective CSS viewport widths of 320 and 360 px, the dashboard calendar card no longer clips long event titles with a single-line ellipsis. The instructor day agenda changes its four compact metrics to a two-column layout at widths up to 380 px, preserving readable labels, and its explicit lesson-edit action occupies the available width. The lesson editor uses border-box sizing and a viewport-bounded width so its padding cannot push the dialog beyond a narrow screen.

The Chromium regression creates a long-named formal lesson, verifies the full title in the dashboard and instructor day agenda, checks page-level overflow at both effective widths, verifies the mobile edit action geometry and metric columns, opens the editor with Enter, checks that the editor stays within the 320 px viewport and confirms Escape returns focus without saving. A 320/360 CSS-pixel viewport represents the available content width at 200% zoom on a 640/720 CSS-pixel viewport; the test does not claim to control the browser's native zoom setting.

Calendar-specific scrolling remains contained within the existing resource/week grids. This follow-up does not alter event projection, scheduling, permissions, If-Match, audit or API behavior. Manual review at actual browser zoom and with assistive technology remains external evidence; A40 is not fully closed.

## Implementation follow-up — dispatch board screen-reader semantics

The daily dispatch board exposes its changing summary as a named group with polite, atomic announcements. Each instructor and vehicle lane is a named group containing the resource identity and lesson count. Each lesson detail action exposes the existing event accessible name: event type, title, OSK-local date/time, lifecycle status and available resource context. Missing instructor/vehicle assignments remain explicit text, not color-only signals.

Chromium asserts the named resource groups, event action name and summary live-region semantics. Drag-and-drop remains optional; the explicit edit/assign action remains the keyboard path. This is a presentation-only change over the existing tenant-scoped calendar projection: no API, permission, scheduling claim, persistence or domain mutation changed. Manual screen-reader, contrast and real-operator review remain external evidence; A40 is not fully closed. CRM remains **NIE WYDAWAĆ** and A21 remains BLOCKED_EXTERNAL_EVIDENCE.


## Implementation follow-up — weekly dispatch semantics

The weekly dispatch workbench now exposes its changing summary as an atomic polite live region. Instructor and vehicle perspectives identify the controlled group, each resource group announces its identity, lesson count and workload, and each local-day group announces the seven-day dispatch totals including missing instructor/vehicle counts. Unassigned lessons retain explicit missing-resource text and expose the existing event context; edit/assign actions use event-specific accessible names rather than repeated generic labels.

Chromium verifies these names and relationships in the existing synthetic weekly-dispatch flow. The change is presentation-only over the existing tenant-scoped event projection: no endpoint, permission, grant, schedule claim, persistence, or write behavior changes. Manual screen-reader, contrast and real-operator review remain external evidence; A40 is not fully closed. CRM remains **NIE WYDAWAĆ** and A21 remains **BLOCKED_EXTERNAL_EVIDENCE**.
