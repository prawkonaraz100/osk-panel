# 464. Kalendarz — ostrzeżenia o ważności dokumentów pracowników i pojazdów

## Cel

Biuro planuje jazdy z widoku zasobów. Informacja o ważności dokumentów była widoczna dla pojazdów w tygodniowym planerze, ale brakowało analogicznego ostrzeżenia dla instruktora oraz krótkiej legendy w głównym panelu filtrów.

## Zakres

- Kalendarz odczytuje istniejące pola dat dokumentów z tenant-scoped list pracowników i pojazdów.
- Pracownicy: uprawnienia instruktora, badania lekarskie i psychologiczne.
- Pojazdy: badanie techniczne, OC i AC.
- Porównanie odbywa się na cywilnych datach w strefie IANA aktywnego OSK, nie w strefie urządzenia.
- Status `expired`: data wcześniejsza niż dzisiejsza data OSK.
- Status `expiring`: data od dzisiaj do 30 dni włącznie.
- Status `unknown`: nieprawidłowa wartość źródłowa; nie jest interpretowana jako data ważna.
- Brak daty nie generuje ostrzeżenia i nigdy nie jest traktowany jako dowód ważności.
- Sidebar zasobów pokazuje wskaźnik z dostępnym tekstem szczegółowym; widok tygodniowy instruktora pokazuje konkretne daty dokumentów. Widok tygodniowy pojazdu zachowuje dotychczasowe ostrzeżenia.
- Legenda wyjaśnia trzy statusy i podkreśla, że decyzja o zapisaniu jazdy pozostaje po stronie walidacji serwera.

## Niezmienniki

- Wyłącznie projekcja odczytowa; brak nowych endpointów, tabel, migracji i uprawnień.
- Ostrzeżenie klienta nie jest decyzją o dopuszczeniu zasobu i nie zastępuje serwerowego preflight ani walidacji zapisu.
- Nie zmieniamy reguł blokowania jazdy, rezerwacji, claims, audytu, historii ani uprawnień.
- Dane nadal pochodzą z istniejących list zasobów, które egzekwują tenant i zakres widoczności.

## Testy akceptacyjne

- Testy jednostkowe: daty wygasłe, dzisiejsze, granica 30 dni, brak daty, błędna data oraz nieprawidłowa data lokalna.
- Chromium: ustawia syntetyczne daty pracownika i pojazdu przez istniejące wersjonowane API, odświeża kalendarz i sprawdza wskaźniki, opisy i legendę.
- Pełne Implementation CI oraz API Contract Gate muszą przejść na identycznym finalnym SHA przed merge.

## Granice wydania

CRM pozostaje **NIE WYDAWAĆ**. A21 pozostaje `BLOCKED_EXTERNAL_EVIDENCE`. Bez wdrożeń produkcyjnych/demo, automatycznej aktywacji CRM dla OSK, automatycznych grantów, SMS/e-mail/push, płatnych dostawców, płatności i zmian PKK/PWPW.
