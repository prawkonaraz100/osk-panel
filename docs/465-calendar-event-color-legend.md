# 465. Kalendarz — legenda kolorów rodzajów wpisów

## Problem operacyjny

Filtry rodzajów wpisów używają kolorowych znaczników, a te same kolory są stosowane na elementach kalendarza. Bez osobnej legendy operator musi zapamiętywać znaczenie kolorów, szczególnie gdy korzysta z widoków tygodniowych i dyspozytorni.

## Zakres

- Dodano dostępną dla czytników ekranu legendę w panelu bocznym kalendarza.
- Legenda wyjaśnia cztery rodzaje wpisów: wydarzenie ogólne, jazda praktyczna, sesja teorii grupowej i ważna data.
- Wykorzystuje te same klasy znaczników co filtry i elementy kalendarza, aby nie tworzyć drugiej palety.
- Wyraźnie zaznacza, że kolor opisuje rodzaj wpisu, a nie status jazdy ani dostępność zasobu.

## Bezpieczeństwo i niezmienniki

- Zmiana wyłącznie prezentacyjna; brak nowych endpointów, danych, migracji, uprawnień, grantów i automatycznych aktywacji.
- Filtry, statusy, tenant scope, autoryzacja, walidacja zasobów i zapis jazd pozostają bez zmian.
- Brak integracji i powiadomień zewnętrznych.

## Testy akceptacyjne

- Chromium: legenda jest widoczna, zawiera wszystkie cztery rodzaje i używa istniejących klas kolorów; komunikat rozdziela typ wpisu od statusu.
