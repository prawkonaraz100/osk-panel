# 394. Masowe planowanie zadań kontaktowych w Sales CRM

Status: implementacja w toku na gałęzi `feat/crm-bulk-follow-up-task-planning`. CRM pozostaje **NIE WYDAWAĆ**; A21 pozostaje `BLOCKED_EXTERNAL_EVIDENCE`.

## Cel

Operator może zaplanować ten sam follow-up dla kilku wybranych leadów bez otwierania każdego rekordu i powtarzania formularza zadania.

## Zakres i zachowanie

- Wybór wykorzystuje istniejące zaznaczanie rekordów na aktualnie załadowanej stronie (maksymalnie 50); nie obejmuje innych stron ani ukrytych wyników.
- Masowa operacja jest widoczna wyłącznie z istniejącymi uprawnieniami `sales_lead_tasks.view` i `sales_lead_tasks.manage`.
- Operator jawnie podaje treść zadania, termin lokalny OSK i jednego aktywnego wykonawcę oraz potwierdza liczbę wybranych leadów.
- Zadania mogą być tworzone wyłącznie dla otwartych leadów w etapach `new`, `contacted`, `qualified`, `offer_sent`. Lead zamknięty, utracony, wycofany lub zapisany do kursu nie otrzymuje nowego zadania.
- Dla każdego leada UI wywołuje istniejący `POST /api/v1/sales/leads/{leadId}/tasks` osobno, z unikalnym `Idempotency-Key`. Backend nadal egzekwuje tenant scope, bieżące uprawnienia, aktywność leada i wykonawcy oraz zapis audytu/outbox/lifecycle.
- Błąd jednego rekordu nie zatrzymuje pozostałych. UI podaje liczbę sukcesów i nazwiska rekordów do ręcznej weryfikacji. Nie wykonuje automatycznych ponowień.
- Zaznaczenie czyści się po odświeżeniu listy, zmianie filtrów/strony oraz po zakończonej operacji.
- Przy braku uprawnienia do przypisywania leadów operator nadal może korzystać z selekcji i masowego planowania zadań, jeśli ma oba uprawnienia taskowe.

## Granice

- Brak nowego endpointu, tabeli, migracji, uprawnienia, roli, automatycznego grantu lub automatycznej aktywacji CRM.
- Brak SMS/e-mail/push, wiadomości masowych, powiadomień, automatycznych przypomnień i integracji z dostawcami.
- Operacja nie zmienia statusu leada, opiekuna, konwersji ani danych kursanta.
- Każde zadanie pozostaje osobnym istniejącym rekordem i zdarzeniem audytowym.
- Brak produkcji/demo, płatności i zmian PKK/PWPW.

## Weryfikacja

Chromium tworzy trzy syntetyczne leady, zaznacza dwa, planuje dwa zadania z odrębnymi kluczami idempotencji i sprawdza przez istniejący endpoint odczytu, że trzeci lead nie otrzymał zadania. Pełne Implementation CI oraz API Contract Gate muszą zakończyć się sukcesem na identycznym finalnym SHA przed merge.
