# 614. Kopiowanie całego tygodnia dyspozytorni OSK z podglądem konfliktów

## Luka operacyjna

Kalendarz pozwala kopiować dzień, tydzień lub miesiąc pojedynczego instruktora albo pojazdu. Biuro odtwarzające pełny grafik OSK na kolejny tydzień musi powtarzać operację dla każdego zasobu. Brakuje jednej operacji na całym tygodniu dyspozytorni, zachowującej istniejące przypisania.

## Przepływ operatora

1. Operator wskazuje poniedziałek tygodnia źródłowego; tydzień docelowy to następny tydzień.
2. System pobiera maksymalnie 50 zaplanowanych praktycznych jazd z poniedziałku–niedzieli według strefy IANA OSK. Pomija zakończone, anulowane, zwykłe wydarzenia kalendarza oraz jazdy bez przypisanego instruktora lub aktywnego kursu.
3. Dla każdej jazdy zachowuje kursanta/kurs, instruktora, pojazd, lokalizację, miejsce spotkania, dzień tygodnia, lokalną godzinę i czas trwania. Żaden zasób nie jest automatycznie podmieniany.
4. Serwerowy preflight istniejących reguł sprawdza każdy termin docelowy. Podgląd prezentuje konflikty kursanta, instruktora, pojazdu i lokalizacji, nieobecności oraz blokady/ostrzeżenia dokumentów.
5. Konfliktowe pozycje nie są automatycznie pomijane. Operator musi jawnie zaznaczyć pominięcie każdej z nich; zapis wymaga co najmniej jednej wybranej pozycji bez konfliktów.
6. Jedno jawne potwierdzenie zapisuje wyłącznie wybrane pozycje przez istniejący idempotentny bulk-copy. Zapis jest atomowy; błąd jednej wybranej pozycji wycofuje całą paczkę. Tydzień źródłowy pozostaje bez zmian.

## Bezpieczeństwo i granice

- Podgląd jest odczytowy i nie rezerwuje zasobów. Zapis ponownie sprawdza kurs, tenant, uprawnienia, dokumenty i claims w kanonicznym TrainingSessionService.
- Używane jest istniejące training_sessions.create, tenant scoping, idempotency key i audyt nowych TrainingSessions. Brak nowych grantów/auto-grantów, ról, tabel, migracji i alternatywnej ścieżki zapisu.
- Źródłowy tydzień musi zaczynać się w poniedziałek; limit 50 jazd na operację. Nieistniejące lub niejednoznaczne godziny lokalne DST blokują podgląd.
- Nie kopiujemy frekwencji, rozliczeń, historii ukończenia ani historii lifecycle.
- Bez auto-umawiania, automatycznego pomijania konfliktów, powiadomień, SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo ani aktywacji funkcji dla OSK.
- CRM pozostaje NIE WYDAWAĆ; A17 OPEN; A21 BLOCKED_EXTERNAL_EVIDENCE.

## Testy akceptacyjne

- Feature/PostgreSQL: tenant isolation, default-deny, granice tygodnia OSK, konflikt późniejszej pozycji powoduje atomowy rollback, a źródłowe jazdy pozostają niezmienione.
- Chromium: tydzień źródłowy z kilkoma instruktorami i pojazdami, konflikt jednego terminu docelowego, brak zapisu w podglądzie, jawne pominięcie konfliktu, jedno potwierdzenie zapisuje pozostałe pozycje i zachowuje przypisania.
- Brak zapisów przed potwierdzeniem; testy obejmują zmianę strefy urządzenia względem OSK.
- Pełne Implementation CI oraz API Contract Gate muszą przejść na identycznym finalnym SHA przed merge.
