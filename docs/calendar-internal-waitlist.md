# Internal calendar waitlist

The waitlist is an internal office workflow. It is not a learner-facing booking promise and does not reserve a slot when an office user proposes a match.

## Data contract

- `calendar_waitlist_entries` stores tenant-scoped requests, FIFO position, preference window, status and an optional proposed availability slot.
- `calendar_waitlist_events` stores append-only before/after snapshots with actor membership and request correlation.
- Entries are cancelled, never physically deleted. Event rows cannot be updated or deleted.
- A proposed slot is an offer only. A separate, explicit office confirmation must revalidate slot version and resource/course eligibility before any booking is created.
- No SMS, email, push or paid provider is part of this feature. User-visible notices are internal panel notifications only.

## Controlled Stage 5

The package is registered independently under `database/migration-plan/stage5-calendar-internal-waitlist-*`. It requires the shared PostgreSQL migration lock and explicit `preflight`, `expand` and `validate` phases. Default Laravel migration discovery remains disabled. Automatic destructive rollback is forbidden.

The schema is not activated by this change. No migration is run against production or demo.
