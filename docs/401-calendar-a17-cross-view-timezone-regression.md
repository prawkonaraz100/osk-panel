# 401. Kalendarz — przekrojowy test strefy OSK w widokach zasobów

## Cel

A17 wymaga, aby strefa organizacji była autorytetem nie tylko w formularzu i głównym kalendarzu, ale także w tygodniowych projekcjach instruktora i pojazdu oraz osi dnia. Testy tych widoków uruchomione wyłącznie w strefie urządzenia mogłyby przeoczyć przesunięcie daty o dzień lub godzin w projekcji zasobów.

## Dowód

Nowy scenariusz Chromium w `tests/Browser/specs/resources-calendar.spec.js` ustawia strefę przeglądarki `America/Los_Angeles`, podczas gdy OSK pozostaje w `Europe/Warsaw`.

Dla jednej syntetycznej jazdy zaplanowanej na wtorek 15.09.2026 w godzinach 10:00–11:00 czasu OSK scenariusz sprawdza:
- widok tygodniowy instruktora — właściwy lokalny dzień i godzina;
- widok tygodniowy pojazdu — ten sam dzień i godzina;
- dobową oś czasu — jedna jazda o 10:00–11:00, etykieta Europe/Warsaw oraz pełne lokalne 24 godziny;
- dokładne półotwarte zakresy UTC wysyłane do API: 14.09 00:00–21.09 00:00 czasu OSK dla tygodnia i 15.09 00:00–16.09 00:00 dla dnia.

Test nie zmienia danych, API, uprawnień, harmonogramu ani konfiguracji OSK. Potwierdza istniejące zachowanie w dodatkowym kontekście przeglądarki.

## Granice

To jest zamknięcie wyłącznie wymienionego wycinka automatycznej regresji A17. Pozostają pozostałe projekcje dostępności, generatora propozycji, waitlisty i kursanta, pełny audyt wszystkich modułów oraz niezależny odbiór operatora. CRM pozostaje **NIE WYDAWAĆ**; A21 pozostaje `BLOCKED_EXTERNAL_EVIDENCE`. Bez produkcji/demo, aktywacji szkół, SMS/e-mail/push, płatności, płatnych dostawców i zmian PKK/PWPW.

Wymagane przed merge: pełne Implementation CI oraz API Contract Gate SUCCESS na identycznym finalnym SHA.
