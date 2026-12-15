# 265. Tygodniowy planer pojazdów

## Cel

Biuro OSK może ocenić wykorzystanie floty w całym tygodniu i rozpocząć planowanie jazdy bez przełączania filtrów pojazdów oraz ręcznego szukania wolnej godziny.

## Widok

- Nowy widok „Pojazdy” obok widoków miesiąca, tygodnia, dnia, instruktorów i kursanta.
- Okres poniedziałek–niedziela, osobna kolumna dla każdego zaznaczonego aktywnego pojazdu.
- Wpisy są grupowane według pojazdu i dnia, chronologicznie; wpisy bez pojazdu trafiają do oddzielnej kolumny.
- Istniejące filtry typu wpisu, instruktora, pojazdu, lokalizacji, kursanta, statusu i wyszukiwarka nadal sterują widocznością.
- Kolumny przewijają się poziomo na wąskich ekranach; identyfikacja pojazdu pokazuje markę, model i numer rejestracyjny.

## Szybkie rozpoczęcie jazdy

- Akcja w dniu pojazdu otwiera istniejący formularz formalnej jazdy z typem, pojazdem i datą wstępnie ustawionymi.
- Proponowana pierwsza godzina jest pierwszym 60-minutowym oknem bez znanych zajętości tego pojazdu, od 08:00 do 19:00 co 30 minut.
- Brak pasującego okna wyłącza akcję.
- Propozycja uwzględnia wszystkie pobrane wpisy dnia niezależnie od filtrów prezentacji; nie jest rezerwacją ani gwarancją dostępności kursanta, instruktora lub lokalizacji.

## Bezpieczeństwo i źródło prawdy

- Widok korzysta z istniejącej, tenant-scoped projekcji kalendarza i istniejących uprawnień.
- Nie dodaje endpointu, migracji, uprawnienia, grantu ani przełącznika aktywacji OSK.
- Szybkie rozpoczęcie jazdy nie tworzy claimów. Zapis nadal przechodzi przez istniejący formalny endpoint jazd, aktywny kurs i transakcyjne `TrainingSessionService` / `ScheduleClaimService` / PostgreSQL.
- Nie zmienia kursanta ani kursu; wielokursowy wybór pozostaje jawny w formularzu.

## Reverse-engineering traceability

- `specs/screens/calendar.yml`: zachowano główny kalendarz jako jeden planer zasobów; widok pojazdów jest własnym rozszerzeniem operacyjnej pracy biura (`OWN_PRODUCT_DECISION`), nie twierdzeniem o niezweryfikowanym zachowaniu konkurenta.
- `docs/237-calendar-instructor-week-planner.md`: analogiczny tydzień, chronologiczne wpisy, szybki start i nieautorytatywność podglądu.
- `docs/238-calendar-lesson-reschedule-editor.md`, `docs/239-calendar-resource-availability-preflight.md`, `docs/240-calendar-keyboard-touch-reschedule.md`, `docs/242-calendar-driving-schedule-proposals.md`, `docs/243-calendar-role-focused-views.md`, `docs/264-calendar-multi-instructor-availability-comparison.md`: zachowane wersjonowanie edycji, preflight informacyjny, dostępność, transakcyjna kontrola konfliktów i scope.
- `docs/96-reverse-engineering-preservation-contract.md` i `specs/reverse-engineering-manifest.yml`: confirmed screen scope pozostaje zachowany; nowa zdolność jest jawnie własną decyzją.

## Testy akceptacyjne

- Chromium: tworzy formalną jazdę z pojazdem, otwiera widok pojazdów, sprawdza kolumnę, chronologię, oddzielną grupę bez pojazdu i szybkie rozpoczęcie z prefill pojazdu/dnia/godziny.
- Istniejące Feature/Policy, PostgreSQL runtime, Pint, PHPStan, frontend lint/typecheck/build, browser-e2e, Secret Scan, Traceability i API Contract Gate pozostają wymagane.
