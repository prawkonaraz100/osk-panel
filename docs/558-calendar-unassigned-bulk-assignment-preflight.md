# 558. Kalendarz — podgląd konfliktów przed zbiorczym przydziałem jazd

## Luka operacyjna

Widok „Do przydzielenia” pozwalał wskazać 2–20 jazd, dobrać instruktora i pojazd osobno dla każdej pozycji, a następnie wykonać atomowy zapis. Operator nie widział jednak wyników dostępności przed zatwierdzeniem. Konflikt zasobu, nieobecność instruktora lub blokada dokumentów ujawniały się dopiero po odrzuceniu całego pakietu przez zapis.

## Zmiana

- Po wybraniu co najmniej dwóch jazd i uzupełnieniu zasobów dla każdej pozycji panel automatycznie wykonuje osobny podgląd dostępności.
- Dla każdej jazdy widoczny jest stan: oczekiwanie, dostępna, konflikt/blokada lub błąd sprawdzenia.
- Podgląd wykorzystuje istniejący endpoint `POST /api/v1/calendar/driving-lessons/{id}/reschedule-preflight`, sprawdzając konflikty roszczeń zasobów, nieobecność instruktora i wymagane dokumenty.
- Zapis jest zablokowany, jeśli choć jedna wybrana jazda ma konflikt, blokadę, błąd lub nieukończony podgląd.
- Zmiana zaznaczenia, instruktora lub pojazdu uruchamia nowy podgląd. Odpowiedzi ze starszych żądań są ignorowane.
- Po udanym podglądzie operator nadal musi jawnie potwierdzić pakiet. Istniejące atomowe polecenie bulk-assign ponownie waliduje wszystkie wersje i roszczenia.

## Integralność i granice

Podgląd nie rezerwuje zasobów i niczego nie zapisuje. Bez nowych endpointów, migracji, uprawnień, grantów i trwałej persystencji. Zachowane są istniejące tenant scope, wersjonowanie, Idempotency-Key, transakcyjna atomowość i serwerowa kontrola konfliktów. Bez auto-przydziału, SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, aktywacji CRM/OSK i zmian PKK/PWPW.

CRM pozostaje **NIE WYDAWAĆ**; A17 **OPEN**; A21 **BLOCKED_EXTERNAL_EVIDENCE**; default-deny bez zmian.

## Testy akceptacyjne

- Chromium: dwie jazdy, jawny dobór zasobów, dwa podglądy dostępności zakończone sukcesem, jawne potwierdzenie i atomowy zapis dokładnie dwóch jazd.
- Chromium: konflikt jednego zasobu blokuje cały pakiet; pozycja bez konfliktu pozostaje oznaczona jako dostępna; polecenie bulk-assign nie jest wysyłane.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed merge.
