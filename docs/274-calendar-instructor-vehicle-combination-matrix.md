# 274. Porównanie kombinacji instruktora i pojazdu dla kursanta

## Cel

Biuro może znaleźć terminy odpowiadające jednocześnie konkretnemu kursantowi, instruktorowi i pojazdowi. Dotychczasowy panel porównywał instruktorów albo pojazdy osobno; przy układaniu grafiku jazd wymagało to dodatkowego, ręcznego sprawdzania każdej pary.

## Zachowanie

- Nowy tryb „Kombinacje instruktor + pojazd” znajduje się w istniejącym panelu „Dostępność i rezerwacje”.
- Operator wybiera kursanta, zakres dat (1–90 dni), długość terminu, maksymalnie czterech instruktorów i maksymalnie cztery pojazdy.
- Panel wyświetla pełną macierz wybranych par, maksymalnie 16 kombinacji. Wynik każdej pary jest identyfikowany oddzielnie i pokazuje nazwę instruktora oraz pojazdu.
- Każde zapytanie korzysta z istniejącego endpointu GET /api/v1/availability-slots z dokładnymi filtrami student_id, staff_id i vehicle_id, opcjonalnie location_id.
- Serwer nadal ogranicza widoczność przez tenant/assigned scopes i wyklucza terminy kolidujące z claims kursanta, instruktora, pojazdu i lokalizacji.
- Błąd pojedynczej pary nie jest pokazywany jako brak wolnych terminów; pozostałe wyniki pozostają widoczne. Ponowienie obejmuje tylko pary z błędem.
- Zmiana kryteriów unieważnia poprzednią macierz. Wyniki są wyświetlane w lokalnej strefie IANA organizacji.

## Wartość operacyjna

Dyspozytor może jednym przebiegiem porównać, które połączenia instruktora i samochodu mają wolne terminy dla danego kursanta, zamiast przełączać filtry i ręcznie zestawiać oddzielne listy. Zmniejsza to ryzyko zaproponowania terminu z nieodpowiednim samochodem lub instruktorem.

## Granice bezpieczeństwa

- Funkcja jest wyłącznie odczytem; nie tworzy slotów, rezerwacji, claims ani jazd.
- Nie dodaje endpointów, migracji, uprawnień, nowych flag ani automatycznej aktywacji dla OSK.
- Zapis i rezerwacja nadal przechodzą przez istniejącą transakcyjną kontrolę ScheduleClaimService/PostgreSQL.
- Bez SMS/e-mail/push, płatnych dostawców, produkcji/demo ani zmian PKK/PWPW.

## Testy akceptacyjne

- Chromium tworzy cztery rzeczywiste kombinacje instruktora/pojazdu i potwierdza pełną macierz dla jednego kursanta.
- Chromium symuluje błąd jednej pary, potwierdza zachowanie pozostałych trzech wyników i ponowienie wyłącznie błędnej pary.
- Pełne frontend quality, browser-e2e, PostgreSQL runtime, Implementation CI i API Contract Gate pozostają wymagane.
