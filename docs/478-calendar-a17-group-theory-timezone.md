# 478. A17 — sesje teorii grupowej w lokalnym dniu OSK

## Luka

Wspólny kalendarz już projektuje sesje teorii grupowej z kanonicznego `group_training_sessions`, ale wcześniejszy browser E2E nie dowodził, że ta projekcja zachowuje cywilny dzień organizacji, gdy przeglądarka działa w innej strefie.

## Zakres

- Chromium: `Pacific/Auckland`; organizacja: `America/Los_Angeles`.
- Kontrolowany instant 2026-09-15T17:00:00Z oznacza 10:00 we wtorek 15 września w OSK i 03:00 następnego dnia w Auckland.
- API pobiera zakres od 2026-09-15T07:00:00Z do 2026-09-16T07:00:00Z (lokalna północ do lokalnej północy).
- Projekcja zawiera kanoniczne ID, instants UTC i typ `group_theory_session`; nie ujawnia uczestników.
- Widok kalendarza pokazuje jedną sesję o 10:00 czasu OSK, nie 03:00 czasu urządzenia.
- PostgreSQL sprawdza półotwartą granicę lokalnego dnia i wyklucza sesję rozpoczynającą się dokładnie o następnej północy.

## Granice

Brak nowych endpointów, migracji, uprawnień, grantów, automatycznego planowania, zapisów do dostawców, produkcji/demo lub aktywacji OSK. Frekwencja i rozliczanie minut pozostają w istniejącym workspace grupowym. CRM pozostaje **NIE WYDAWAĆ**; A21 pozostaje `BLOCKED_EXTERNAL_EVIDENCE`.

## Weryfikacja

Wymagane są PostgreSQL runtime, Chromium browser E2E, backend/frontend quality, migrations/restore, contracts/traceability, secret scan, Implementation CI i API Contract Gate na identycznym finalnym SHA.
