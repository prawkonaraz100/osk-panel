# Internal calendar waitlist

The waitlist is an internal office workflow. It is not a learner-facing booking promise and does not reserve a slot when an office user proposes a match.

## Data contract

- `calendar_waitlist_entries` stores tenant-scoped requests, FIFO position, time/instructor/vehicle preferences, immutable candidate-consent evidence, lifecycle status and an optional proposed availability slot.
- `calendar_waitlist_events` stores append-only before/after snapshots with actor membership and request correlation.
- Consent evidence type, immutable evidence reference, consent text version, timestamp and capturing membership are mandatory before an entry is inserted; the transaction rolls back without evidence.
- Office-created offers use an organization TTL (default 120 minutes, configurable from 15 to 1440 minutes). Expiry returns the entry to `waiting` without changing its FIFO position.
- Instructor and vehicle preferences are tenant/category validated and applied to suggestions and offers.
- Manual priority changes require a reason and are retained in the append-only event history.
- Entries are cancelled, never physically deleted. Event rows cannot be updated or deleted.
- A proposed slot is a manually created offer only. A separate, explicit office confirmation must revalidate slot version and resource/course eligibility before any booking is created.
- No SMS, email, push or paid provider is part of this feature. User-visible notices are internal panel notifications only.

## Controlled Stage 5

The package is registered independently under `database/migration-plan/stage5-calendar-internal-waitlist-*`. It requires the shared PostgreSQL migration lock and explicit `preflight`, `expand` and `validate` phases. Default Laravel migration discovery remains disabled. Automatic destructive rollback is forbidden.

The schema is not activated by this change. No migration is run against production or demo.


## Wypełnianie zwolnionego terminu po odwołanej jeździe

W szczegółach przyszłej, odwołanej jazdy biuro może sprawdzić kandydatów z istniejącej kolejki FIFO. Projekcja obejmuje wyłącznie aktywne zgłoszenia i aktywne kursy w tej samej kategorii; preferowany przedział musi przecinać się z dokładnym terminem odwołanej jazdy. Wynik jest tenant-scoped i ograniczony do 100 pozycji. Termin jest oferowany tylko wtedy, gdy nadal nie ma kolizji planowanych jazd dla instruktora lub pojazdu.

Wybór kandydata nie zapisuje oferty, rezerwacji ani nowej jazdy i nie zmienia kolejki. Otwiera istniejący formularz tworzenia jazdy z kursantem, kursem, czasem, instruktorem, pojazdem i lokalizacją z odwołanej jazdy. Biuro musi sprawdzić podgląd konfliktów i ręcznie zapisać jazdę. Istniejące uprawnienie training_sessions.create, preflight i transakcyjne kontrole zasobów pozostają źródłem prawdy; nie dodano grantów ani automatycznego przypisania. Brak kandydatów jest jawnie komunikowany. Ponieważ projekcja jest tylko odczytem, zmiany grafiku między wyświetleniem kandydatów a zapisem są rozstrzygane przez istniejący preflight i zapis jazdy.

Przepływ nie wysyła SMS, e-mail ani powiadomień push i nie integruje płatnych dostawców.
