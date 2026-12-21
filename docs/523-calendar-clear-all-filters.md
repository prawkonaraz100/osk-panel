# 523. Kalendarz — zbiorcze przywracanie filtrów

## Luka w aktualnym main

Kalendarz pozwalał czyścić osobno zaznaczenie pracowników, pojazdów i lokalizacji. Filtr kursanta można było wyzerować w jego selektorze, a rodzaj wydarzenia, status i tekst wyszukiwania trzeba było odwracać oddzielnie. Przy wielu aktywnych ograniczeniach operator nie miał jednej akcji powrotu do pełnego widoku. Stan filtrów jest dodatkowo utrwalany w query URL, więc ręczne odwracanie filtrów mogło pozostawić trudny do zauważenia stan.

Dowód luki: `CalendarWorkspace.vue` zawierał wyłącznie `clearAll('staff'|'vehicles'|'locations')`; nie istniała funkcja resetująca łącznie `selectedTypes`, `selectedStaff`, `selectedVehicles`, `selectedLocations`, `statusFilter`, `studentFilter` i `eventSearch`. Test Chromium pokrywał wyłącznie osobne wyczyszczenie filtra kursanta. W istniejącej traceability opisano odtwarzanie stanu URL, ale nie zbiorczy reset.

## Zmiana

- Toolbar pokazuje „Wyczyść wszystkie filtry” tylko wtedy, gdy co najmniej jeden filtr różni się od domyślnego.
- Akcja przywraca wszystkie typy wydarzeń, wszystkich aktywnych pracowników, pojazdy i lokalizacje, każdy status, brak ograniczenia kursanta i pusty tekst wyszukiwania.
- Wybrana perspektywa, data lokalna OSK i okres pozostają bez zmian.
- Istniejący watcher synchronizuje przywrócony stan z URL; parametry filtrów znikają, a parametry widoku i daty pozostają.
- Reset jest wyłącznie lokalną zmianą stanu UI. Nie wykonuje żądań API, zapisów, rezerwacji ani zmian w danych.

## Testy akceptacyjne

- Chromium: otwarcie URL z wieloma filtrami i pustym wynikiem.
- Chromium: jedna akcja przywraca wydarzenie wcześniej ukryte przez filtry.
- Chromium: status i wyszukiwanie wracają do wartości domyślnych, filtr kursanta jest pusty, a wszystkie typy wydarzeń są zaznaczone.
- Chromium: po resecie z URL znikają parametry filtrów, ale wybrany widok tygodniowy i data pozostają.
- Istniejące testy wyboru kursanta, synchronizacji URL, filtrów zasobów, empty state i nawigacji pozostają aktywne.

## Granice

Bez zmian API, tenant scope, uprawnień, grantów, logiki planowania, claims, rezerwacji i migracji. Bez SMS/e-mail/push, płatnych dostawców, produkcji/demo, automatycznej aktywacji OSK i zmian PKK/PWPW. CRM pozostaje **NIE WYDAWAĆ**; A17 pozostaje **OPEN**; A21 pozostaje **BLOCKED_EXTERNAL_EVIDENCE**.
