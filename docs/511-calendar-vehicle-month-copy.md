# 511. Kopiowanie miesiąca pojazdu z podglądem konfliktów

## Zakres

Kalendarz obsługuje kopiowanie pojedynczego dnia i tygodnia pojazdu oraz miesiąca instruktora, ale nie całego miesiąca pojazdu. Nowy panel kopiuje zaplanowane jazdy przypisane do wybranego aktywnego pojazdu z pełnego miesiąca OSK na te same numery dni następnego miesiąca. Pojazd pozostaje ten sam; kursant, instruktor, kurs, lokalizacja i miejsce spotkania są zachowane.

## Przepływ operatora

1. Operator wybiera miesiąc źródłowy i aktywny pojazd w bieżącej organizacji.
2. System pobiera maksymalnie 50 zaplanowanych jazd praktycznych przypisanych do tego pojazdu w pełnym miesiącu OSK.
3. Każda jazda trafia na ten sam numer dnia następnego miesiąca, z zachowaniem lokalnej godziny OSK i czasu trwania. Jeżeli docelowy miesiąc nie ma takiego dnia (np. 31 stycznia → luty), podgląd zostaje zablokowany — system nie przesuwa terminu na ostatni dzień miesiąca.
4. Dla każdej jazdy serwerowy preflight sprawdza kursanta, instruktora źródłowego, wybrany pojazd, lokalizację, nieobecności instruktora i wymagane dokumenty. Podgląd nie tworzy jazd ani claims.
5. Konflikty nie są automatycznie pomijane. Operator musi jawnie zaznaczyć pominięcie każdej konfliktowej jazdy; zapis wymaga co najmniej jednej bezkonfliktowej pozycji.
6. Jedno jawne potwierdzenie zapisuje wyłącznie wybrane pozycje przez istniejący idempotentny bulk-copy. Finalna transakcja ponownie sprawdza uprawnienia, tenant, kurs, dokumenty i claims; audyt powstaje w kanonicznym przepływie TrainingSession.

## Granice

Brak nowych endpointów, migracji, uprawnień, grantów, auto-umawiania, automatycznego pomijania konfliktów, SMS/e-mail/push, płatnych dostawców, płatności, wdrożeń lub aktywacji funkcji dla OSK. CRM NIE WYDAWAĆ; A17 OPEN; A21 BLOCKED_EXTERNAL_EVIDENCE.

## Testy

PostgreSQL feature i Chromium E2E obejmują zapis wybranych jazd, konflikt pojazdu i jawne pominięcie, zachowanie źródłowego instruktora i pojazdu, blokadę nieistniejącego dnia docelowego, tenant isolation, default-deny i granice miesiąca w strefie IANA OSK.
