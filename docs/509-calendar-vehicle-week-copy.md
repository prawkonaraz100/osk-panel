# 509. Kopiowanie tygodnia pojazdu z podglądem konfliktów

## Zakres

Kalendarz obsługuje kopiowanie pojedynczego dnia pojazdu, ale nie całego tygodnia. Nowy panel kopiuje zaplanowane jazdy przypisane do wybranego pojazdu z siedmiu dni OSK na odpowiadające im dni następnego tygodnia. Pojazd pozostaje ten sam; kursant, instruktor, kurs, lokalizacja i miejsce spotkania są zachowane.

## Przepływ operatora

1. Operator wybiera poniedziałek tygodnia źródłowego i aktywny pojazd.
2. System pobiera maksymalnie 50 zaplanowanych jazd praktycznych z siedmiu dni OSK.
3. Dla każdej jazdy wyznacza odpowiadający termin następnego tygodnia, zachowując lokalne godziny OSK i czas trwania.
4. Serwerowy preflight sprawdza kursanta, instruktora, pojazd, lokalizację, nieobecności instruktora i wymagane dokumenty.
5. Konflikty nie są automatycznie pomijane. Operator musi jawnie zaznaczyć pominięcie każdej konfliktowej jazdy; zapis wymaga co najmniej jednej bezkonfliktowej pozycji.
6. Jedno jawne potwierdzenie zapisuje wyłącznie wybrane pozycje przez istniejący idempotentny bulk-copy. Finalna transakcja ponownie sprawdza uprawnienia, tenant, kurs, dokumenty i claims; audyt powstaje w kanonicznym przepływie TrainingSession. Nieprawidłowe lub niejednoznaczne godziny lokalne blokują podgląd.

## Granice

Brak nowych endpointów, migracji, uprawnień, grantów, auto-umawiania, automatycznego pomijania konfliktów, SMS/e-mail/push, płatnych dostawców, płatności, wdrożeń lub aktywacji funkcji dla OSK. CRM NIE WYDAWAĆ; A17 OPEN; A21 BLOCKED_EXTERNAL_EVIDENCE.

## Testy

PostgreSQL feature i Chromium E2E obejmują kopiowanie wybranych jazd, konflikt zasobu i jawne pominięcie, zachowanie źródła, tenant isolation, default-deny, granice tygodnia i strefę IANA OSK.
