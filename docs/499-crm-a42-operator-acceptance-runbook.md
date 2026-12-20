# Runbook A42 — odbiór operatora, niezawodność i odzyskiwanie CRM OSK

**Zakres: wyłącznie repozytoryjny pakiet odbiorowy i środowiska testowe. CRM pozostaje NIE WYDAWAĆ. A21 pozostaje BLOCKED_EXTERNAL_EVIDENCE.** Dokument nie upoważnia do wdrożenia produkcyjnego, uruchomienia demo, aktywacji CRM ani zmiany dostępu jakiejkolwiek OSK.

## 1. Cel, role i zasady dowodowe

Runbook prowadzi niezależnego operatora i obserwatora przez cały przebieg pracy biura: lead, kursant, kurs, kalendarz, szkolenie, egzaminy, dokumenty i finanse. Rozdziela trzy rodzaje dowodów:

1. **Automatyczne** — testy PostgreSQL, Chromium, kontraktów, jakości i restore harness na dokładnym SHA.
2. **Operacyjne** — wykonanie kroków przez operatora, który nie implementował badanego zakresu, obserwowane i zapisane przez drugą osobę.
3. **Właścicielskie/zewnętrzne** — zgoda Tomasza, wybór OSK, infrastruktura docelowa, rzeczywiste backup/PITR, dyżur i pozostałe klasy A21.

Zielone CI nie zastępuje punktów 2–3. Brak podpisu lub dowodu oznacza wynik PENDING, a nie PASS.

Role w próbie:
- operator biura: wykonuje scenariusze bez bezpośredniej edycji bazy;
- obserwator: zapisuje wynik, czas, identyfikatory syntetyczne i odchylenia;
- administrator/DBA: przygotowuje izolowane środowisko i zatwierdza odtworzenie;
- właściciel: zatwierdza wyłącznie zakres i decyzje, które należą do niego.

## 2. Bramka wejściowa

Przed próbą zapisz:
- repozytorium, branch, PR, pełny SHA oraz bazowy SHA;
- Implementation CI i API Contract Gate wraz z URL, wynikiem i SHA każdego runu;
- potwierdzenie, że oba wymagane workflow zakończyły się SUCCESS na identycznym finalnym SHA;
- wersję artefaktu i jego SHA-256, jeżeli artefakt został wygenerowany;
- identyfikator środowiska testowego, wersje PHP/PostgreSQL/Chromium i strefę IANA OSK;
- identyfikatory syntetycznych OSK A i B, kont testowych i przyznanych grantów;
- potwierdzenie, że środowisko nie ma aktywnych połączeń z PKK/PWPW, dostawcami płatności ani dostawcami wiadomości.

Warunki bezwzględne:
- wyłącznie dane syntetyczne; zakaz użycia prawdziwych osób, PESEL, PKK, danych zdrowotnych, kontaktów i dokumentów;
- brak produkcji i demo; brak płatności, zakupów dostawców i kosztów zewnętrznych;
- brak SMS, e-mail, push, kampanii i automatycznych follow-up;
- nie uruchamiaj testowego fixture, seederów ani grantów w organizacji innej niż izolowany tenant testowy;
- nie zmieniaj ustawień ani uprawnień istniejących szkół.

Jeżeli choć jeden warunek nie jest spełniony, nie rozpoczynaj próby.

## 3. Przygotowanie dwóch OSK

A41 jest dowodem automatycznym: builder i `CrmAcceptanceDatasetTest` działają wyłącznie w transakcji testowej z rollbackiem. **Nie tworzą trwałego środowiska do logowania operatora** i nie wolno używać ich jako seedera, endpointu ani narzędzia wdrożeniowego.

Niezależna próba człowieka wymaga osobnego, odizolowanego środowiska akceptacyjnego z danymi syntetycznymi. Administrator przygotowuje je ręcznie przez dozwolone ścieżki aplikacji i jawne nadanie minimalnych grantów syntetycznym członkom; operator nie wykonuje SQL ani nie korzysta z fixture. Jeśli takiego środowiska i zatwierdzonej ścieżki nadania praw nie ma, oznacz próbę jako PENDING — nie obchodź braku przez użycie buildera A41.

Oczekiwany pakiet dla każdej OSK:
- właściciel oraz syntetyczne członkostwa biura, instruktora i księgowości;
- kursant aktywny i kursant z kursem anulowanym;
- aktywny kurs z kategorią, profilem wymagań i ewidencją godzin;
- należność z częściową wpłatą i otwartym saldem;
- próba egzaminu wewnętrznego z rezerwacją jednostki;
- zatwierdzona karta szkolenia i gotowy asset.

