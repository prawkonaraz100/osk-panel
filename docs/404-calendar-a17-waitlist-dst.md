# 404. Kalendarz — waitlista i jednoznaczny czas lokalny OSK

## Cel

Preferencje waitlisty są lokalnymi datami i godzinami organizacji. Godzina nieistniejąca podczas wiosennego skoku DST ani powtórzona podczas jesiennego cofnięcia nie wskazuje jednego UTC instant i musi zostać odrzucona przed zapisem.

## Dowód PostgreSQL

`CalendarInternalWaitlistTest::test_waitlist_rejects_dst_gap_and_repeated_minutes_then_matches_post_transition_slots` ustawia organizację na `America/Los_Angeles`:
- 2027-03-14 02:30 — nieistniejąca godzina; API odrzuca ją walidacją i nie tworzy wpisu;
- 2026-11-01 01:30 — powtórzona godzina; API odrzuca ją walidacją i nie tworzy wpisu;
- 2026-11-08 09:00–11:00 — jednoznaczne preferencje są zapisane jako 17:00–19:00 UTC, a sugestie zwracają slot 18:00 UTC mieszczący się w tym oknie.

## Dowód Chromium

Chromium działa w `America/Los_Angeles`, OSK w `Europe/Warsaw`. Formularz waitlisty odrzuca warszawskie 2027-03-28 02:30 (DST gap) i 2026-10-25 02:30 (powtórzona godzina) przed wysłaniem POST. Poprawne 2027-04-04 10:00–11:00 zapisuje się jako 08:00–09:00 UTC. Wpis pozostaje oczekujący; test nie przedstawia ani nie akceptuje terminu.

## Granice

Dowód zamyka wyłącznie walidację czasu preferencji i filtrowanie sugestii w waitliście. A17 pozostaje otwarte dla pozostałych projekcji, pełnego ręcznego odbioru operatora i pozostałych ścieżek dostępności. CRM pozostaje **NIE WYDAWAĆ**; A21 pozostaje `BLOCKED_EXTERNAL_EVIDENCE`. Bez produkcji/demo, automatycznej aktywacji OSK, SMS/e-mail/push, płatnych dostawców, płatności online i zmian PKK/PWPW.

Wymagane przed merge: pełne Implementation CI oraz API Contract Gate SUCCESS na identycznym finalnym SHA.
