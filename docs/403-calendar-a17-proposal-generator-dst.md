# 403. Kalendarz — podgląd propozycji grafiku przez DST

## Cel

Podgląd propozycji jazd ma generować kandydatów według lokalnych tygodniowych okien instruktora OSK, a nie strefy przeglądarki. Okno, które przecina zmianę offsetu albo zawiera niejednoznaczną godzinę, nie może tworzyć mylących kandydatów.

## Dowód PostgreSQL

`DrivingScheduleProposalCoreTest::test_proposal_generator_skips_dst_transition_windows_and_keeps_following_local_sunday_slots` ustawia OSK na `America/Los_Angeles` i tygodniowy przedział niedzielny 01:00–04:00.

- Jesień 2026: niedzielne okno z powtarzaną godziną jest pomijane; następna niedziela zwraca trzy jednoznaczne sloty lokalne 01:00, 02:00, 03:00, odpowiadające UTC 09:00, 10:00, 11:00.
- Wiosna 2027: niedzielne okno przechodzące przez nieistniejący czas jest pomijane; następna niedziela zwraca trzy jednoznaczne sloty lokalne 01:00, 02:00, 03:00, odpowiadające UTC 08:00, 09:00, 10:00.

Oba podglądy pozostają read-only: brak treningów i resource claims.

## Dowód Chromium

Chromium działa w `America/Los_Angeles`, OSK w `Europe/Warsaw`. Operator zapisuje niedzielny szablon 01:00–04:00 i prosi o podgląd zakresu obejmującego warszawską zmianę czasu wiosną 2027. Niedziela przejścia zostaje pominięta; następna niedziela zwraca trzy propozycje 01:00–04:00 czasu OSK z dokładnymi UTC instants. Test potwierdza, że podgląd nie tworzy jazd, terminów dostępności ani rezerwacji.

## Granice

To zamyka wyłącznie dowód DST generatora propozycji. A17 pozostaje otwarte dla waitlisty, pozostałych projekcji i niezależnego odbioru operatora. CRM pozostaje **NIE WYDAWAĆ**; A21 pozostaje `BLOCKED_EXTERNAL_EVIDENCE`. Bez produkcji/demo, automatycznej aktywacji OSK, SMS/e-mail/push, płatnych dostawców, płatności online i zmian PKK/PWPW.

Wymagane przed merge: pełne Implementation CI oraz API Contract Gate SUCCESS na identycznym finalnym SHA.
