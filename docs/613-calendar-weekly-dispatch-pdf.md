# 613. Kalendarz — drukowalny tygodniowy plan dyspozytorni

## Luka operacyjna

Dyspozytornia tygodnia daje biuru zsynchronizowany obraz instruktorów, pojazdów i jazd wymagających przydziału, ale nie ma kompletnego, drukowalnego planu tygodnia. Plan dnia PDF nie wystarcza do odprawy tygodniowej, koordynacji zmian i pracy biura poza ekranem. Eksport ICS służy do prywatnych kalendarzy i nie zastępuje czytelnej, zbiorczej listy operacyjnej.

## Zachowanie

- Operator może pobrać PDF dla wybranego tygodnia poniedziałek–niedziela, wyznaczonego w aktywnej strefie IANA OSK.
- Dokument zawiera nazwę OSK, zakres dat, strefę, czas wygenerowania i sumaryczne liczby jazd: zaplanowane, zakończone, anulowane oraz wymagające przydziału.
- Każda formalna jazda praktyczna jest wykazana dokładnie raz z lokalną datą i godziną OSK, kursantem, instruktorem, pojazdem, lokalizacją oraz statusem.
- Brak instruktora lub pojazdu jest jawnie oznaczony jako brak przydziału; eksport nie dopisuje fikcyjnych zasobów.
- Wpisy są sortowane deterministycznie po lokalnym dniu, godzinie i stabilnym identyfikatorze. Długie listy przechodzą na kolejne strony z powtarzanym nagłówkiem i stopką.
- Pusty tydzień generuje prawidłowy PDF z komunikatem o braku jazd.
- Dane pochodzą z istniejącej, autoryzowanej projekcji kalendarza; zakres tenant i scope pozostają identyczne z ekranem. Eksport nie poszerza widoczności danych.
- Pobranie jest tylko do odczytu i nie tworzy ani nie zmienia jazd, claims, rezerwacji, slotów ani powiadomień.

## Integralność i granice

- Wykorzystanie istniejących danych CalendarEventService i istniejącego wzorca renderer/stream download PDF.
- Rozszerzenie istniejącej trasy /calendar/day-plan.pdf korzysta z istniejącego calendar.view; tryb tygodniowy jest wybierany parametrem week_start, bez nowej trasy HTTP, uprawnień, grantów, ról, tabel lub migracji.
- Walidacja wymaga prawidłowego lokalnego poniedziałku tygodnia; zakres zawsze wynosi dokładnie siedem lokalnych dni i poprawnie obejmuje tydzień przechodzący przez DST.
- Odpowiedź ma Cache-Control: private, no-store, poprawny typ PDF i jawne nagłówki strefy/liczby rekordów.
- Bez produkcji/demo, automatycznego włączania OSK, SMS/e-mail/push, płatności, płatnych dostawców i zmian PKK/PWPW.
- CRM pozostaje NIE WYDAWAĆ; A17 OPEN; A21 BLOCKED_EXTERNAL_EVIDENCE; default-deny bez zmian.

## Testy akceptacyjne

- PostgreSQL: PDF zawiera wyłącznie rekordy dozwolone dla aktywnego tenanta i zakresu uprawnień; nie ujawnia danych obcego OSK.
- Feature: tydzień lokalny obejmuje dokładnie poniedziałek 00:00 do następnego poniedziałku 00:00 także w tygodniu zmiany DST.
- Feature: formalna jazda jest uwzględniona dokładnie raz; brak pojazdu/instruktora jest jawnie oznaczony.
- Feature: pusty tydzień, wiele stron, polskie znaki, deterministyczna kolejność i nagłówki odpowiedzi.
- Feature: żądanie z datą niebędącą poniedziałkiem lub niepoprawną datą jest odrzucane.
- Chromium: wybór tygodnia w dyspozytorni, pobranie PDF, poprawna nazwa pliku i brak jakichkolwiek mutacji API.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed Ready/merge.