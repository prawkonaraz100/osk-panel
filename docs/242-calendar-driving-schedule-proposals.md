# 242. Propozycje grafiku jazd dla biura

## Cel

Biuro OSK może wygenerować zestaw propozycji praktycznych jazd dla aktywnego kursu, zobaczyć konflikty i wybrać terminy do zapisania. Generator wykorzystuje zapisany tygodniowy grafik instruktora oraz aktualne zajętości kursanta, instruktora, pojazdu i lokalizacji.

## Przebieg

1. Operator wybiera kursanta, aktywny kurs, instruktora, zakres do 14 dni, czas jazdy, krok propozycji i opcjonalne zasoby.
2. Serwer odczytuje tygodniowe przedziały instruktora w strefie IANA aktywnej organizacji i tworzy ograniczoną listę kandydatów.
3. Każdy kandydat otrzymuje wynik konfliktów dla wspólnych claims, nieobecności instruktora i opublikowanych wolnych terminów dostępności.
4. Podgląd jest tymczasowy i podpisany szyfrowanym tokenem powiązanym z sesją, członkostwem i organizacją. Token wygasa po 20 minutach.
5. Biuro wybiera do 12 niekolidujących propozycji i jawnie zatwierdza zapis.
6. Serwer ponownie sprawdza uprawnienia, aktywność kursu, zasoby i wszystkie claims podczas zapisu. Cały wybrany zestaw zapisuje się atomowo albo nie zapisuje się żaden termin.

## Granice i bezpieczeństwo

- Preview nie tworzy TrainingSession, AvailabilitySlot, rezerwacji ani claims.
- Akceptacja wymaga training_sessions.create; uprawnienie jest default-deny i nie jest automatycznie nadawane przez tę funkcję.
- Dane są tenant-scoped; kurs, instruktor, pojazd i lokalizacja muszą należeć do aktywnej organizacji.
- Konflikty obejmują kursanta, instruktora, pojazd, lokalizację, nieobecności instruktora i już opublikowane wolne sloty.
- Akceptacja używa istniejącego TrainingSessionService i ScheduleClaimService, które wykonują atomową kontrolę konfliktów i audyt.
- Propozycja jest powiązana z konkretną sesją uwierzytelnioną i członkostwem; nie można jej przenieść między organizacjami.
- Zakres: 14 dni, 30–180 minut, krok 15–120 minut, maksymalnie 60 kandydatów na podgląd i 12 zapisów w jednej akceptacji.
- Niejednoznaczne lub nieistniejące lokalne godziny DST są pomijane.
- Nie wysyła SMS/e-mail/push, nie korzysta z płatnych dostawców i nie publikuje terminów kursantom.
- Brak migracji danych i zmian PKK/PWPW. Bez wdrożeń produkcyjnych/demo i bez auto-aktywacji OSK.

## Testy akceptacyjne

- Feature: kandydaci wolni i konfliktowi, brak zapisów przy preview, jawna akceptacja, konflikt powstały po preview, rollback całej akceptacji, default-deny i odrzucenie tokenu/wyboru niezgodnego z preview.
- Chromium E2E: zapis grafiku instruktora, utworzenie konfliktu, podgląd propozycji, potwierdzenie braku zapisów przed akceptacją i zapis tylko wybranych terminów.
- Frontend: lint, typecheck i build.
- Backend: Pint, PHPStan i PostgreSQL runtime suite.
