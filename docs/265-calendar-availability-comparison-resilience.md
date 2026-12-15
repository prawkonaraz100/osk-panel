# 265. Odporne porównanie dostępności instruktorów

## Cel

Ułatwić biuru korzystanie z porównania dostępności bez utraty poprawnych wyników, gdy odczyt jednego instruktora chwilowo się nie powiedzie.

## Zachowanie

- Każdy instruktor zachowuje niezależny wynik odczytu; błąd jednego żądania nie jest interpretowany jako zero wolnych terminów.
- Akcja „Ponów błędne odczyty” ponawia wyłącznie instruktorów, których ostatni odczyt zakończył się błędem.
- Wyniki instruktorów, których odczyt się powiódł, pozostają widoczne podczas i po ponowieniu.
- Zmiana kursanta, zakresu dat, długości terminu, pojazdu, lokalizacji lub listy instruktorów natychmiast unieważnia poprzednie porównanie.
- Ponowienie korzysta z tych samych kryteriów; kontrolki pozostają zablokowane podczas trwania żądań.
- Każdy odczyt nadal korzysta z istniejącego tenant-scoped endpointu i serwerowej kontroli claims. Funkcja jest tylko odczytem.

## Granice

- Bez nowych endpointów, uprawnień, migracji, zapisów rezerwacji i claims.
- Bez automatycznej aktywacji funkcji OSK, zewnętrznych powiadomień, płatnych dostawców, produkcji/demo ani zmian PKK/PWPW.
- Wynik pozostaje podglądem; każda późniejsza operacja zapisu ponownie waliduje zasoby.

## Testy akceptacyjne

- Chromium symuluje błąd odczytu jednego instruktora, potwierdza zachowanie wyniku pozostałych i skuteczne ponowienie wyłącznie błędnego odczytu.
- Chromium zmienia kryterium po uzyskaniu wyników i potwierdza, że poprzednie wyniki znikają.
- Pełne frontend quality, browser-e2e, PostgreSQL runtime, Implementation CI i API Contract Gate pozostają wymagane.