Przed testem operatora potwierdź odrębne identyfikatory organizacji, członkostw i zasobów. Sprawdź, że granty przypisane fixture należą wyłącznie do syntetycznych członków. Nie kopiuj danych pomiędzy tenantami.

## 4. Scenariusz operatora — od zapytania do kursanta

1. Zaloguj się jako syntetyczny pracownik biura OSK A.
2. Otwórz rejestr sprzedaży i utwórz lead z minimalnym dozwolonym zakresem kontaktowym.
3. Odczytaj listę, szczegóły, źródło, kategorię, kanał, oddział i historię. Potwierdź, że nie ma swobodnych notatek ani danych zakazanych przez aktualną decyzję.
4. Sprawdź tenant-local kandydatów duplikatów. Nie łącz rekordów automatycznie; wybór istniejącego kursanta wymaga jawnego potwierdzenia.
5. Przypisz opiekuna i ręczne zadanie. Zmień etap wyłącznie przez dozwoloną komendę z aktualną wersją.
6. Sprawdź odmowę przy braku grantu, cofniętym grancie, nieaktywnym członkostwie i nieaktualnej wersji.
7. Wykonaj jawną konwersję lead → kursant. Potwierdź, że kurs, licencja, egzamin, należność, płatność i zgoda marketingowa nie powstają automatycznie.
8. Otwórz profil kursanta i sprawdź zachowanie osi sprawy, historii kontaktów, kursów i widoczności zależnej od uprawnień.

Warianty: nowy kursant, jawne dołączenie istniejącego kursanta, ponowienie identycznej komendy oraz odmowa po cofnięciu uprawnienia. Po konflikcie odśwież rekord przed nową komendą; nie ponawiaj ślepo z nowym kluczem.

## 5. Scenariusz operatora — kurs, kalendarz i szkolenie

1. Dodaj kurs z jawnym wyborem kategorii, oddziału i instruktora prowadzącego. Jeżeli kursant ma więcej niż jeden aktywny kurs, sprawdź, że każda czynność wskazuje właściwy enrollment.
2. Odczytaj wymagania teorii i praktyki, ich rewizję, wyjątki i źródło. Nie traktuj braku profilu jako zaliczenia ani nie nadpisuj formalnych godzin ręcznie.
3. Otwórz kalendarz i potwierdź, że data, godzina i granice zakresu pochodzą ze strefy IANA OSK, a nie strefy urządzenia.
4. Przejdź do tygodniowej dyspozytorni. Sprawdź te same jazdy w perspektywie instruktorów i pojazdów, kolejkę brakujących przydziałów, filtry oraz obciążenie. Na telefonie przełącz perspektywę bez utraty filtrów i bez żądania zapisu.
5. Otwórz edytor jazdy, zmień zasób lub termin i sprawdź podgląd konfliktów. Samo otwarcie, przeciągnięcie ani podgląd nie mogą zapisać zmiany. Zapis wymaga jawnego potwierdzenia i aktualnego If-Match.
6. Sprawdź konflikt kursanta, instruktora, pojazdu i lokalizacji, nieaktualną wersję oraz tenant B. Każda odmowa ma pozostawić stan, claims, audyt i historię bez częściowego zapisu.
7. Dla kolejnej jazdy użyj kontekstu kursanta i generatora propozycji. Wybierz właściwy kurs oraz parę zasobów; preview jest read-only, a zapis następuje dopiero po osobnym potwierdzeniu formularza.
8. Dla odwołanej przyszłej jazdy sprawdź kolejkę oczekujących. Oferta dla zwolnionego terminu musi respektować FIFO, kategorię, preferencje, aktywny kurs, ważność oferty i ponowną kontrolę kolizji. Akceptacja jest jawna; odrzucenie i wygaśnięcie nie tworzą jazdy.
9. Zakończ jazdę z jawnym potwierdzeniem obecności. Porównaj kredyt minut z kanonicznym ledgerem. Nieobecność nie może naliczyć godzin.
10. Sprawdź, że dashboard, raport postępów, historia kursanta i kalendarz pokazują zgodne dane po odświeżeniu.

Dla A17 wykonaj dodatkowo próbę z urządzeniem w innej strefie IANA niż OSK oraz przypadki DST 23/25 godzin i powtórzonej/nieistniejącej godziny. Nie zamykaj A17 na podstawie pojedynczego scenariusza.

