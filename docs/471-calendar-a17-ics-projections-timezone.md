# 471. A17 — eksport ICS i prywatny kanał instruktora w strefie OSK

## Luka dowodowa

Dotychczasowe testy eksportu i subskrypcji ICS potwierdzały redakcję danych i autoryzację, a testy backendowe sprawdzały granice lokalnych dni i DST. Brakowało testu Chromium uruchamiającego te projekcje w strefie urządzenia różnej od strefy organizacji. Nowy test wykrył również usterkę źródłową: miesięczny eksport używał 42-komórkowej siatki widoku, przez co zakres zaczynał się w poprzednim miesiącu. `openExport()` został poprawiony tak, aby w widoku miesiąca eksportował rzeczywisty miesiąc kalendarzowy; pozostałe widoki nadal eksportują swój widoczny zakres lokalny.

## Dowód

Chromium działa w `Pacific/Auckland`, a syntetyczna organizacja w `America/Los_Angeles`. Przy `2026-09-15T17:00:00Z`:
- data urządzenia to 16.09.2026, data OSK to 15.09.2026;
- domyślny eksport miesiąca obejmuje 01–30.09 według kalendarza OSK;
- jazda 10:00–11:00 czasu OSK pozostaje w ICS jako `DTSTART:20260915T170000Z` i `DTEND:20260915T180000Z`;
- prywatny kanał instruktora zachowuje te same instants UTC;
- oba pliki zawierają zredagowany opis, nie prywatną nazwę jazdy.

## Granice

Wykorzystano wyłącznie syntetyczne dane CI i istniejące endpointy. Nie dodano persistence, uprawnień ani automatycznej subskrypcji. Kanał prywatny jest włączany jawnie w teście, bez dostawców zewnętrznych. Bez SMS/e-mail/push, PKK/PWPW, produkcji/demo, automatycznej aktywacji OSK i zmian CRM. A17 nadal wymaga niezależnego odbioru operatora; A21 `BLOCKED_EXTERNAL_EVIDENCE`; CRM **NIE WYDAWAĆ**.

Wymagane przed merge: pełne Implementation CI oraz API Contract Gate na identycznym finalnym SHA.
