# 508. Kopiowanie tygodnia instruktora z podglądem

## Problem operacyjny

Istniejące kopiowanie grafiku instruktora obejmuje pojedynczy dzień. Biuro, które powtarza plan tygodniowy, musi wykonywać operację wielokrotnie. Nowy przepływ kopiuje zaplanowane jazdy całego tygodnia na odpowiadające im dni następnego tygodnia.

## Przepływ operatora

1. Operator wskazuje poniedziałek tygodnia źródłowego i aktywnego instruktora.
2. System pobiera maksymalnie 50 zaplanowanych jazd praktycznych z siedmiu dni w strefie IANA OSK; pomija zakończone, anulowane i zwykłe wydarzenia kalendarza.
3. Cel jest automatycznie wyznaczany jako następny tydzień. Zachowywane są kursant/kurs, pojazd, lokalizacja, miejsce spotkania, dzień tygodnia, lokalna godzina i rzeczywisty czas trwania. Instruktor pozostaje ten sam.
4. Dla każdej pozycji wykonywany jest istniejący serwerowy preflight. Podgląd pokazuje kursanta, pojazd, godziny lokalne OSK, konflikty kursanta/instruktora/pojazdu/lokalizacji, nieobecności instruktora, blokady dokumentów i ostrzeżenia.
5. Konfliktowe pozycje nie są domyślnie pomijane. Operator musi jawnie zaznaczyć pominięcie każdej z nich. Zapis jest dostępny tylko, jeśli każda konfliktowa pozycja została jawnie pominięta i pozostała co najmniej jedna bezkonfliktowa pozycja.
6. Jedno jawne potwierdzenie wysyła wyłącznie wybrane bezkonfliktowe pozycje do istniejącego idempotentnego bulk-copy. Zapis wybranej paczki jest atomowy; błąd jednej wybranej pozycji wycofuje całą paczkę.

## Granice i bezpieczeństwo

- Podgląd jest odczytowy i nie rezerwuje zasobów. Finalny zapis ponownie waliduje kurs, tenant, dokumenty i claims w kanonicznym TrainingSessionService.
- Wykorzystywane są istniejące uprawnienie training_sessions.create, tenant scoping, idempotency key i audyt nowych TrainingSessions; brak nowych grantów lub auto-grantów.
- Maksymalnie 50 jazd na tydzień. Tydzień źródłowy musi zaczynać się w poniedziałek.
- Nie kopiujemy frekwencji, rozliczeń, historii ukończenia ani historii lifecycle.
- Nie ma automatycznego umawiania, automatycznego pomijania konfliktów, powiadomień, płatności, zewnętrznych providerów, migracji, produkcji/demo ani aktywacji funkcji dla OSK.
- CRM pozostaje NIE WYDAWAĆ; A17 OPEN; A21 BLOCKED_EXTERNAL_EVIDENCE.

## Testy akceptacyjne

- PostgreSQL/Feature: wybrana paczka tworzy wyłącznie wskazane nowe TrainingSessions z kursantem, instruktorem i claims; istniejące testy potwierdzają atomic rollback i default-deny.
- Chromium: źródłowy tydzień z dwoma jazdami, konflikt w jednym odpowiadającym terminie docelowym, domyślnie brak zgody na pominięcie, jawne pominięcie konfliktu, zapis tylko drugiej jazdy i zachowanie źródła.
- Testy obejmują granice tygodnia i strefę OSK; żaden zapis nie następuje przed potwierdzeniem operatora.
