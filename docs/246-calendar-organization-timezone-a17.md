# A17 — czas lokalny organizacji w kalendarzu OSK

**Status: A17 calendar/ICS implementation in PR #366 — exact-head CI required. CRM remains NIE WYDAWAĆ.**

## Problem

Strefa `organizations.timezone` jest autorytatywna dla kalendarza OSK. Offset przeglądarki i stałe `Europe/Warsaw` nie mogą rozstrzygać daty, slotu ani czasu lekcji. Audyt obejmuje biuro, instruktora, kursanta, grafiki dzienne/tygodniowe, konflikty, wolne sloty, serie, waitlistę, propozycje, self-request, zadania terminowe i ICS. Lokalne datetimes bez offsetu są rozwiązywane w IANA timezone OSK; nieistniejące i powtarzające się godziny DST są odrzucane.

## Zmiana

- Nowy `GET /api/v1/calendar/context` zwraca IANA timezone i bieżący czas organizacji. Endpoint używa istniejącego `calendar.view` i aktywnego członkostwa; odpowiedź jest `private, no-store`.
- Frontend pobiera kontekst przed referencjami i zdarzeniami. Przy błędzie kontekstu nie ładuje kalendarza w niezweryfikowanej strefie.
- Kursor przechowuje cywilną datę jako stabilny dzień UTC, bez zależności od lokalnej strefy urządzenia.
- Granice zakresów kalendarza są konwertowane z lokalnej północy organizacji do UTC, z uwzględnieniem zmian offsetu DST.
- Daty wydarzeń, etykiety, „Dzisiaj”, plan dnia, nawigacja i zakres eksportu korzystają z czasu organizacji.
- Ręczne wydarzenia, dostępność, nieobecności instruktora, waitlista i lekcje cykliczne rozwiązują lokalne datetimes przez wspólny `App\\Support\\OrganizationLocalDateTime`.
- Generator propozycji, dostępność tygodniowa i serie odrzucają niejednoznaczne wystąpienia DST; wystąpienia po zmianie czasu zachowują lokalną godzinę OSK.
- Kalendarz kursanta i ważność kategorii w wolnych slotach/waitliście używają `organizations.timezone`.
- Eksport ICS oraz prywatny kanał instruktora wyznaczają półotwarty zakres dni `[start, end)` w strefie OSK, a zdarzenia serializują jako jednoznaczne UTC (`Z`).
- Wpis formularza jest interpretowany w strefie OSK. Nieistniejące i niejednoznaczne godziny przy zmianie DST są odrzucane przed wysłaniem żądania.
- Wpisy pozostają UTC w API i bazie; zmiana nie modyfikuje zapisanych sesji ani roszczeń zasobów.

## Dowody wymagane w CI

- PostgreSQL: kontekst zwraca strefę aktywnej organizacji, odmawia bez `calendar.view` i nie ujawnia strefy innego tenant-a.
- Chromium w `Pacific/Auckland`: przy zegarze, w którym data urządzenia wyprzedza datę OSK, zakres wrześniowego widoku miesiąca odpowiada warszawskiej północy, a godzina 10:00 zapisana w formularzu pozostaje 10:00 Europe/Warsaw.
- Chromium: lokalne 02:30 w warszawskim dniu przejścia wiosennego (luka) i jesiennego (powtórzenie) nie tworzy zdarzenia ani jazdy.
- API Contract Gate i traceability obejmują nowy kontekst kalendarza.

## Granice

A19 (ręczny przegląd dostępności), A21 (niezależny restore drill) i A02 (odbiór pierwszego OSK) pozostają jawnie otwarte bez niezależnego dowodu. CRM nadal NIE WYDAWAĆ. Brak automatycznej rezerwacji i akceptacji propozycji, brak zmian w historii jazd, brak automatycznych grantów, wysyłek SMS/e-mail/push, dostawców, produkcji i demo. Nie zmieniamy konfiguracji żadnej szkoły. PKK/PWPW pozostaje poza zakresem.
