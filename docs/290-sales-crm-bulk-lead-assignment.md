# 290. CRM sprzedaży — masowe przypisywanie opiekuna do wybranych leadów

## Problem operacyjny

Rejestr leadów pozwala filtrować, sortować i zapisywać prywatne widoki, ale przypisanie opiekuna jest dostępne wyłącznie w szczegółach pojedynczego leada. Przy większej liczbie zapytań z jednego źródła lub kategorii operator musi otwierać każdy rekord osobno.

## Zakres

- Operator z istniejącym uprawnieniem `sales_leads.assign` może zaznaczyć pojedyncze leady z aktualnie widocznej strony listy albo zaznaczyć wszystkie leady tej strony.
- Operacja nie obejmuje automatycznie pozostałych stron ani rekordów spoza aktualnie załadowanej listy.
- Operator wybiera jednego aktywnego opiekuna z istniejącej listy członków organizacji i jawnie potwierdza liczbę rekordów oraz cel przypisania.
- Każdy lead jest aktualizowany osobnym, istniejącym poleceniem `POST /sales/leads/{leadId}/assign`, z jego własnym `If-Match` i kluczem idempotencji.
- Backend pozostaje źródłem prawdy dla uprawnień, tenant scope, wersji rekordu i audytu. Nie wprowadzamy nowego endpointu, uprawnienia, tabeli ani migracji.
- Błąd pojedynczego rekordu nie przerywa pozostałych poleceń. UI podaje liczbę zapisanych rekordów i listę rekordów wymagających ręcznej weryfikacji; nie ponawia automatycznie błędów.
- Zmiana strony, filtrów lub odświeżenie listy czyści zaznaczenie, aby nie wykonywać akcji na nieaktualnym zbiorze.
- Masowa operacja nie zmienia statusu, treści kontaktu, zgód, zadań, kursu ani danych kursanta.

## Bezpieczeństwo i granice

- Widoczność selektorów i akcji wymaga istniejącego `sales_leads.assign`; brak grantu nadal oznacza odmowę.
- Każde polecenie przechodzi przez istniejący tenant-scoped endpoint, optimistic concurrency i audit trail.
- Zakres ograniczony do maksymalnie 50 rekordów bieżącej strony (obecny limit paginacji).
- Brak masowych wiadomości, SMS/e-mail/push, integracji lub płatnych dostawców.
- Brak automatycznej aktywacji CRM dla OSK; nie zmieniamy modelu default-deny ani grantów rejestracyjnych.
- Brak zmian PKK/PWPW, finansów, produkcji i demo. CRM pozostaje NIE WYDAWAĆ; A21 pozostaje BLOCKED_EXTERNAL_EVIDENCE.

## Testy akceptacyjne

- Chromium: zaznaczenie wskazanych leadów, wybór opiekuna i jawne potwierdzenie.
- Chromium: wyłącznie zaznaczone rekordy otrzymują nowego opiekuna; nieoznaczony lead pozostaje bez zmian.
- Chromium: każda aktualizacja używa osobnego istniejącego endpointu assign i kończy się potwierdzonym wynikiem.
- PostgreSQL feature tests istniejącego polecenia assign nadal pokrywają tenant scope, permission, version conflict i audit.
- Pełne Implementation CI oraz API Contract Gate muszą przejść na identycznym finalnym SHA przed merge.
