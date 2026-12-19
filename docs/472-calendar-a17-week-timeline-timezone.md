# 472. A17 — tygodniowa oś czasu kalendarza w strefie OSK

## Luka dowodowa

Dotychczasowe testy osi dnia i tygodnia sprawdzały siatkę oraz edycję, a osobny pakiet A17 sprawdzał dyspozytornię, widoki tygodniowe zasobów, mobilne agendy i PDF. Brakowało jednak niezależnego testu tygodniowej siatki czasu uruchomionej w strefie urządzenia różnej od strefy OSK.

## Dowód Chromium

- Przeglądarka: `Pacific/Auckland`.
- Organizacja syntetyczna: `America/Los_Angeles`.
- Kontrolowany instant: `2026-09-15T17:00:00Z` — wtorek 10:00 w Los Angeles, ale środa 16 września w Auckland.
- Jazda 10:00–11:00 czasu OSK pozostaje w instants UTC `17:00Z–18:00Z`.
- Tygodniowa siatka pokazuje siedem dni cywilnych OSK i umieszcza wydarzenie wyłącznie w kolumnie 15 września, z etykietą 10:00–11:00.
- Pusta komórka 11:00 otwiera formularz z datą 15 września i godziną 11:00, a nie datą urządzenia.
- Oś zachowuje zakres lokalnego dnia 00:00–23:30. Test nie wywołuje zewnętrznych dostawców.

## Granice

Wyłącznie istniejąca projekcja kalendarza i jawny formularz operatora. Bez nowych endpointów, migracji, uprawnień, grantów, automatycznego planowania, publikowania terminów ani notyfikacji. A17 pozostaje otwarte do pozostałych projekcji i niezależnego odbioru operatora; A21 `BLOCKED_EXTERNAL_EVIDENCE`; CRM **NIE WYDAWAĆ**.

Wymagane przed merge: pełne Implementation CI oraz API Contract Gate na identycznym finalnym SHA.
