# A41 — powtarzalny syntetyczny pakiet akceptacyjny CRM

## Cel

Dostarczyć jeden deterministyczny, wyłącznie testowy scenariusz CRM dla dwóch niezależnych OSK. Pakiet ma być odtwarzalny po pełnym rollbacku danych i nie może zależeć od kont, danych osobowych, kontaktów ani dokumentów prawdziwych osób.

## Zawartość pakietu

Każdy OSK otrzymuje:
- właściciela oraz syntetyczne członkostwa biura, instruktora i księgowości z odrębnymi zestawami uprawnień;
- dwóch syntetycznych kursantów i dwa kursy: jeden aktywny oraz jeden anulowany przez kanoniczne polecenie kursu;
- profil wymagań kursu i wpis ewidencji godzin;
- należność przypisaną do aktywnego kursu oraz częściową wpłatę, aby saldo pozostało otwarte;
- utworzoną próbę egzaminu wewnętrznego z rezerwacją jednostki magazynowej;
- zatwierdzoną kartę szkolenia i odpowiadający jej gotowy asset.

Pakiet tworzy dwa różne tenanty, z odrębnymi identyfikatorami, członkostwami i zasobami. Wszystkie nazwiska, nazwy, adresy e-mail i referencje są syntetyczne; identyfikacja kursanta używa jawnej deklaracji braku PESEL, a referencje kursów mają prefiks syntetyczny.

## Powtarzalność i czyszczenie

Tests\Support\CrmAcceptanceDataset jest testowym builderem. Nie jest seederem aplikacji, nie jest uruchamiany przez HTTP ani przez proces wdrożenia.

Tests\Feature\CrmAcceptanceDatasetTest:
1. buduje oba OSK w transakcji testowej;
2. sprawdza dokładne liczniki danych, rozdział ról i stany kursów;
3. sprawdza, że drugi tenant otrzymuje 404 dla obcego kursu, finansów i dokumentu;
4. potwierdza brak powiadomień i brak zdarzeń e-mail/SMS/push;
5. wykonuje rollback całej bazy, sprawdza brak pozostałych organizacji, kursantów, kursów, finansów, prób i dokumentów;
6. resetuje fake storage, ponownie tworzy pakiet i porównuje dokładne liczniki obu tenantów.

Wynik jest deterministyczny pod względem struktury i liczników, mimo że identyfikatory UUID są świeże przy każdym odtworzeniu.

## Granice

- Wyłącznie PostgreSQL/CI i Storage::fake; brak danych prawdziwych osób.
- Brak automatycznego uruchomienia seedera sample-data, brak publicznego endpointu i brak danych demo.
- Brak wysyłek e-mail/SMS/push, zewnętrznych dostawców, płatności online i integracji PKK/PWPW.
- Brak grantów dla rzeczywistych członkostw; wszystkie uprawnienia są przypisane wyłącznie syntetycznym członkom fixture.
- CRM pozostaje **NIE WYDAWAĆ**. A17 pozostaje **OPEN**. A21 pozostaje **BLOCKED_EXTERNAL_EVIDENCE**.

## Dowód odbiorowy

- Tests\Feature\CrmAcceptanceDatasetTest::test_two_osk_acceptance_pack_is_tenant_isolated_and_recreatable_after_cleanup
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed merge.
