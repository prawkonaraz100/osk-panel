# 477. Calendar reschedule conflict preflight

## Goal

Dragging a planned practical lesson to another instructor/day/time or vehicle opens the existing versioned lesson editor. Previously, the editor showed the target values but only the final PATCH explained a collision. This change adds a read-only server preview before the operator saves.

## Preview behavior

- The editor requests a preview whenever the date/time, instructor, vehicle or location changes.
- The API uses the same canonical half-open resource claims, instructor-absence rules and current required-document checks as the write path.
- The current lesson's own claims are excluded from its preview. Claims belonging to every other lesson or booking remain visible.
- Conflicts identify the resource, source type and exact OSK-local interval. Expired mandatory instructor/vehicle documents block saving; near-expiry warnings remain visible but non-blocking.
- Save is disabled while the preview is pending or when known conflicts/document blockers exist.
- If the preview endpoint is unavailable, the editor explains that state and retains the existing versioned PATCH as the authoritative final validation. It does not treat an unavailable preview as availability.

## Access and isolation

The preview requires the existing `training_sessions.edit` permission and the existing scope for the exact target session. It does not require or grant `training_sessions.create`. The endpoint accepts only proposed schedule/resource fields, does not expose conflicting owner identifiers, and creates no reservations, claims, locks or persisted records.

The write still uses the existing versioned `PATCH /api/v1/training-sessions/{sessionId}`; server-side conflict validation and optimistic concurrency remain authoritative.

## Verification

- Feature tests verify that the target lesson's own claims are excluded while another lesson's student/instructor claims are reported, and that missing edit permission is denied.
- Chromium E2E drags a lesson onto a conflicting day, verifies the two resource conflicts and disabled save, moves it to a conflict-free day, and then verifies the existing versioned PATCH.
- No migration, new permission grant, notification, external provider, production/demo deployment or CRM activation.
