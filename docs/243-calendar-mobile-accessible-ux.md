# Calendar mobile accessibility and resilient UX

## Scope
- Mobile month view presents an agenda list rather than compressing seven day columns into a narrow viewport.
- Calendar period navigation supports Alt+Left / Alt+Right while focus is on the calendar surface; Escape closes the active calendar overlay.
- Calendar event loads ignore stale responses when users navigate rapidly.
- Event requests expose loading, retryable error and empty states.
- Reference-data failures are surfaced with a retry action rather than silently leaving partial filters.
- Event rendering groups visible items by date once, avoiding repeated full event scans for each month/week cell.

## Safety and compatibility
- No API or schema changes, new permissions, automatic reservations, external communications, or provider integrations.
- Existing tenant-scoped authorization and server-side conflict validation remain authoritative.
- No production/demo deployment or automatic OSK activation.

## Verification
- Chromium E2E covers the mobile agenda, keyboard navigation, bounded horizontal layout, retry after a failed event request, and the empty state.
- Full Implementation CI and API Contract Gate remain required before merge.