## 6. Scenariusz operatora — egzaminy, dokumenty i finanse

### Egzaminy wewnętrzne T/P
- Sprawdź wymagane części z aktualnego profilu kursu.
- Przejdź próbę nieudaną, poprawkę i zaliczenie; porównaj historię prób i trwały wynik konkretnej próby.
- Sprawdź, że jednostka inventory jest zużywana przy starcie, nie przy samym utworzeniu ani ponownie przy zakończeniu.
- Potwierdź, że niespójny lub unieważniony wynik nie jest traktowany jako zaliczenie i że kursu nie da się zakończyć bez wymaganych części.

### Dokumenty formalne
- Otwórz podgląd, potwierdź świeżość danych i dokładną rewizję szablonu.
- Zatwierdź dokument tylko przy aktualnym zestawie dowodów; pobierz PDF i porównaj typ, datę, wersję oraz powiązanie z kursem.
- Sprawdź skan, odczyt, ponowienie po błędzie pliku i zachowanie historycznej rewizji.
- Cofnięcie uprawnienia przed zatwierdzeniem lub wydaniem ma zatrzymać operację. Nie usuwaj historii ani nie zastępuj niezmiennej rewizji.

### Finanse kursanta
- Utwórz należność przypisaną do właściwego kursu, zarejestruj wpłatę częściową i sprawdź saldo.
- Ponów identyczną wpłatę z tym samym kluczem idempotencji; saldo i liczba wpisów nie mogą wzrosnąć drugi raz.
- Sprawdź korektę przez reversal, anulowanie należności zgodnie z regułami i raport na granicach dat OSK.
- Odróżnij gotówkę otrzymaną od należności, wydatków OSK i zakupów platformowych. Nie nazywaj przepływu pieniężnego zyskiem księgowym.

## 7. Uprawnienia i izolacja — obowiązkowe negatywne próby

Dla każdej domeny wykonaj próbę:
- brak grantu (default-deny);
- grant jawny dla właściwego syntetycznego członka;
- cofnięcie grantu podczas aktywnej sesji;
- nieaktywne członkostwo lub przełączenie organizacji;
- zasób tenant A odczytywany przez tenant B;
- zasób nieistniejący o tym samym kształcie identyfikatora.

Oczekuj odpowiedzi zgodnej z istniejącą polityką 401/403/404/409. Nie zmieniaj kodu ani testów, aby uzyskać oczekiwany status. Nie przyznawaj praw przez domyślne role i nie zakładaj, że rola właściciela automatycznie otrzymuje nowe uprawnienie. Każdy jawny grant i revoke musi być audytowany.

## 8. Błędy, retry i procedura zatrzymania

Natychmiast zatrzymaj scenariusz i zapisy, jeżeli:
- tenant A widzi rekord lub agregat tenant B;
- występuje podwójna wpłata, kredyt godzin, próba, rezerwacja lub zdarzenie;
- audit/outbox nie zgadza się z komendą domenową;
- dokument wskazuje inną osobę, kurs, rewizję lub asset;
- nieaktualna wersja nadpisuje nowszy zapis;
- cofnięty grant nadal pozwala wykonać operację;
- klient używa czasu urządzenia jako źródła prawdy dla kalendarza OSK;
- pojawia się nieoczekiwane żądanie do PKK/PWPW, wiadomości, płatności lub zewnętrznego dostawcy.

Zapisz SHA, run CI, nazwę testu, czas z offsetem, correlation/request ID, tenant syntetyczny i zanonimizowany opis. Nie kopiuj kontaktów, PESEL, PKK, treści dokumentu, sekretów ani tokenów. Nie naprawiaj wyniku ręcznym SQL, usuwaniem audytu, czyszczeniem outbox ani kasowaniem pliku. Eskaluj do właściciela i administratora; wznowienie wymaga odrębnej decyzji.

## 9. Odtworzenie, rollback i bezpieczny powrót

To jest procedura przygotowania próby na izolowanej kopii, nie zgoda na wykonanie rollbacku produkcyjnego.

### Przed odtworzeniem
- DBA potwierdza backup ID, punkt odtworzenia, kompletność bazy i object storage, integralność manifestu oraz zgodność wersji.
- Kierownik próby zapisuje artefakt aplikacji, pełny SHA, digest, konfigurację bez sekretów i poprzedni zatwierdzony artefakt.
- Zablokuj dostęp użytkowników testowych do kopii na czas odtwarzania; nie łącz jej z usługami zewnętrznymi.

