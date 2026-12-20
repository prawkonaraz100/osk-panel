# 500. Kalendarz — tygodniowy rejestr czasu pracy operatora

## Luka operacyjna

Widok czasu pracy udostępniał zakres dat i sumę całego zakresu, ale nie realizował w pełni własnej specyfikacji: brakowało nawigacji poprzedni/bieżący/następny tydzień oraz czytelnego podziału wpisów i sum na lokalne dni OSK.

## Zachowanie

- Nawigacja ustawia pełny tydzień poniedziałek–niedziela w aktywnej strefie IANA organizacji.
- Poprzedni, następny i bieżący tydzień nie zmieniają filtra pracownika.
- Ręczny zakres dat nadal działa niezależnie od nawigacji tygodniowej.
- Wpisy są grupowane według lokalnej daty rozpoczęcia w OSK; każda grupa pokazuje czas całkowity, przerwy, netto oraz liczbę aktywnych i unieważnionych wpisów.
- Przedział przechodzący przez północ pozostaje jednym wpisem i jest przypisany do lokalnej daty rozpoczęcia; nie dzielimy przerw ani czasu sztucznie między dni.
- Godziny tworzenia i korekty nadal używają strefy IANA OSK; niejednoznaczne godziny DST są odrzucane.
- Jest to ewidencja operacyjna, nie płace, nadgodziny ani deklaracja zgodności prawa pracy.

## Integralność i bezpieczeństwo

- Wyłącznie istniejące read API GET /api/v1/calendar/worktime/access i GET /api/v1/calendar/worktime.
- Brak nowych endpointów, migracji, uprawnień, grantów, ról i zmian tenant scope.
- Widok własny nadal ogranicza się do profilu z aktywnego członkostwa; widok organizacji wymaga istniejącego grantu.
- Globalny CALENDAR_WORKTIME_ENABLED i per-OSK calendar_worktime.enabled pozostają domyślnie FALSE. Ta zmiana nie aktywuje funkcji.
- Brak payroll, SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, PKK/PWPW i automatycznego włączania OSK.

## Testy akceptacyjne

- Unit: lokalna data OSK różna od daty przeglądarki, wyznaczanie poniedziałku, przesuwanie tygodni przez DST oraz sumy grup dziennych.
- Chromium: przeglądarka America/Los_Angeles, OSK Europe/Warsaw; dwa wpisy w różne dni są grupowane w dwa lokalne dni.
- Chromium: poprzedni tydzień ustawia poniedziałek–niedzielę i pokazuje pusty okres; następny tydzień wraca do wpisów.
- Zachowane są istniejące testy default-off, RBAC, korekty If-Match, unieważnienia, historii i tenant isolation.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed merge.
