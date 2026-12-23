# 564. Kalendarz — blokada całej paczki przy konflikcie w dziennej dyspozytorni

## Luka w pokryciu po #563

#563 udostępnił zbiorcze przydzielanie zasobów bez opuszczania dziennej dyspozytorni. Test Chromium potwierdzał poprawny zapis dwóch jazd z dostępnością, ale ścieżka konfliktowa była sprawdzona jedynie w kolejce globalnej i tygodniowej dyspozytorni. Brakowało testu wejścia dziennego, który potwierdzałby, że konflikt jednej wybranej jazdy blokuje cały pakiet dokładnie w tym kontekście.

## Zachowanie i kryteria akceptacji

- Operator otwiera zbiorcze przydzielanie z dziennej dyspozytorni i zaznacza dwie jazdy z bieżącego dnia OSK.
- Dla obu jazd wybiera ten sam pojazd; istniejący konflikt roszczenia blokuje pierwszą jazdę, a druga przechodzi preflight.
- Stan konfliktu jednej pozycji blokuje przycisk zapisu dla całej paczki, mimo że pozostała pozycja jest dostępna.
- Żadna jazda nie zmienia wersji ani przydziału; test odczytuje obie pozycje po preflight i potwierdza niezmienność.
- Nie jest wysyłany POST /api/v1/calendar/driving-lessons/bulk-assign.
- Test potwierdza brak wywołań zewnętrznych providerów.

## Źródło i integralność

- Wyłącznie istniejący UnassignedLessonsQueue, per-lesson preflight i istniejące bulk-assign; bez zmian produkcyjnego kodu, endpointów, migracji, uprawnień, grantów lub persystencji.
- Preflight pozostaje podglądem; istniejąca transakcyjna walidacja backendu pozostaje autorytatywna.
- Bez automatycznego przydziału, SMS/e-mail/push, płatnych dostawców/płatności, produkcji/demo, aktywacji funkcji dla szkół i zmian PKK/PWPW.
- CRM pozostaje **NIE WYDAWAĆ**; A17 **OPEN**; A21 **BLOCKED_EXTERNAL_EVIDENCE**; default-deny bez zmian.

## Weryfikacja

Chromium testuje konflikt i dostępny peer w jednym pakiecie dziennej dyspozytorni. Wymagane są pełne Implementation CI oraz API Contract Gate SUCCESS na identycznym finalnym SHA przed squash-merge.
