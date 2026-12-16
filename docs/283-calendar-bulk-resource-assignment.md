# 283. Kalendarz — atomowe zbiorcze przydzielanie zasobów do jazd

## Luka operacyjna

Kolejka „Jazdy do przydzielenia” (#417) pokazuje zaplanowane formalne jazdy bez instruktora lub pojazdu, ale biuro musi otwierać edytor i zapisywać każdą pozycję osobno. Przy większej liczbie braków powtarza te same czynności i ryzykuje częściowe uporządkowanie grafiku.

## Zachowanie

- Operator zaznacza od 2 do 20 jazd w istniejącej kolejce „Do przydzielenia”.
- Wybiera opcjonalnie wspólnego instruktora i/lub pojazd. Puste pole zachowuje zasób przypisany już do konkretnej jazdy.
- Jeżeli zaznaczona jazda nie ma instruktora lub pojazdu, operator musi wskazać brakujący zasób przed uruchomieniem zapisu.
- Podsumowanie i jawne potwierdzenie poprzedzają jedną komendę POST /api/v1/calendar/driving-lessons/bulk-assign.
- Backend sortuje identyfikatory dla deterministycznego porządku blokad, blokuje wybrane rekordy, sprawdza tenant, typ practical, status planned, nadal istniejący brak zasobów i wersje wszystkich jazd.
- Każda zmiana korzysta z istniejącego TrainingSessionService::update, training_sessions.edit, semantyki wersji i kanonicznej transakcyjnej kontroli ScheduleClaimService/PostgreSQL.
- Cała paczka zapisuje się w jednej transakcji. Konflikt zasobu, nieaktualna wersja, brak uprawnienia lub błąd jednej pozycji wycofuje wszystkie zmiany.
- Operacja ma Idempotency-Key; identyczny replay zwraca poprzedni wynik bez ponownego zwiększania wersji.
- Po sukcesie kalendarz odświeża projekcję i usuwa z kolejki pozycje, które mają już wymagane zasoby.

## Autoryzacja i granice

- Wymagane jest istniejące training_sessions.edit dla każdej sesji, z dotychczasowym tenant/own/assigned scope.
- Nie dodajemy uprawnień, grantów, ról, flag ani automatycznego przydziału.
- Operacja nie zmienia terminu, kursanta, kursu, statusu, obecności ani rozliczonych minut.
- Brak automatycznego wyboru zasobów, rezerwacji, publikacji, anulowania i powiadomień.
- Brak SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, aktywacji CRM/OSK i zmian PKK/PWPW.
- CRM pozostaje NIE WYDAWAĆ; A21 pozostaje BLOCKED_EXTERNAL_EVIDENCE.

## Testy akceptacyjne

- PostgreSQL: dwie jazdy bez pojazdu dostają wspólny pojazd atomowo; claim set zawiera student/instructor/vehicle dla każdej jazdy, kursy pozostają niezmienione.
- PostgreSQL: nieaktualna wersja dowolnej pozycji wycofuje całą paczkę; wersje i claims pozostają bez zmian.
- Idempotency: replay nie zwiększa wersji drugi raz.
- Chromium: biuro zaznacza dwie pozycje kolejki, wybiera pojazd, potwierdza jedną operację i widzi odświeżoną pustą kolejkę.
- Pełne Implementation CI i API Contract Gate na identycznym finalnym SHA przed merge.
