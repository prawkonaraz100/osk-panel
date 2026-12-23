# Weekly dispatch bulk assignment preflight

## Outcome

The weekly dispatch workbench exposes the existing unassigned-lessons bulk assignment workflow without forcing operators to leave the weekly resource board. The operator opens the bulk assignment panel from the weekly unassigned queue, selects 2–20 planned practical lessons, chooses instructor and vehicle independently for each lesson, reviews the existing per-lesson preflight, and confirms one atomic assignment.

## Scope and authority

- The panel receives only the current filtered weekly dispatch projection.
- The existing `UnassignedLessonsQueue` filters to planned formal practical lessons missing an instructor or vehicle.
- Existing per-lesson `reschedule-preflight` checks resource conflicts, instructor absence and required resource documents.
- Any conflict, document blocker, failed check or stale preview blocks the whole batch.
- Existing `bulk-assign` remains authoritative and revalidates versions, claims and conflicts inside its transaction.
- Explicit operator confirmation and idempotency key remain required.
- Closing the panel or selecting/editing resources performs no write.
- No new endpoint, migration, permission, grant, persistent state or external provider is introduced.

## Verification

Chromium covers:
- successful two-lesson assignment initiated from weekly dispatch, including fresh available previews, one idempotent atomic POST and persisted versions;
- one conflicting lesson blocking the entire selected batch while the other lesson remains available and neither lesson is mutated;
- provider-call monitoring remains empty.

## Boundaries

No automatic assignment or retry, no SMS/email/push, no paid provider, no production/demo release and no OSK activation. CRM remains **NIE WYDAWAĆ**; A17 remains **OPEN**; A21 remains **BLOCKED_EXTERNAL_EVIDENCE**; default-deny is unchanged.
