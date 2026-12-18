# 412. Kalendarz — ważność dokumentów zasobów przy planowaniu jazd

## Zakres danych

Planowanie formalnej jazdy korzysta z istniejących, bieżących rekordów dokumentów instruktora i pojazdu:
- instruktor: uprawnienie instruktora, badanie lekarskie, badanie psychologiczne;
- pojazd: badanie techniczne i ubezpieczenie OC;
- AC pozostaje dokumentem opcjonalnym i jego wygaśnięcie nie blokuje jazdy;
- lokalizacje nie mają obecnie modelu dokumentów ani zdefiniowanych wymaganych typów dokumentów, więc nie powstaje fikcyjny wymóg ani nowa migracja.

Brak rekordu dokumentu nie jest interpretowany jako wygasły dokument. Kontrola dotyczy wyłącznie istniejących, nie-zastąpionych rekordów z datą ważności.

## Zachowanie

POST /api/v1/calendar/driving-lessons/preflight zwraca:
- blocked oraz document_checks.blockers dla wymaganych dokumentów wygasłych przed lokalną datą jazdy;
- document_checks.warnings dla dokumentów wygasających od dnia jazdy do 30 dni po niej;
- available=false dla blokady dokumentowej lub konfliktu zasobów; samo ostrzeżenie nie zmienia available.

Każda pozycja zawiera zasób, typ dokumentu, valid_until oraz czytelny komunikat po polsku. Datę jazdy wyznacza strefa Europe/Warsaw. Po zmianie danych formularz czyści poprzednią ocenę, czeka na aktualny preflight i nie pozwala wysłać formularza podczas sprawdzania ani po potwierdzonej blokadzie.

## Integralność zapisu

Ta sama kontrola działa wewnątrz transakcyjnego TrainingSessionService przy tworzeniu i edycji praktycznej jazdy. Pominięcie preflight, nieaktualna odpowiedź UI ani ręczne wywołanie API nie omija blokady. Wyjątek jest zwracany jako konflikt HTTP, a operacja nie tworzy sesji ani claimów. Ostrzeżenia nie blokują zapisu.

Nie dodano uprawnień, grantów, ról, flag ani automatycznej aktywacji. Nie dodano modelu dokumentów lokalizacji, ponieważ aktualny produkt nie definiuje dla lokalizacji wymaganych dokumentów. Testy używają wyłącznie syntetycznych rekordów.

## Weryfikacja

- PostgreSQL: wygasłe badanie lekarskie i techniczne blokują preflight oraz zapis bez utworzenia sesji; dokumenty wygasające w ciągu 30 dni ostrzegają, ale zapis przechodzi; wygasłe AC jest ignorowane.
- Chromium: ostrzeżenie OC pozostawia przycisk zapisu dostępny; wygasłe badanie techniczne pokazuje powód i blokuje wysłanie formularza.
- API Contract Gate opisuje rozszerzoną odpowiedź preflight.
