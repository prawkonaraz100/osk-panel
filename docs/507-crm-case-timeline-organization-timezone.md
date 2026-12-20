# 507. CRM — strefa czasu OSK na osi sprawy kursanta

## Luka

Oś sprawy zwracała znaczniki czasu zdarzeń jako UTC, ale interfejs formatował je na stałe w `Europe/Warsaw`. Organizacje z inną poprawną strefą IANA widziały więc godziny historii przesunięte względem własnego kalendarza i pozostałych ekranów.

## Zakres

- Projekcja `case_timeline` zwraca `organization_timezone` pobrane z organizacji wskazanej przez aktywne członkostwo.
- Strefa jest walidowana przez istniejący `CalendarOrganizationTimezone::forOrganization`; brak/niepoprawna wartość nie jest zastępowana strefą przeglądarki ani domyślną strefą.
- Oś sprawy formatuje każde zdarzenie wyłącznie w strefie zwróconej przez projekcję.
- Brak zmian w UTC źródłowych zdarzeń, kolejności, widoczności działów, uprawnieniach i tenant scope.
- Nie zmienia się historia ani zapisane dane.

## Testy

- PostgreSQL/Feature: dwa syntetyczne OSK z `America/Los_Angeles` i `Pacific/Auckland` otrzymują własną strefę; wynik jednej organizacji nie może wyciec do drugiej.
- Unit contract: UI używa strefy z projekcji i nie zawiera stałego `Europe/Warsaw`.
- Pełne Implementation CI oraz API Contract Gate muszą przejść na identycznym finalnym SHA przed merge.

## Granice

Bez nowych uprawnień, grantów, ról, tabel, migracji, automatyzacji, komunikacji, płatnych dostawców, produkcji/demo, automatycznej aktywacji CRM dla OSK i zmian PKK/PWPW. CRM pozostaje **NIE WYDAWAĆ**; A17 pozostaje **OPEN**; A21 pozostaje **BLOCKED_EXTERNAL_EVIDENCE**.
