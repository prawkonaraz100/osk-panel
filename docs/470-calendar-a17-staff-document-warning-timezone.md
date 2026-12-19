# 470. A17 — ostrzeżenia ważności dokumentów instruktora w strefie OSK

## Luka

PR #469 dodał odrębny dowód dla dat ważności dokumentów pojazdu. Projekcja dokumentów instruktora korzysta z tego samego autorytetu daty cywilnej OSK, ale nie miała jeszcze testu granicy dnia przy innej strefie urządzenia.

## Dowód

Nowy test Chromium `A17 staff document warnings use the OSK civil date` działa w `Pacific/Auckland`, a organizacja testowa w `America/Los_Angeles`. Przy `2026-09-15T17:00:00Z`:
- data urządzenia to 16.09.2026;
- data OSK to 15.09.2026;
- uprawnienia instruktora ważne do 15.09.2026 mają status „wygasa dziś”, a nie „wygasło”;
- badania lekarskie ważne do 15.10.2026 znajdują się na inkluzywnej granicy 30 dni;
- nagłówek tygodniowej kolumny instruktora i filtr pracowników pokazują tę samą projekcję.

Test używa istniejącego `summarizeStaffDocumentReadiness` i istniejącego `organizations.timezone`; nie dodaje endpointu, migracji, uprawnienia ani nowego zapisu domenowego. Ostrzeżenia pozostają informacyjne.

## Granice

Bez SMS/e-mail/push, dostawców, PKK/PWPW, produkcji/demo, automatycznej aktywacji OSK i zmian CRM. A17 nadal wymaga niezależnego odbioru operatora; A21 `BLOCKED_EXTERNAL_EVIDENCE`; CRM **NIE WYDAWAĆ**.

Wymagane przed merge: pełne Implementation CI oraz API Contract Gate na identycznym finalnym SHA.
