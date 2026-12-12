# Leady Sales CRM — kontrola przed wydaniem

12.12.2026 · punkt odniesienia 6f756903cd3a3665e5fe34a7606c6617e70a4732 · **Wydanie wstrzymane**. Zgoda Tomasza na wydanie i wybór OSK są odrębne od scalenia kodu. Nie zmieniono istniejącym szkołom dostępu.

## Metoda i zakres

Porównano [projekt](sales-crm-leads-design.md), [ekran](../specs/screens/sales-crm-leads.yml), [mapę implementacji](../specs/traceability/implementation/SalesCrm.yml), specs/api/paths/sales-crm-leads.yaml i specs/database/sales-crm-leads-extension.yml z routes/web.php, app/Modules/SalesCrm/{SalesLeadController,SalesLeadService,SalesReportService}.php, resources/js/modules/SalesCrm/SalesCrmWorkspace.vue, tests/Feature/SalesCrmLeadsApiCoreTest.php (PG), tests/Browser/specs/sales-crm.spec.js (E2E) i tests/Browser/sales-crm-fixture.php. Sprawdzono kontrakty, ścieżki kodu i asercje. Nie przeprowadzono próby wdrożeniowej, sesji z czytnikiem ani testu na danych szkoły. Wyszukiwarka repo nie zwróciła wyników nawet dla znanych symboli. Pozycja „brak dowodu” wymaga odnalezienia lub dodania testu, nie przesądza o braku funkcji w innych modułach.

Rejestr, wyszukiwanie, filtry, sortowanie, stronicowanie, edycja, przypisania, zadania, historia zmian etapów, konwersja i raport mają implementacje oraz scenariusze pozytywne. Wpis IMPLEMENTED w mapie dotyczy konkretnego wymagania. Nie zamyka automatycznie całej akceptacji. Dla każdej pozycji A wymagane są dowód, wynik na danym SHA i przegląd. Zależność od B nie oznacza zaliczenia A.

## A — kryteria akceptacji projektu i ekranu

