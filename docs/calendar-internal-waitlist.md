# Internal calendar waitlist

The waitlist is an internal office workflow. It is not a learner-facing booking promise and does not reserve a slot when an office user proposes a match.

## Data contract

- `calendar_waitlist_entries` stores tenant-scoped requests, FIFO position, time/instructor/vehicle preferences, separately stored candidate-consent evidence (one-way redaction after 36 months), lifecycle status and an optional proposed availability slot.
- `calendar_waitlist_events` stores append-only before/after snapshots with membership/system actor and request correlation; only 36-month one-way evidence redaction is allowed.
- Consent evidence type, immutable evidence reference, consent text version, timestamp and capturing membership are mandatory before an entry is inserted; the transaction rolls back without evidence.
- Office-created offers use an organization TTL (default 120 minutes, configurable from 15 to 1440 minutes). Expiry returns the entry to `waiting` without changing its FIFO position.
- Instructor and vehicle preferences are tenant/category validated and applied to suggestions and offers.
- Manual priority changes require a reason and are retained in the audit history; event snapshots are redacted after 36 months.
- Entries and event rows are never physically deleted. Event rows otherwise remain immutable; after 36 months the privileged executor may perform only one-way redaction of actor and before/after snapshots.
- A proposed slot is a manually created offer only. A separate, explicit office confirmation must revalidate slot version and resource/course eligibility before any booking is created.
- No SMS, email, push or paid provider is part of this feature. User-visible notices are internal panel notifications only.

## Background offer expiry

`calendar:waitlist:expire --limit=100` runs every minute through the application scheduler and does not depend on an HTTP request. Each batch is bounded (1–500), locks candidate rows inside tenant-scoped transactions, and transitions only offers that remain `offered` and whose TTL has elapsed. Ordinary offers return to the same FIFO position; cancelled-lesson offers are marked expired while their waitlist entry remains in its existing queue state. Repeated or overlapping runs are safe. Audit events use the explicit `calendar_waitlist_expiry` system actor with no staff membership attribution.

Audit snapshots are minimized before they enter the 36-month evidence stream: student identifiers, course-enrollment identifiers and free-text notes are excluded for office actions and both background-expiry paths. The immutable source expiry timestamp on a cancelled-lesson offer is never rewritten to simulate elapsed time; tests advance the application clock past the persisted TTL.

The reverse lock-winner regression is intentionally bound to two explicitly named PostgreSQL connections (`waitlist_expiry_lock` and `waitlist_acceptance_lock`). It asserts distinct `pg_backend_pid()` values, verifies `lock_timeout` on the acceptance session, routes the real HTTP acceptance request through that exact default connection, and requires PostgreSQL's lock-timeout error while expiry holds the entry row. This replaces the earlier implicit-default-session setup, which let the HTTP request complete without proving that the request was waiting on the independently held row lock; the historical failures were in this same regression and did not indicate a separate migration, retention, or Chromium failure.

Regression coverage:
- `CalendarInternalWaitlistTest::test_background_expiry_returns_ordinary_offer_to_fifo_without_http_and_is_idempotent` verifies no-request expiry, original FIFO position, system actor and safe repeat execution.
- `CalendarInternalWaitlistTest::test_background_expiry_marks_cancelled_lesson_offer_with_system_actor` verifies cancelled-lesson TTL expiry, immutable source timestamp and minimized system audit snapshot.
- `CalendarInternalWaitlistTest::test_acceptance_wins_a_real_postgres_lock_race_against_background_expiry` and `::test_background_expiry_wins_a_real_postgres_lock_race_and_acceptance_cannot_book_twice` exercise both lock winners on separate PostgreSQL sessions. When expiry wins, the acceptance request on the other PostgreSQL session is proven blocked by the entry-row lock (bounded by a 150 ms lock-timeout assertion); after expiry commits, a fresh acceptance attempt receives 409. The original FIFO position remains, the slot remains available/version 1, exactly one system-expiry event exists and no acceptance event is written.


## Controlled Stage 5

