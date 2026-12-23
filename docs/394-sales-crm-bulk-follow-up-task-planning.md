# 394. Masowe planowanie zadań kontaktowych w Sales CRM

Status: implementacja i automatyczne kryteria odbioru domknięte w PR A30. Podstawowy przepływ UI, istniejące komendy taskowe i test Chromium były już obecne na bazowym main; PR A30 dodaje regresję wyścigu kwalifikowalności i formalizuje traceability. CRM pozostaje **NIE WYDAWAĆ**; A17 pozostaje **OPEN**; A21 pozostaje `BLOCKED_EXTERNAL_EVIDENCE`.

## Cel

Operator może zaplanować ten sam follow-up dla kilku wybranych leadów bez otwierania każdego rekordu i powtarzania formularza zadania.

## Zakres i zachowanie

- Wybór wykorzystuje istniejące zaznaczanie rekordów na aktualnie załadowanej stronie (maksymalnie 50); nie obejmuje innych stron ani ukrytych wyników.
- Masowa operacja jest widoczna wyłącznie z istniejącymi uprawnieniami `sales_lead_tasks.view` i `sales_lead_tasks.manage`.
- Operator jawnie podaje treść zadania, termin lokalny OSK i jednego aktywnego wykonawcę oraz potwierdza liczbę wybranych leadów.
- Zadania mogą być tworzone wyłącznie dla otwartych leadów w etapach `new`, `contacted`, `qualified`, `offer_sent`. Lead zamknięty, utracony, wycofany lub zapisany do kursu nie otrzymuje nowego zadania.
- Dla każdego leada UI wywołuje istniejący `POST /api/v1/sales/leads/{leadId}/tasks` osobno, z unikalnym `Idempotency-Key`. Backend nadal egzekwuje tenant scope, bieżące uprawnienia, aktywność leada i wykonawcy oraz zapis audytu/outbox/lifecycle.
- Błąd jednego rekordu nie zatrzymuje pozostałych. UI podaje liczbę sukcesów i rekordy do ręcznej weryfikacji. Nie wykonuje automatycznych ponowień.
- Zaznaczenie czyści się po odświeżeniu listy, zmianie filtrów/strony oraz po zakończonej operacji.
- Przy braku uprawnienia do przypisywania leadów operator nadal może korzystać z selekcji i masowego planowania zadań, jeśli ma oba uprawnienia taskowe.

## Granice

- Brak nowego endpointu, tabeli, migracji, uprawnienia, roli, automatycznego grantu lub automatycznej aktywacji CRM.
- Istniejące `sales_lead_tasks.view` i `sales_lead_tasks.manage` pozostają default-deny; brakujące granty i scope oznaczają odmowę. PR A30 nie zmienia szablonów ról ani żadnych członkostw.
- Brak SMS/e-mail/push, wiadomości masowych, powiadomień, automatycznych przypomnień i integracji z dostawcami.
- Operacja nie zmienia statusu leada, opiekuna, konwersji ani danych kursanta.
- Każde zadanie pozostaje osobnym istniejącym rekordem i zdarzeniem audytowym.
- Brak produkcji/demo, płatności i zmian PKK/PWPW.

## Weryfikacja

- Istniejący test Chromium tworzy trzy syntetyczne leady, wybiera dwa, zapisuje dwa osobne zadania z odrębnymi kluczami idempotencji i potwierdza, że trzeci lead nie otrzymuje zadania.
- PR A30 dodaje test Chromium wyścigu kwalifikowalności: po zaznaczeniu trzech otwartych leadów jeden zostaje równolegle przeniesiony do `lost`; masowa operacja nadal zapisuje dwa pozostałe zadania, raportuje dokładnie jeden błąd, nie ponawia go i nie tworzy zadania dla zamkniętego leada.
- Istniejące testy PostgreSQL/API potwierdzają default-deny, bieżące granty/scope, tenant isolation, odrzucenie nieaktywnego wykonawcy, idempotencję oraz atomowy zapis audytu/outbox/lifecycle dla pojedynczej komendy zadania.
- Szczegółowa mapa wymagań i testów: `specs/traceability/implementation/SalesCrmBulkFollowUp.yml` oraz `docs/a30-sales-crm-bulk-follow-up-acceptance.md`.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się sukcesem na identycznym finalnym SHA przed merge.
