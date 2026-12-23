# A30 — bezpieczne masowe planowanie follow-up w Sales CRM

## Wybór pozycji

Audyt repozytorium wskazał lukę w domknięciu odbioru masowego planowania zadań. Podstawowy UI i pozytywny test Chromium istniały już na bazowym main `df25cb58d0f492486ae89fd2b7f3bf5317cb57c7`, a dokument `docs/394-sales-crm-bulk-follow-up-task-planning.md` nadal oznaczał implementację jako będącą w toku. A30 nie duplikuje istniejącej funkcji; domyka brakujący scenariusz współbieżnej zmiany kwalifikowalności oraz formalną mapę dowodów.

## Wymaganie biura

Operator może zaznaczyć do 50 leadów z aktualnie załadowanej strony i utworzyć dla nich to samo ręczne zadanie follow-up: treść, termin lokalny OSK, aktywny wykonawca. Przed zapisem potwierdza dokładną liczbę rekordów. Każdy lead otrzymuje osobne polecenie istniejącego endpointu z unikalnym kluczem idempotencji.

## Autoryzacja i izolacja

- Widok wymaga istniejących `sales_lead_tasks.view` i `sales_lead_tasks.manage`.
- Oba granty są default-deny; brak decyzji uprawnienia albo wymaganego scope oznacza odmowę.
- Nie dodaje się nowych permissions, ról, szablonów, grantów ani wyjątków od tenant scope.
- Nie jest wymagane `sales_leads.assign`; planowanie zadań nie zmienia opiekuna leada.
- Backend ponownie autoryzuje każdą komendę, sprawdza aktywne członkostwo wykonawcy i kwalifikowalność bieżącego leada.
- Dozwolone etapy: `new`, `contacted`, `qualified`, `offer_sent`. Lead `lost`, `withdrawn`, `enrolled` ani inny niekwalifikowalny nie otrzymuje zadania.

## Odporność i wynik częściowy

Masowa operacja jest sekwencją niezależnych komend, nie jedną transakcją zbiorczą. Błąd jednego rekordu nie zatrzymuje pozostałych. UI podaje liczbę zapisanych zadań i nazwy rekordów do ręcznej weryfikacji. Nie ma automatycznego retry; operator najpierw sprawdza szczegóły i historię. Każda udana komenda korzysta z istniejącego audytu, lifecycle, domain event, outbox i idempotencji.

## Nowy dowód A30

Chromium tworzy trzy leady, zaznacza je, po czym zmienia jeden z nich w drugiej ścieżce HTTP na `lost` przed wysłaniem zadań. Oczekiwane są dokładnie trzy żądania: dwa sukcesy (201), jedna odmowa (422), trzy różne klucze idempotencji, wynik UI 2/1, brak automatycznego ponowienia i brak zadania dla zamkniętego leada. Dwa kwalifikowalne leady muszą mieć po jednym zadaniu.

Pozostałe dowody PostgreSQL/API dla default-deny, tenant isolation, aktualnych grantów/scope, idempotencji, nieaktywnego wykonawcy i atomowego audytu/outbox są już częścią istniejących testów modułu Sales CRM. A30 dodaje brakujący test wyścigu na granicy kwalifikowalności.

## Granice wydania

CRM pozostaje **NIE WYDAWAĆ**. A17 pozostaje **OPEN**. A21 pozostaje **BLOCKED_EXTERNAL_EVIDENCE**. Bez produkcji/demo, automatycznej aktywacji szkół, auto-grantów, SMS/e-mail/push, automatycznych przypomnień, płatnych dostawców, płatności i zmian PKK/PWPW. Nie zmieniono danych ani ustawień żadnej realnej OSK.

## Merge gate

Wymagane pełne Implementation CI oraz API Contract Gate SUCCESS na identycznym finalnym SHA. Squash-merge dopiero po weryfikacji exact head; przy zmianie head lub czerwonym/pominiętym gate — bez merge.