The package is registered independently under `database/migration-plan/stage5-calendar-internal-waitlist-*`. It requires the shared PostgreSQL migration lock and explicit `preflight`, `expand` and `validate` phases. Default Laravel migration discovery remains disabled. Automatic destructive rollback is forbidden.

The schema is not activated by this change. No migration is run against production or demo.


## Wypełnianie zwolnionego terminu po odwołanej jeździe

W szczegółach przyszłej, odwołanej jazdy biuro może sprawdzić kandydatów z istniejącej kolejki FIFO. Projekcja obejmuje wyłącznie aktywne zgłoszenia i aktywne kursy w tej samej kategorii; preferowany przedział musi przecinać się z dokładnym terminem odwołanej jazdy. Wynik jest tenant-scoped i ograniczony do 100 pozycji. Termin jest oferowany tylko wtedy, gdy nadal nie ma kolizji planowanych jazd dla instruktora lub pojazdu.

Wybór kandydata nie zapisuje oferty, rezerwacji ani nowej jazdy i nie zmienia kolejki. Otwiera istniejący formularz tworzenia jazdy z kursantem, kursem, czasem, instruktorem, pojazdem i lokalizacją z odwołanej jazdy. Biuro musi sprawdzić podgląd konfliktów i ręcznie zapisać jazdę. Istniejące uprawnienie training_sessions.create, preflight i transakcyjne kontrole zasobów pozostają źródłem prawdy; nie dodano grantów ani automatycznego przypisania. Brak kandydatów jest jawnie komunikowany. Ponieważ projekcja jest tylko odczytem, zmiany grafiku między wyświetleniem kandydatów a zapisem są rozstrzygane przez istniejący preflight i zapis jazdy.

Przepływ nie wysyła SMS, e-mail ani powiadomień push i nie integruje płatnych dostawców.


## Retencja i legal hold

Dowód zgody jest przechowywany w osobnej tabeli `calendar_waitlist_consent_evidence`, niezależnie od danych kontaktowych wpisu. Po zakończeniu wpisu i zakończeniu wszystkich aktywnych kursów kursanta powiązanych z wpisem, po 30 dniach uprzywilejowany executor anonimizuje `student_id`, swobodną notatkę oraz identyfikatory kursanta/kursu w powiązanych ofertach odwołanych jazd, zachowując wpis FIFO/lifecycle i historię audytową. Dowód zgody jest redagowany osobno po 36 miesiącach od `event_at`; ta operacja nie przywraca ani nie usuwa stanu kontaktu. Dowody audytowe są przechowywane oddzielnie w `calendar_waitlist_events`; po 36 miesiącach aktor i migawki zdarzenia są jednokierunkowo anonimizowane, bez fizycznego usuwania zdarzenia. Wszystkie trzy klasy są wyłączone z automatycznego harmonogramu i wymagają jawnego, uprzywilejowanego uruchomienia executora.

Legal hold można jawnie nałożyć z uzasadnieniem i zdjąć przez endpointy `POST/DELETE /api/v1/calendar/waitlist/{entryId}/retention-hold`. Każda zmiana zapisuje aktora będącego członkiem tej samej organizacji i zdarzenie w `calendar_waitlist_events` (bez fizycznego usuwania; po 36 miesiącach wyłącznie jednokierunkowa redakcja). Hold blokuje wszystkie trzy klasy retencji (kontakt, dowód zgody i dowody audytowe). Redakcja dowodu zgody i migawek audytowych jest jednokierunkowa i chroniona triggerami; wpis waitlisty oraz historia nie są fizycznie usuwane.


Uwaga zakresu relacji: bieżący model waitlisty ma wyłącznie powiązanie `student_id`; nie ma `lead_id`. Dlatego aktywność relacji jest liczona dla wszystkich `course_enrollments` tego kursanta, a nie dla nieistniejącego bezpośredniego powiązania CRM lead. Jeżeli model otrzyma w przyszłości `lead_id`, jego aktywna relacja musi zostać dodana do kotwicy retencji przed użyciem tej relacji przez waitlistę.
