# 565. Kalendarz — indywidualne terminy w zbiorczym przeplanowaniu jazd

## Luka operacyjna

Istniejący panel zbiorczego przeplanowania pozwalał zaznaczyć 2–20 jazd i przesunąć je o wspólną liczbę dni, ewentualnie zmieniając wspólny zasób. Backendowa komenda już przyjmowała osobne terminy dla każdej jazdy, ale operator nie miał w panelu wygodnego sposobu rozłożenia wybranych jazd na różne dni i godziny. Musiał powtarzać pojedynczą edycję.

## Funkcja end-to-end

- Operator wybiera 2–20 zaplanowanych jazd z aktualnej autoryzowanej projekcji kalendarza.
- Każda zaznaczona jazda otrzymuje własne pole nowego terminu w lokalnym czasie OSK. Domyślnie pokazuje bieżący termin.
- Pomocnicze wspólne przesunięcie o 1–14 dni może wypełnić terminy wszystkich zaznaczonych jazd; operator nadal może skorygować każdy wiersz niezależnie.
- Czas trwania każdej jazdy pozostaje niezmieniony jako rzeczywisty czas trwania. Nieistniejąca lub niejednoznaczna lokalna godzina jest odrzucana przed preflightem.
- Opcjonalny wspólny zastępczy instruktor, pojazd lub lokalizacja działa jak wcześniej; puste pole zachowuje zasób każdej jazdy.
- Podgląd wykonuje istniejący POST /calendar/driving-lessons/{sessionId}/reschedule-preflight dla każdej zaznaczonej pozycji.
- Podgląd pokazuje dostępność, konflikty i blokady dokumentów. Konflikt, błąd lub brak wyniku choć jednej pozycji blokuje zapis całej paczki.
- Zmiana zaznaczenia, terminu, zasobu albo wersji unieważnia cały poprzedni podgląd.
- Dopiero gdy wszystkie podglądy są aktualne i dostępne, operator może jawnie zatwierdzić zapis. Istniejący idempotentny POST /calendar/driving-lessons/bulk-reschedule zapisuje różne terminy w jednej transakcji.
- Backend ponownie waliduje wszystkie wersje, kursy, tenant, uprawnienia, zasoby i claims. Nowy konflikt po preflight wycofuje całą paczkę.

## Integralność

- Bez nowego endpointu, migracji, tabel, uprawnień, grantów, ról lub persystencji.
- Preflight jest tylko odczytem; nie tworzy rezerwacji, claims, jazd, powiadomień ani godzin szkolenia.
- Wykorzystuje istniejący endpoint preflight i istniejący bulk-reschedule; serwer pozostaje źródłem prawdy.
- Idempotency-Key, optimistic concurrency, audyt i atomowość pozostają obowiązkowe.
- Nie zmieniono kursanta, kursu, statusu, obecności ani naliczania godzin.

## Testy

- Chromium: dwie zaznaczone jazdy dostają różne daty/godziny w strefie OSK.
- Chromium: konflikt jednej pozycji blokuje cały zapis; nie jest wysyłany bulk-reschedule POST, a obie jazdy pozostają niezmienione.
- Chromium: po poprawieniu konfliktowego terminu oba podglądy są dostępne, operator jawnie potwierdza jedną operację, wersje obu jazd rosną do v2, a niezaznaczona jazda blokująca pozostaje niezmieniona.
- Chromium: istniejące wspólne przesunięcie nadal działa jako pomocnik wypełniający indywidualne terminy.
- PostgreSQL: istniejące testy bulk-reschedule zachowują dowód atomowego rollbacku, claims i idempotentnego replay.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed merge.

## Granice

Bez automatycznego planowania, auto-przydziału, auto-pominięcia konfliktów, SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, automatycznej aktywacji funkcji dla OSK, auto-grantów i zmian PKK/PWPW. CRM pozostaje **NIE WYDAWAĆ**; A17 **OPEN**; A21 **BLOCKED_EXTERNAL_EVIDENCE**.
