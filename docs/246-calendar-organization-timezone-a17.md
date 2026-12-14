# A17 — czas lokalny organizacji w kalendarzu OSK

**Status: PR #358 — weryfikacja CI wymagana. CRM pozostaje NIE WYDAWAĆ.**

## Problem

Widok kalendarza formatował część danych w Europe/Warsaw, ale wyznaczał zakresy miesiąca/tygodnia/dnia, dzisiejszą datę i wpisy formularza przez lokalną strefę przeglądarki. Operator pracujący poza strefą szkoły mógł zobaczyć inny dzień, pobrać niepełny zakres i zapisać godzinę inną niż wpisana. A17 wymaga użycia IANA timezone organizacji, niezależnie od ustawień urządzenia.

## Zmiana

- Nowy `GET /api/v1/calendar/context` zwraca IANA timezone i bieżący czas organizacji. Endpoint używa istniejącego `calendar.view` i aktywnego członkostwa; odpowiedź jest `private, no-store`.
- Frontend pobiera kontekst przed referencjami i zdarzeniami. Przy błędzie kontekstu nie ładuje kalendarza w niezweryfikowanej strefie.
- Kursor przechowuje cywilną datę jako stabilny dzień UTC, bez zależności od lokalnej strefy urządzenia.
- Granice zakresów kalendarza są konwertowane z lokalnej północy organizacji do UTC, z uwzględnieniem zmian offsetu DST.
- Daty wydarzeń, etykiety, „Dzisiaj”, plan dnia, nawigacja i eksport korzystają z czasu organizacji.
- Wpis formularza jest interpretowany w strefie OSK. Nieistniejące i niejednoznaczne godziny przy zmianie DST są odrzucane przed wysłaniem żądania.
- Wpisy pozostają UTC w API i bazie; zmiana nie modyfikuje zapisanych sesji ani roszczeń zasobów.

## Dowody wymagane w CI

- PostgreSQL: kontekst zwraca strefę aktywnej organizacji, odmawia bez `calendar.view` i nie ujawnia strefy innego tenant-a.
- Chromium w `Pacific/Auckland`: przy zegarze, w którym data urządzenia wyprzedza datę OSK, zakres wrześniowego widoku miesiąca odpowiada warszawskiej północy, a godzina 10:00 zapisana w formularzu pozostaje 10:00 Europe/Warsaw.
- Chromium: lokalne 02:30 w warszawskim dniu przejścia wiosennego (luka) i jesiennego (powtórzenie) nie tworzy zdarzenia ani jazdy.
- API Contract Gate i traceability obejmują nowy kontekst kalendarza.

## Granice

Brak automatycznej rezerwacji i akceptacji propozycji, brak zmian w historii jazd, brak automatycznych grantów, wysyłek SMS/e-mail/push, dostawców, produkcji i demo. Nie zmieniamy konfiguracji żadnej szkoły. PKK/PWPW pozostaje poza zakresem.