### Po odtworzeniu
- Porównaj liczbę i relacje organizacji, członkostw, kursantów, kursów, zajęć, ledgerów godzin, należności, wpłat, prób, rezerwacji, dokumentów, assetów, audytu i outbox.
- Zweryfikuj skróty i powiązania plików oraz niezmienność historycznych dokumentów.
- Ponów tylko jawnie idempotentne odczyty i komendy z tym samym kluczem; nie generuj nowego klucza, aby ominąć 409.
- Zapisz czas odtworzenia, odchylenia i wynik niezależnego porównania.

### Kod i schemat
- Przy błędzie aplikacji zatrzymaj dotknięte zapisy i użyj poprzedniego, zgodnego artefaktu wyłącznie po decyzji właściciela wydania.
- Nie wykonuj automatycznego downgrade'u DDL i nie usuwaj danych, ledgerów, audytu, outbox ani historycznych dokumentów.
- Jeżeli schemat jest nowszy niż poprzedni artefakt, wymagane jest zatwierdzone rozwiązanie kompatybilności/forward-fix lub odtworzenie izolowanej kopii; sam rollback kodu nie cofa schematu.
- Wznowienie wymaga ponownego uzgodnienia liczników, relacji, sald, godzin, prób, dokumentów i audytu oraz jawnego zatwierdzenia.

## 10. Macierz dowodów repozytoryjnych

| Ścieżka | Automatyczny dowód do sprawdzenia |
|---|---|
| A41, dwa OSK i ponowne utworzenie | `docs/498-crm-a41-synthetic-acceptance-dataset.md`; `Tests\\Feature\\CrmAcceptanceDatasetTest` |
| Lead, konwersja, duplikaty, zadania | `SalesCrmLeadsApiCoreTest.php`; `tests/Browser/specs/sales-crm.spec.js` |
| Kurs, wymagania, postęp, egzaminy | `InternalExamCoreTest.php`; `organization-student-course.spec.js` |
| Kalendarz, claims, konflikt i waitlista | `CalendarDrivingLessonCoreTest.php`; `CalendarInternalWaitlistTest.php`; `resources-calendar.spec.js` |
| Dokumenty i odzyskanie plików | `FormalTrainingDocumentRuntimeTest.php`; `formal-documents.spec.js` |
| Należności, wpłaty i raport | `StudentFinanceCoreTest.php`; `OrganizationFinancialReportTest.php` |
| Uprawnienia i izolacja | testy tenant-scoped domen oraz `tenant-permissions.spec.js` |
| Restore harness | `RestoreDrillHarnessContractTest.php` i odpowiedni run CI; nie zastępuje rzeczywistego PITR |

Nazwy testów są mapą do weryfikacji, nie deklaracją ich uruchomienia w konkretnej próbie. W karcie odbioru zapisz dokładny run i SHA.

## 11. Karta odbioru A42 — wypełnia niezależny operator

- Data, godzina i strefa:
- Operator (nie autor implementacji):
- Obserwator:
- Administrator/DBA:
- Repozytorium / PR / branch / pełny SHA:
- Implementation CI / run / SHA / wynik:
- API Contract Gate / run / SHA / wynik:
- Artefakt / SHA-256:
- OSK A / OSK B — syntetyczne identyfikatory:
- Scenariusze wykonane / PASS / FAIL / PENDING:
- Negatywne próby uprawnień i tenant isolation:
- Backup ID / punkt odtworzenia / zakres object storage:
- Czas odtworzenia / wynik porównania:
- Niezgodności, incydenty i korekty:
- Poprzedni artefakt / plan odwrotu / wynik kontroli:
- Podpis operatora:
- Podpis obserwatora:
- Zatwierdzenie właściciela:
- Decyzja i zakres kolejnego kroku:

Nie wypełniaj podpisów w imieniu innych osób. Brak niezależnego wykonania oznacza A42 PENDING i A21 BLOCKED_EXTERNAL_EVIDENCE.

## 12. Granice wydania

A42 dokumentuje repozytoryjną procedurę operatora i odzyskiwania. Nie potwierdza jej wykonania przez człowieka, nie zamyka A21 i nie jest dowodem produkcyjnego backup/PITR, monitoringu, dyżuru ani docelowego smoke testu.

CRM pozostaje **NIE WYDAWAĆ**. Nie wdrażaj na produkcję ani demo, nie aktywuj funkcji dla OSK, nie nadawaj automatycznych grantów, nie wysyłaj SMS/e-mail/push, nie uruchamiaj płatnych dostawców ani płatności i nie zmieniaj integracji PKK/PWPW.