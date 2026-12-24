# 609. Kalendarz — zamknięcie traceability retencji kolejki i legal hold

## Decyzja

Po audycie kodu, kontraktu prywatności i testów pozycja retencji waitlisty kalendarza jest kompletna w repozytorium. Zmiana zamyka wyłącznie pozostawiony status traceability `IN_PROGRESS`; nie dodaje nowej ścieżki retencji ani nie uruchamia żadnej operacji na danych.

## Łańcuch traceability

- **Evidence i reguły:** `docs/calendar-internal-waitlist.md`, `specs/privacy/retention-schedule.yml` oraz `specs/privacy/retention-executor.yml`.
- **Dane:** `calendar_waitlist_entries`, `calendar_cancelled_lesson_offers`, `calendar_waitlist_consent_evidence`, `calendar_waitlist_events`, `course_enrollments` i `data_retention_execution_runs`.
- **Use case:** `CalendarWaitlistRetentionService` obsługuje tenant-scoped legal hold i trzy jawnie dozwolone klasy redakcji; `RetentionExecutor` egzekwuje wersję polityki, cutoff wyliczany po stronie serwera, confirmation token, ograniczenie liczby wierszy i blokadę wykonania.
- **Uprawnienia:** POST/DELETE legal hold wymagają jednocześnie `calendar.manage.organization` oraz `students.view`; membership aktora i wpis muszą należeć do tej samej organizacji.
- **UI/API:** istniejący panel waitlisty prezentuje stan hold; zmiana hold używa audytowanych endpointów `POST/DELETE /api/v1/calendar/waitlist/{entryId}/retention-hold`. Executor pozostaje uprzywilejowanym poleceniem CLI, nie endpointem HTTP.
- **Acceptance:** testy poniżej pokrywają granice czasu, izolację tenantów, hold, audyt, idempotencję i nieodwracalność redakcji.

## Zweryfikowane granice retencji

1. Kontakt i notatka wpisu oraz referencje kursanta/kursu w powiązanych ofertach odwołanych jazd są anonimizowane dopiero po upływie 30 dni od późniejszego z: zamknięcia wpisu i zakończenia ostatniej aktywnej relacji kursanta z kursem. Historia FIFO i lifecycle pozostają.
2. Dowód zgody i migawki audytowe mają niezależne okresy 36 miesięcy liczone od własnych timestampów. Redakcja jest jednokierunkowa; rekordy i identyfikatory zdarzeń nie są fizycznie usuwane.
3. Legal hold blokuje wszystkie trzy klasy. Nałożenie i zdjęcie hold zapisuje członka organizacji, uzasadnienie/stan oraz zdarzenie audytowe.
4. Executor nie działa automatycznie. Jest domyślnie wyłączony, wymaga jawnego uprzywilejowanego uruchomienia, wersji polityki i potwierdzenia; klasy waitlisty nie są dodane do harmonogramu.
5. Obecny model waitlisty wiąże wpis z `student_id`, a nie z leadem CRM. Jeśli przyszły model doda `lead_id`, aktywna relacja lead musi zostać włączona do kotwicy retencji przed użyciem.

## Dowody testowe w repozytorium

- `CalendarInternalWaitlistTest::test_waitlist_contact_retention_waits_for_30_days_and_all_student_relationships_then_is_idempotent` — granica 30 dni, wszystkie relacje kursowe, oferty odwołanych jazd, brak redakcji dowodu zgody wraz z kontaktem oraz idempotencja.
- `CalendarInternalWaitlistTest::test_waitlist_consent_evidence_is_separately_retained_for_36_months_and_legal_hold_is_audited` — granica 36 miesięcy, blokada każdej klasy przez hold, audyt nałożenia/zdjęcia, wykonanie po zdjęciu hold, idempotencja oraz zakaz fizycznego usunięcia i cofnięcia redakcji.
- `CalendarInternalWaitlistTest::test_waitlist_legal_hold_requires_both_scoped_grants_and_cannot_cross_tenant` — niezależna odmowa dla każdego wymaganego grantu, próba między organizacjami i brak mutacji po odmowie.
- `CalendarInternalWaitlistTest::test_acceptance_wins_a_real_postgres_lock_race_against_background_expiry` oraz `::test_background_expiry_wins_a_real_postgres_lock_race_and_acceptance_cannot_book_twice` — odrębne sesje PostgreSQL i oba porządki wygrania wyścigu akceptacja/wygaśnięcie oferty.
- `PrivacyRetentionPolicyTest` — jawne zegary 30 dni/36 miesięcy i blokowanie kwalifikacji przez legal hold.
- `RetentionExecutorContractTest` — allowlista klas, jawny command, brak HTTP route i brak harmonogramu dla `retention:run`.

Kontrolowany pakiet Stage 5 ma osobne fazy preflight, expand i validate. Samo zamknięcie traceability nie uruchamia migracji ani executora.

## Zakres wyłączony

Bez automatycznego harmonogramu retencji, bez zmian danych produkcyjnych/demo, bez aktywacji CRM, bez SMS/e-mail/push, bez dostawców zewnętrznych i bez zmian PKK/PWPW. CRM pozostaje **NIE WYDAWAĆ**; A17 pozostaje **OPEN**; A21 pozostaje **BLOCKED_EXTERNAL_EVIDENCE**.

## Wynik

Pozycja retencji kolejki i legal hold spełnia łańcuch `evidence -> requirement -> data -> API/use case -> permission -> UI -> acceptance test`. Status traceability może być `IMPLEMENTED` po przejściu obu wymaganych bramek CI dla tego PR.
