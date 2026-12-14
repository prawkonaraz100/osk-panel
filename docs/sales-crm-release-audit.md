# Leady Sales CRM — kontrola przed wydaniem

14.12.2026 · punkt odniesienia `5de251684f03921953259f04aa6da1b7e51023e7` (#364 scalony) · **Wydanie wstrzymane**. Zgoda Tomasza na wydanie i wybór OSK są odrębne od scalenia kodu. Nie zmieniono istniejącym szkołom dostępu.

## Metoda i zakres

Porównano [projekt](sales-crm-leads-design.md), [ekran](../specs/screens/sales-crm-leads.yml), [mapę implementacji](../specs/traceability/implementation/SalesCrm.yml), specs/api/paths/sales-crm-leads.yaml i specs/database/sales-crm-leads-extension.yml z routes/web.php, app/Modules/SalesCrm/{SalesLeadController,SalesLeadService,SalesReportService}.php, resources/js/modules/SalesCrm/SalesCrmWorkspace.vue, tests/Feature/SalesCrmLeadsApiCoreTest.php (PG), tests/Browser/specs/sales-crm.spec.js (E2E) i tests/Browser/sales-crm-fixture.php. Sprawdzono kontrakty, ścieżki kodu i asercje. Nie przeprowadzono próby wdrożeniowej, sesji z czytnikiem ani testu na danych szkoły. Wyszukiwarka repo nie zwróciła wyników nawet dla znanych symboli. Pozycja „brak dowodu” wymaga odnalezienia lub dodania testu, nie przesądza o braku funkcji w innych modułach.

Rejestr, wyszukiwanie, filtry, sortowanie, stronicowanie, edycja, przypisania, zadania, historia zmian etapów, konwersja i raport mają implementacje oraz scenariusze pozytywne. Wpis IMPLEMENTED w mapie dotyczy konkretnego wymagania. Nie zamyka automatycznie całej akceptacji. Dla każdej pozycji A wymagane są dowód, wynik na danym SHA i przegląd. Zależność od B nie oznacza zaliczenia A.

## A — kryteria akceptacji projektu i ekranu

| ID | Stan bazowy i dowód | Warunek zamknięcia |
|---|---|---|
| A01 | SalesCrmLeadsApiCoreTest.test_sales_http_isolates_schools_even_after_session_membership_changes | Dwie szkoły, wspólny operator, 15 par żądań dla obcego i nieistniejącego ID. Porównanie odpowiedzi bez request_id i kontrola braku zapisu. Lista, szczegóły, kandydaci, zadania, oddziały, pracownicy i agregaty po zmianie szkoły A → B → A. Test zmienia aktywne członkostwo bezpośrednio w syntetycznej sesji, nie testuje interfejsu przełączania szkoły. |
| A02 | Częściowe. test_new_sales_permissions_are_default_deny sprawdza listę. Fixture po rejestracji nadaje uprawnienia testowemu właścicielowi przez FoundationSchema. To nie jest ścieżka operatora. | Udokumentować i sprawdzić od zera ręczne dopuszczenie jednej szkoły, pierwszego właściciela, delegację i odebranie pracownikowi, ponowne logowanie, audyt oraz brak zmian w drugiej szkole. Bez auto-grantów i bez stosowania fixture w OSK. B1. |
| A03 | SalesCrmLeadsApiCoreTest.test_sales_http_operations_and_replays_require_current_grants_scopes_and_active_membership, A06 i A08 | HTTP dla wszystkich tras sprzedaży, utrata zakresu, cofnięcie, zawieszenie, słownik i powtórki. Odpowiedź z leadem wymaga odczytu leadów, z zadaniem odczytu zadań. Klucze przypisań, przejść i zadań wiążą ID leada. Powtórzenie starego klucza sprzed tej zmiany może dać 409. Przed kolejną operacją odświeżyć rekord. |
| A04 | SalesCrmLeadsApiCoreTest.test_complete_lead_transition_matrix_preserves_evidence_on_every_rejection | 49 par stanów. Dla każdej z 17 dozwolonych zmian sprawdzane są wszystkie kody, brak powodu i kod nieznany. Dla pozostałych 32 par powód właściwy dla celu. Po odmowie porównanie pełnych rekordów leadów, kursantów, historii, audytu, zdarzeń i outbox. Stan enrolled uzyskany tylko przez konwersję. |
| A05 | tests/Browser/specs/sales-crm.spec.js – two sessions reconcile conflicting lead edits | Dwie sesje tego samego operatora. Brak If-Match i stara wersja zwracają 409. Porównanie szkicu z bieżącym rekordem, wybór wartości przy konflikcie, jawny PATCH tylko zmienionych pól i kontrola zapisu po ponownym odczycie. |
| A06 | SalesCrmLeadsApiCoreTest.test_http_create_and_convert_retries_require_current_permissions_and_do_not_repeat_writes | HTTP create z przypisaniem i convert w trybie create_student. Powtórzenie oryginalnego żądania po symulowanej utracie odpowiedzi, równoważny JSON i ETag, konflikt 409 po zmianie treści, 403 po cofnięciu każdego wymaganego grantu, stałe liczby rekordów i zdarzeń. Wyścig równoległych sesji pozostaje w A07. |
| A07 | SalesCrmLeadsApiCoreTest.test_two_staff_converting_the_same_lead_concurrently_create_one_student i tests/Support/sales-conversion-worker.php | Dwa procesy, dwaj pracownicy jednej szkoły, różne klucze i wspólna wersja v1. Obie sesje muszą czekać na blokadę w PostgreSQL przed jej zwolnieniem. Oczekiwane 200 i 409, jeden kursant, jedno powiązanie, jedna zmiana etapu, audyt, zdarzenie i outbox. |
| A08 | SalesCrmLeadsApiCoreTest.test_duplicate_lookup_scopes_contacts_and_rechecks_candidates_before_linking | Dopasowanie SQL po cyfrach telefonu lub znormalizowanym e-mailu, jedna kwerenda kursantów dla 10 002 lokalnych profili, czas w logu A08. Rodzina, archiwum, obca szkoła, ograniczony odczyt, brak edycji i ponowna kontrola kontaktu pod blokadą. Wyszukiwanie bez zgodnego kontaktu pozostaje decyzją B4. |
| A09 | Dowód w tests/Feature/SalesCrmLeadsApiCoreTest.php, test_conversion_is_explicit_atomic_and_tenant_scoped. | Porównanie całych wierszy 18 tabel przed i po utworzeniu kursanta, powiązaniu, odmowach i ponowieniu obu operacji. Bez skutków dla zapisów, nauki, licencji, egzaminów, opłat, płatności i PKK. Odtwarzanie żądań HTTP pozostaje w A06. |
| A10 | PR #364 scalony (`5de251684f03921953259f04aa6da1b7e51023e7`): przejście do `lost` lub `withdrawn` czyści zaplanowany kontakt i anuluje wszystkie otwarte zadania atomowo; reopen nie reaktywuje starych terminów. | Implementation CI `49374153177` i API Contract Gate `49374153095` SUCCESS na `03c6a0b4ef0027dcb4cec0e1a35b8e23c6f0b9d3`; PostgreSQL i Chromium potwierdzają anulowanie, rollback i jawne ponowne planowanie. |
| A11 | PR #364 scalony (`5de251684f03921953259f04aa6da1b7e51023e7`): przypisanie leada i zadania odrzuca nieaktywne/c​​ofnięte członkostwo bez częściowego zapisu. | Implementation CI `49374153177` i API Contract Gate `49374153095` SUCCESS na `03c6a0b4ef0027dcb4cec0e1a35b8e23c6f0b9d3`; PostgreSQL potwierdza brak zmiany wersji, zadania i audit/outbox. |
| A12 | **ZAMKNIĘTE KODOWO**: PR #361/#362 dowodzą rollbacku audytu/outbox dla przejść, zadań, archiwizacji i konwersji (w tym studenta i klucza idempotencji); PR #363 dodaje append-only historię utworzenia/edycji, redakcję kontaktów z audit/outbox oraz stronicowanie starszych zdarzeń w API/UI. | Implementation CI `49358109885` i API Contract Gate `49358109889` SUCCESS na finalnym SHA `d10ea99e1592a2b6b3c24d92f653cbd785790f84`; merge commit `90bd038a3e14fa160e89a1297d7aad9fbdc76594`. |
| A13 | E2E obejmuje Kontakt, zadanie, kwalifikację, konwersję, profil, kurs, finanse, szkolenie i jawny handoff do generatora grafiku z wybranym kursantem/kursem; PR #357 scalony (`7f1c2868`). Nawigacja nie zapisuje jazd. | Nadal wymagana próba na syntetycznej szkole i odrębnym pracowniku z dostępem nadanym według A02. |
| A14 | Częściowe. Fixture ograniczony do lokalnego syntetycznego konta i PG. | Sprawdzić powtarzalne utworzenie i usunięcie izolowanego zestawu pokazowego, separację dwóch szkół, brak wysyłek i danych prawdziwych. Brak zgody na zasilenie demo. B5. |

## A — pozostałe warunki wydania

| ID | Luka i kryterium odbioru |
|---|---|
| A15 | Zaimplementowane i scalone w PR #356 (`a7346f15`). Wymagane jeszcze: niezależny odbiór konfiguracji OSK i operacyjnej procedury retencji. |
| A16 | Zaimplementowane i scalone w PR #356 (`a7346f15`): zgody osobne dla celu/kanału, jawne, wersjonowane i append-only; wycofanie dopisuje zdarzenie. Brak zgody domyślnej, wysyłki i dostawców. Odbiór operacyjny pozostaje otwarty. |
| A17 | CRM: formularze i etykiety korzystają z `organizations.timezone`, kolejka i raport używają zegara OSK, a istniejący Chromium test działa z przeglądarką `America/Los_Angeles` i OSK `Europe/Warsaw`. Test PostgreSQL sprawdza kolejkę, filtr zaległych leadów i raport w dniach 23- i 25-godzinnych; po dwóch czerwonych runach zegar został ujednolicony: jeden UTC instant jest źródłem dla lokalnego czasu OSK i porównań SQL. | A17 pozostaje otwarte dla pełnego audytu wszystkich widoków kalendarza, eksportu ICS i spójności pozostałych modułów; nie zamykać całego wymagania samym zakresem CRM. |
| A18 | Implementacja stanów odczytu, retry bez powtarzania zapisu oraz izolacja odpowiedzi między rekordami scalone w PR #359 (`c778d63c7eb3d2b1716c33364713725aaad88b09`). Implementation CI `49328119451`, API Contract Gate `49328119929` SUCCESS na tym samym SHA `6a8a0044835985d8c70ea1c9f8504756b5df0bae`; Chromium 90/90. | Zachować regresje i dokończyć odbiór pełnych widoków; A18 nie zmienia statusu NIE WYDAWAĆ ani nie zastępuje testu operacyjnego. |
| A19 | PR #360 scalony (`0dcedaef999dced4c83082e23bbd67081163ac9e`): widoczny focus ring, klawiaturowa droga odzyskiwania po błędzie, długie wartości i reflow 320/640/768/1280 CSS px; Implementation CI `49339754451` i API Contract Gate `49339754513` SUCCESS na SHA `797af8397bd87f813d93efbc7b99c09fd076a69b`. | Nadal wymagany pełny przegląd czytnika ekranu, kontrastu i ręcznej obsługi wszystkich ścieżek; testy Playwright nie są certyfikacją dostępności. |
| A20 | PR #360 scalony (`0dcedaef999dced4c83082e23bbd67081163ac9e`): ekran i route `/sprzedaz` uzgodnione, `note` jawnie odroczone do decyzji B3, wejście bezpośrednie/reload oraz PostgreSQL test raportu po archiwizacji i na granicy DST. CI SUCCESS na SHA `797af8397bd87f813d93efbc7b99c09fd076a69b`. | Wciąż wymagany przegląd wszystkich rozbieżności projektu/OpenAPI, historii i raportów; B3/B4 pozostają decyzjami właścicielskimi, nie są rozstrzygane przez kod. |
| A21 | PR #360 scalony: runbook i formularz dowodów niezależnego operatora/obserwatora, izolowane dane syntetyczne, odtworzenie i scenariusz odwrotu. | `BLOCKED_EXTERNAL_EVIDENCE`: niezależna próba człowieka i restore drill nadal niewykonane. Wymagany podpisany wynik, zakres, uprawnienia, SHA i decyzja właściciela. |

| A22 | PR #361 scalony (`b7e08961fbe218eac9065b4b5380e117ea04e24b`): PostgreSQL test wymusza oddzielne awarie `audit_logs` i `outbox_messages` podczas przejścia etapu, utworzenia zadania i archiwizacji; rollback obejmuje lead, zadania, lifecycle, audit, domain events i outbox. | Dowód kodowy zakończony; wraz z PR #362 i #363 zamyka kodowe kryteria A12. |


| A23 | PR #363 scalony (`90bd038a3e14fa160e89a1297d7aad9fbdc76594`): pełna historia aktywności leada, append-only, stronicowanie do 100 wpisów, pobieranie starszych zdarzeń i redakcja kontaktów z audit/outbox. | Implementation CI `49358109885` + API Contract Gate `49358109889` SUCCESS na `d10ea99e1592a2b6b3c24d92f653cbd785790f84`. |

## B — bezkosztowe decyzje domyślne i wyjątki kosztowe

B1–B9 mają bezpieczne ustawienia domyślne zapisane poniżej; nie blokują kodowych pakietów. Jedynie przyszłe płatności, płatne plany lub płatni dostawcy wymagają osobnej decyzji kosztowej. Do tego czasu funkcje zależne od nich pozostają wyłączone.

1. **B1 dostęp** — kto zatwierdza pierwszą szkołę i właściciela, kto deleguje i cofa prawa, czy potrzebny jest odrębny przełącznik OSK, jakie role i zakresy dopuszczamy. Propozycja to jawne dopuszczenie konkretnej organizacji i imienne granty, bez zmian szablonów ról.
2. **B2 prywatność — decyzja nadzorcy 14.12.2026** — realizować A15/A16: retencja konfigurowana per OSK bez domyślnego okresu; jawna archiwizacja i podgląd; anonimizacja audytowana po upływie ustawionego okresu, z blokadą holdów i otwartych zadań; bez kasowania dokumentów formalnych, kursantów, audytu, outbox i dowodów. Zgody marketingowe jawne, cel/kanał/wersja, default-deny i append-only. Ten pakiet nie wysyła SMS/e-mail/push.
3. **B3 notatki** — projekt i ekran wymieniają note, formularz i kontrakt zapisu nie zapewniają pełnej obsługi. Zatwierdzić zakres, widoczność i retencję lub formalnie zmienić zakres. Nie wpisywać danych wrażliwych w tytuł zadania.
4. **B4 konwersja** — czy operator ma wyszukiwać również istniejących kursantów bez zgodnego kontaktu, czy potrzebne ostrzeżenia lead–lead i opcjonalny zapis na kurs osobną komendą? Nie scalać automatycznie.
5. **B5 demo** — czy poza syntetycznym zestawem testowym potrzebny osobny zestaw pokazowy, kto może go zainicjować i wyczyścić? Decyzja o wdrożeniu demo osobno.
6. **B6 formularz publiczny** — poza obecnym zakresem. Zdecydować o wersji, treści informacji, ochronie przed spamem, wyborze szkoły i deduplikacji.
7. **B7 import leadów** — zdecydować o formacie, źródłach, uprawnieniu, walidacji, podglądzie, obsłudze duplikatów i wycofaniu partii. Nie dziedziczyć zgód bez dowodu.
8. **B8 przypomnienia** — zdecydować czy mają być wyłącznie wewnętrzne, dla kogo, kiedy i jak zapobiegać powtórkom po zamknięciu lub wycofaniu.
9. **B9 e-mail i SMS** — osobno dla obu kanałów ustalić czy wchodzą do wydania, rozdzielić kontakt operacyjny i marketing, zatwierdzić nadawcę, podstawę, koszty, rezygnację i ewentualnego dostawcę. Nie uruchomiono integracji. Pozostałe wyłączenia projektu, m.in. AI, nagrania, kampanie i PKK/PWPW, pozostają poza zakresem.

## Decyzje nadzorcy B1–B9 — bezkosztowe ustawienia domyślne (14.12.2026)

- **B1 dostęp i aktywacja:** CRM pozostaje wyłączony dla OSK, dopóki uprawniony właściciel/admin jawnie nie dopuści konkretnej organizacji. Każdy grant jest imienny, zakresowy, audytowany i odwoływalny; brak auto-grantów i zmian szablonów ról.
- **B2 prywatność:** obowiązuje już opisana polityka PR #356: retencja bez domyślnego okresu, jawne operacje, holdy i brak automatycznego kasowania.
- **B3 notatki:** pole `note` pozostaje poza aktywnym zakresem; nie przechowujemy swobodnych notatek do czasu zdefiniowania widoczności i retencji.
- **B4 dopasowania:** tylko jawne dopasowanie kontaktu w obrębie OSK; brak automatycznego łączenia, wyszukiwania bez zgodnego kontaktu ani tworzenia kursu w konwersji.
- **B5 demo:** wyłącznie syntetyczne dane testowe w CI; brak zestawu demo, zasilania lub wdrożenia.
- **B6 formularz publiczny:** wyłączony i poza zakresem; brak publicznego przyjmowania leadów.
- **B7 import:** wyłączony; brak importu leadów i dziedziczenia zgód.
- **B8 przypomnienia:** wyłącznie istniejące wewnętrzne zadania ręczne; brak automatycznych przypomnień i wysyłek.
- **B9 e-mail/SMS/push:** wszystkie kanały wyłączone; brak integracji i płatnych dostawców. Każda przyszła propozycja kosztowa wymaga odrębnej decyzji.

Te decyzje nie aktywują CRM, nie zmieniają konfiguracji żadnej szkoły i nie stanowią zgody na wydanie. W tej turze nie ma pozycji wymagającej płatności.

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