| ID | Stan bazowy i dowód | Warunek zamknięcia |
|---|---|---|
| A01 | Częściowe. PG sprawdza obce rekordy i przypisania, usługa ogranicza zapytania do organizacji. | Porównać HTTP dla obcego i nieistniejącego ID na szczegółach, kandydatach, mutacjach, parze lead–zadanie i konwersji. Sprawdzić również dane słowników, listę, eksportowane agregaty i zmianę szkoły w sesji. |
| A02 | Częściowe. test_new_sales_permissions_are_default_deny sprawdza listę. Fixture po rejestracji nadaje uprawnienia testowemu właścicielowi przez FoundationSchema. To nie jest ścieżka operatora. | Udokumentować i sprawdzić od zera ręczne dopuszczenie jednej szkoły, pierwszego właściciela, delegację i odebranie pracownikowi, ponowne logowanie, audyt oraz brak zmian w drugiej szkole. Bez auto-grantów i bez stosowania fixture w OSK. B1. |
| A03 | Częściowe. requireOrganizationPermission, odrębny zakres kursantów i kontrola obu odczytów raportu. | Macierz per operacja dla braku grantu, braku zakresu, zawieszenia, cofnięcia w aktywnej sesji i powtórki komendy. Sprawdzić widok bez prawa zarządzania, zapis bez odczytu, słownik pracowników i ograniczony zakres kursantów. Bez rozszerzania zakresu. |
| A04 | Częściowe. PG sprawdza graf, powody i ponowne otwarcie. | Pokryć wszystkie niedozwolone krawędzie, powód niedozwolony lub brakujący, stan końcowy enrolled i brak zmian wersji, zdarzeń oraz outbox przy odmowie. |
| A05 | Częściowe. If-Match, wersje zadań i testy nieaktualnych wersji istnieją. | Sprawdzić dwie sesje, brak nagłówka, bezpieczne 409, zachowanie danych operatora i ponowne odczytanie bez nadpisania zmian. |
| A06 | Brak pełnego dowodu. Kontroler używa ResourceIdempotency, test bezpośrednio na usłudze nie sprawdza odtworzenia HTTP. | Dla create i convert powtórzyć ten sam klucz z tym samym oraz zmienionym ciałem. Sprawdzić utratę odpowiedzi, powtórkę po zmianie uprawnień, identyczny wynik i brak dodatkowych skutków. |
| A07 | Brak dowodu współbieżności. convert blokuje organizację i lead w transakcji. Kolejne wywołania nie dowodzą wyścigu. | Dwie niezależne sesje PG, wspólny start, ten sam lead, różne klucze. Jeden zapis, jeden student i powiązanie, jedna historia konwersji, kontrolowany konflikt dla drugiej sesji. |
| A08 | Częściowe. PG i E2E obejmują tworzenie, dopasowanie i jawne powiązanie kursanta. matchingStudents pobiera listę organizacji i filtruje w pamięci. | Sprawdzić rodzinny telefon, normalizację, osobę zarchiwizowaną, niewidocznego kandydata, zakres view/edit, zmianę danych po sprawdzeniu duplikatów, uprawnienia i minimalność odpowiedzi. Zmierzyć na dużej syntetycznej bazie. B4. |
| A09 | Dowód w tests/Feature/SalesCrmLeadsApiCoreTest.php, test_conversion_is_explicit_atomic_and_tenant_scoped. | Porównanie całych wierszy 18 tabel przed i po utworzeniu kursanta, powiązaniu, odmowach i ponowieniu obu operacji. Bez skutków dla zapisów, nauki, licencji, egzaminów, opłat, płatności i PKK. Odtwarzanie żądań HTTP pozostaje w A06. |
| A10 | Częściowe. createTask odrzuca lost, withdrawn i enrolled. Wycofanie nie wystarcza do wykazania blokady już otwartych kontaktów. | Sprawdzić skróty tel/mail, zmianę następnego kontaktu, stare zadania, zestawienia i wznowienie. Wymusić blokadę niedozwolonego kontaktu także po stronie serwera. Wykazać brak zgody po zapytaniu i konwersji. B2. |
| A11 | Częściowe. PG sprawdza zadania i wersje, Chromium terminy. | Potwierdzić przypisanie wyłącznie aktywnej osobie w tej szkole, odmowę dla pary z innym leadem, odwołanie członkostwa, powtórne zamknięcie i brak przenoszenia szkicu między leadami. |
| A12 | Częściowe. DB::transaction i auditOutbox są w serwisie. Historia pokazuje do 100 zdarzeń. | Wymusić awarię audytu i outbox osobno, sprawdzić rollback także studenta i klucza powtórki, niezmienność dowodów, redakcję danych w logach, widoczność utworzenia, edycji i starszej historii. |
| A13 | Częściowe. E2E na bazie przechodzi Nowy → Zakwalifikowany, sprawdza utratę, powrót i obie konwersje. | Osobny ciąg z rzeczywistym etapem Kontakt, zadaniem i otwarciem właściwego profilu po konwersji. Zachować ścieżkę bezpośrednią. Dodatkowo próba przez pracownika po docelowym nadaniu dostępu z A02. |
| A14 | Częściowe. Fixture ograniczony do lokalnego syntetycznego konta i PG. | Sprawdzić powtarzalne utworzenie i usunięcie izolowanego zestawu pokazowego, separację dwóch szkół, brak wysyłek i danych prawdziwych. Brak zgody na zasilenie demo. B5. |

## A — pozostałe warunki wydania

