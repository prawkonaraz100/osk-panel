# A17 — czas lokalny organizacji w kalendarzu OSK

**Status: A17 — rozszerzenie organizacyjnej strefy czasu; wymagane pełne Implementation CI i API Contract Gate na finalnym SHA. CRM pozostaje NIE WYDAWAĆ.**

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
- Chromium w `Pacific/Auckland`: przy zegarze, w którym data urządzenia wyprzedza datę OSK, zakres wrześniowego widoku miesiąca odpowiada północy lokalnej organizacji, a godzina 10:00 zapisana w formularzu pozostaje 10:00 w strefie organizacji.
- Chromium: lokalne 02:30 w lokalnym dniu organizacji przejścia wiosennego (luka) i jesiennego (powtórzenie) nie tworzy zdarzenia ani jazdy.
- API Contract Gate i traceability obejmują nowy kontekst kalendarza.

## Granice

Brak automatycznej rezerwacji i akceptacji propozycji, brak zmian w historii jazd, brak automatycznych grantów, wysyłek SMS/e-mail/push, dostawców, produkcji i demo. Nie zmieniamy konfiguracji żadnej szkoły. PKK/PWPW pozostaje poza zakresem.


## A17 — przekrojowa integralność grafiku i ICS

Strefa `organizations.timezone` jest jedynym źródłem prawdy dla:
- granic dat w eksporcie ICS i prywatnym kanale ICS,
- lokalnych dni i godzin w seriach jazd cyklicznych,
- generatora propozycji grafiku i generatora wolnych terminów,
- ważności kategorii w wolnych slotach, waitliście i publikacji samoobsługowej,
- widoków biura, instruktora i kursanta, w tym wniosków o termin.

Wartości instants pozostają UTC/offset-aware w bazie. Zakresy dni są wyznaczane jako lokalna północ do następnej lokalnej północy, a dopiero potem konwertowane na UTC; doba może mieć 23, 24 lub 25 godzin. Klient nie może przekazywać własnej strefy jako autorytetu. Brak lub nieprawidłowa strefa organizacji blokuje operację zamiast używać domyślnej strefy urządzenia.

Testy przekrojowe obejmują eksport w `America/Los_Angeles`, lokalne dni DST 23/25 h, powtarzaną godzinę jesienną, serię cykliczną w strefie innej niż Warszawa, listę kursanta i uprawnienia/izolację tenantów. Dodatkowe dowody przeglądarkowe i pełne bramki CI pozostają warunkiem zamknięcia A17.
