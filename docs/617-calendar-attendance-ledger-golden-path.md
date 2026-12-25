# 617. Kalendarz — obecność, zakończenie jazdy i ledger godzin

## Luka operacyjna

Po zaplanowaniu pierwszej jazdy system musi poprawnie przeprowadzić ją przez wykonanie i rozliczenie szkolenia. Oddzielne testy sesji, obecności, ledgera i postępów nie dowodzą, że operator może bez utraty kontekstu przejść cały proces ani że godziny zostaną naliczone dokładnie raz.

## Zakres

- Jeden rzeczywisty scenariusz Chromium rozpoczyna się od zaplanowanej praktycznej jazdy powiązanej z aktywnym kursem i kursantem.
- Operator odczytuje szczegóły jazdy, potwierdza obecność i jawnie kończy sesję zgodnie z istniejącą maszyną stanów.
- Test weryfikuje zapis TrainingSession i append-only TrainingHourLedgerEntry w PostgreSQL oraz projekcję wykorzystanych godzin praktyki i postępu kursanta.
- Odświeżenie, ponowny odczyt i bezpieczne ponowienie tej samej komendy nie mogą podwójnie naliczyć godzin.
- Przed dozwoloną sekwencją niepoprawne przejścia, brak uprawnienia, brak wymaganej obecności i obcy tenant nie mogą utworzyć wpisu ledger ani zmienić postępu.
- Backend domenowy, API i PostgreSQL są rzeczywiste; bez mockowania domeny.

## Zasady bezpieczeństwa

- Potwierdzenie obecności i zakończenie są osobnymi, jawnymi akcjami operatora.
- Nie wprowadzać automatycznego kończenia, automatycznego potwierdzania obecności ani samodzielnego rozliczania przez kursanta.
- Nie dodawać grantów, ról ani wyjątków od default-deny.
- Nie uruchamiać SMS/e-mail/push, dostawców płatnych ani integracji PKK/PWPW.
- CRM pozostaje **NIE WYDAWAĆ**; A17 **OPEN**; A21 **BLOCKED_EXTERNAL_EVIDENCE**.

## Kryteria akceptacji

1. Chromium przechodzi od zaplanowanej jazdy do jawnego potwierdzenia obecności i zakończenia sesji.
2. API potwierdza prawidłowy status sesji, a PostgreSQL zawiera dokładnie jeden ledger credit o poprawnym kursie, typie i liczbie minut.
3. Agregaty kursu i projekcja postępu pokazują naliczone minuty praktyki, bez zmiany godzin teorii.
4. Ponowny odczyt i ponowienie idempotentnej komendy nie tworzą drugiego wpisu ani nie zmieniają sumy.
5. Negatywne próby (brak obecności, nieprawidłowy status, brak uprawnienia, obcy tenant) kończą się odmową bez efektów ubocznych.
6. Pełne Implementation CI i API Contract Gate kończą się SUCCESS na identycznym finalnym SHA przed Ready/merge.