| ID | Luka i kryterium odbioru |
|---|---|
| A15 | Archiwizacja i retencja. archived_at i sales_leads.archive nie wystarczają. W trasach CRM brak komendy archiwizacji. Po B2 wdrożyć jawne uprawnienie, wersję, potwierdzenie, audyt, wyłączenie z wyników i raportów, test powiązania ze studentem, blokad prawnych i otwartych zadań. Oddzielić archiwizację od usuwania. Przetestować próbę bez zapisu, anonimizację lub usunięcie we wszystkich kopiach i projekcjach oraz ochronę dowodów. |
| A16 | Zgody. Projekt tabeli sales_lead_contact_consents przewiduje dowody. Brak kompletnego obiegu w przejrzanym UI i trasach. Potwierdzić cel, kanał, wersję treści, czas, źródło, aktora, wycofanie, odczyt historii i brak zgody domyślnej. Do decyzji B2 nie zbierać zgód marketingowych ani nie wysyłać wiadomości. |
| A17 | Czas. Specyfikacja wymaga strefy IANA organizacji, część wpisów opisuje czas lokalny przeglądarki. Date, datetime-local i toDateString w widoku nie gwarantują czasu szkoły. Uzgodnić źródło strefy z ustawieniami OSK, UTC w zapisie, daty listy, raportu, edycji i zadań. Testować różne strefy urządzenia i szkoły, oba przejścia DST, północ i godziny niejednoznaczne. |
| A18 | Stany. Są testy pierwszego błędu listy, nieudanego odświeżenia, słowników, szczegółów, zadań i duplikatów. Sprawdzić osobno ładowanie, pusto, błąd, ponowienie, brak uprawnień i utratę sesji w każdym widoku oraz raporcie. Rozróżnić zapis zakończony od błędu odświeżenia. Usunąć ryzyko przenoszenia pól zadania i decyzji o duplikacie między rekordami. |
| A19 | Dostępność i układ. Lokalizatory po rolach nie potwierdzają obsługi klawiaturą. Przejść cały proces przy 320, 768 i 1280 px, powiększeniu 200%, długich nazwach, samą klawiaturą i z czytnikiem. Sprawdzić fokus po błędzie, komunikaty, kontrast, kolejność i brak obcinania działań. |
| A20 | Spójność dokumentacji. Ekran wskazuje /sprzedaz/leady, testy otwierają /sprzedaz. Sprawdzić routing i odświeżenie linku. Rozliczyć pole note, różnice projektu i OpenAPI, historię, status PARTIALLY_IMPLEMENTED oraz zakres raportu. Udowodnić poprawność sum po archiwizacji i na granicach dat. B3–B4. |
| A21 | Instrukcje poniżej wymagają próby przez inną osobę. Dołączyć wyniki próby operatora, odtworzenia i wycofania na izolowanej kopii oraz SHA wydania. Nie utożsamiać zielonego CI z gotowością operacyjną. |

## B — decyzje Tomasza do zapisania wraz z datą i zakresem

1. **B1 dostęp** — kto zatwierdza pierwszą szkołę i właściciela, kto deleguje i cofa prawa, czy potrzebny jest odrębny przełącznik OSK, jakie role i zakresy dopuszczamy. Propozycja to jawne dopuszczenie konkretnej organizacji i imienne granty, bez zmian szablonów ról.
2. **B2 prywatność** — zatwierdzić z osobą odpowiedzialną za ochronę danych okresy i podstawy retencji, wstrzymanie usuwania, anonimizację, odwracalność archiwum, wpływ wycofania na zadania i wznowienie. Czy v1 ma w ogóle zbierać zgodę marketingową? Jeśli tak, potrzebne zatwierdzone treści i wersje per cel i kanał. Bez decyzji pozostaje brak zgody.
3. **B3 notatki** — projekt i ekran wymieniają note, formularz i kontrakt zapisu nie zapewniają pełnej obsługi. Zatwierdzić zakres, widoczność i retencję lub formalnie zmienić zakres. Nie wpisywać danych wrażliwych w tytuł zadania.
4. **B4 konwersja** — czy operator ma wyszukiwać również istniejących kursantów bez zgodnego kontaktu, czy potrzebne ostrzeżenia lead–lead i opcjonalny zapis na kurs osobną komendą? Nie scalać automatycznie.
5. **B5 demo** — czy poza syntetycznym zestawem testowym potrzebny osobny zestaw pokazowy, kto może go zainicjować i wyczyścić? Decyzja o wdrożeniu demo osobno.
6. **B6 formularz publiczny** — poza obecnym zakresem. Zdecydować o wersji, treści informacji, ochronie przed spamem, wyborze szkoły i deduplikacji.
7. **B7 import leadów** — zdecydować o formacie, źródłach, uprawnieniu, walidacji, podglądzie, obsłudze duplikatów i wycofaniu partii. Nie dziedziczyć zgód bez dowodu.
8. **B8 przypomnienia** — zdecydować czy mają być wyłącznie wewnętrzne, dla kogo, kiedy i jak zapobiegać powtórkom po zamknięciu lub wycofaniu.
9. **B9 e-mail i SMS** — osobno dla obu kanałów ustalić czy wchodzą do wydania, rozdzielić kontakt operacyjny i marketing, zatwierdzić nadawcę, podstawę, koszty, rezygnację i ewentualnego dostawcę. Nie uruchomiono integracji. Pozostałe wyłączenia projektu, m.in. AI, nagrania, kampanie i PKK/PWPW, pozostają poza zakresem.

## Instrukcja biura do próby odbiorowej

1. Sprawdź szkołę i dostęp do Sprzedaży pod /sprzedaz. Przy odmowie poproś o weryfikację konkretnej roli. Nie używaj konta innej osoby. Przy nieaktualnej liście ponów odświeżenie.
2. Wyszukaj telefon lub e-mail. Dodaj zapytanie z imieniem, nazwiskiem i jednym kanałem kontaktu. Sprawdź kategorię, oddział, źródło i termin. Nie zapisuj PESEL, PKK ani danych zdrowotnych. Kontakt nie jest zgodą na marketing.
3. Przypisz opiekuna. Po rozmowie wybierz Kontakt i Zmień etap. Wpisz krótkie zadanie, termin i wykonawcę. Sprawdź lokalny czas szkoły. Po wykonaniu wybierz Zakończ. Jeśli brakuje zadania, wyczyść filtry i sprawdź stan pobierania.
4. Przy odmowie kontaktu wstrzymaj kontakt i wybierz Wycofany z właściwym powodem. Sprawdź stare terminy, nie kontaktuj się na ich podstawie. Przy utracie wybierz Utracony i przyczynę. Wznawiaj wyłącznie po potwierdzeniu podstawy.
5. Po kwalifikacji sprawdź duplikaty. Ustal tożsamość bez opierania się wyłącznie na wspólnym numerze. Wybierz właściwego kursanta lub świadomie utwórz nowego. Otwórz profil i porównaj dane. Kurs, licencja i płatność wymagają osobnych czynności.
6. Przy konflikcie lub braku potwierdzenia zapisu odczytaj ponownie szczegóły, historię i profil, zanim ponowisz operację. Przy rozbieżności zgłoś identyfikator żądania, godzinę i etap bez danych kontaktowych.

## Procedura wydania i odwrotu — tylko plan, wykonanie zablokowane

- Odpowiedzialny za wydanie zapisuje zgodę Tomasza, zakres OSK, SHA, artefakt, stan grantów i bazową liczbę rekordów. Wymagane zamknięcie A, rozstrzygnięcie B, pełne CI i sprawdzona kopia z próbą odtworzenia. Nie używać sales-crm-fixture.php do nadawania dostępu.
- Na izolowanej kopii sprawdzić zgodność poprzedniej wersji i dziennik migracji z Stage5SalesCrmLeadsMigrationPlan. Jeżeli schemat już zwalidowano, nie powtarzać DDL. W przeciwnym razie osobna autoryzacja DBA, dokładne identyfikatory planu i wykonania, migration:stage5:sales-crm:controlled kolejno preflight, expand, validate. Po każdej fazie sprawdzić wynik i dziennik. Przy różnicy identyfikatorów lub przerwanym węźle przerwać, bez wymuszania wznowienia.
- Po osobnej zgodzie na publikację sprawdzić wersję aplikacji, najpierw odmowę dla nieuprawnionej szkoły, następnie ręczny dostęp według A02. A02 jest blokadą. W próbie syntetycznej wykonać kroki biura, porównać liczbę kursantów, historię i outbox. Monitorować błędy HTTP, opóźnienia, konflikty i zaległe zdarzenia bez logowania danych osób.
- Przy ujawnieniu obcych danych, duplikacji, braku audytu albo błędzie migracji zatrzymać udostępnianie i zapisy CRM, powiadomić odpowiedzialnego za incydent. Cofnąć wyłącznie nowe dostępy zatwierdzonym mechanizmem i sprawdzić odmowę również w aktywnej sesji. Zachować ślady i dziennik. Przywrócić poprzedni zgodny artefakt, pozostawiając addytywny schemat. Nie kasować powiązanych kursantów, zdarzeń ani tabel. Odtworzenie bazy wymaga osobnej decyzji DBA i uzgodnienia późniejszych zapisów. Zweryfikować pozostałe moduły, integralność powiązań i brak ponownej wysyłki zdarzeń. Ponowne otwarcie wymaga nowej zgody.
