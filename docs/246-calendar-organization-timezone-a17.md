# A17 — czas lokalny organizacji w kalendarzu OSK

**Status: A17 — rozszerzenie organizacyjnej strefy czasu; wymagane pełne Implementation CI i API Contract Gate na finalnym SHA. CRM pozostaje NIE WYDAWAĆ.**

## Problem

Widok kalendarza formatował część danych w Europe/Warsaw, ale wyznaczał zakresy miesiąca/tygodnia/dnia, dzisiejszą datę i wpisy formularza przez lokalną strefę przeglądarki. Operator pracujący poza strefą szkoły mógł zobaczyć inny dzień, pobrać niepełny zakres i zapisać godzinę inną niż wpisana. A17 wymaga użycia IANA timezone organizacji, niezależnie od ustawień urządzenia.

## Zmiana

- Nowy `GET /api/v1/calendar/context` zwraca IANA timezone i bieżący czas organizacji. Endpoint używa istniejącego `calendar.view` i aktywnego członkostwa; odpowiedź jest `private, no-store`.
- Frontend pobiera kontekst przed referencjami i zdarzeniami. Przy błędzie kontekstu nie ładuje kalendarza w niezweryfikowanej strefie.
- Kursor przechowuje cywilną datę jako stabilny dzień UTC, bez zależności od lokalnej strefy urządzenia.
- Granice zakresów kalendarza są konwertowane z lokalnej północy organizacji do UTC, z uwzględnieniem zmian offsetu DST.
- Daty wydarzeń, etykiety, „Dzisiaj”, plan dnia, nawigacja i eksport korzystają z czasu organizacji.
- Wpis formularza jest interpretowany w strefie OSK. Nieistniejące i niejednoznaczne godziny przy zmianie DST są odrzucane przed wysłaniem żądania.
- Wpisy pozostają UTC w API i bazie; zmiana nie modyfikuje zapisanych sesji ani roszczeń zasobów.

## Dowody wymagane w CI

- PostgreSQL: kontekst zwraca strefę aktywnej organizacji, odmawia bez `calendar.view` i nie ujawnia strefy innego tenant-a.
- Chromium w `Pacific/Auckland`: przy zegarze, w którym data urządzenia wyprzedza datę OSK, zakres wrześniowego widoku miesiąca odpowiada północy lokalnej organizacji, a godzina 10:00 zapisana w formularzu pozostaje 10:00 w strefie organizacji.
- Chromium: lokalne 02:30 w lokalnym dniu organizacji przejścia wiosennego (luka) i jesiennego (powtórzenie) nie tworzy zdarzenia ani jazdy.
- API Contract Gate i traceability obejmują nowy kontekst kalendarza.

## Granice

Brak automatycznej rezerwacji i akceptacji propozycji, brak zmian w historii jazd, brak automatycznych grantów, wysyłek SMS/e-mail/push, dostawców, produkcji i demo. Nie zmieniamy konfiguracji żadnej szkoły. PKK/PWPW pozostaje poza zakresem.


## A17 — przekrojowa integralność grafiku i ICS

Strefa `organizations.timezone` jest jedynym źródłem prawdy dla:
- granic dat w eksporcie ICS i prywatnym kanale ICS,
- lokalnych dni i godzin w seriach jazd cyklicznych,
- generatora propozycji grafiku i generatora wolnych terminów,
- ważności kategorii w wolnych slotach, waitliście i publikacji samoobsługowej,
- widoków biura, instruktora i kursanta, w tym wniosków o termin.

Wartości instants pozostają UTC/offset-aware w bazie. Zakresy dni są wyznaczane jako lokalna północ do następnej lokalnej północy, a dopiero potem konwertowane na UTC; doba może mieć 23, 24 lub 25 godzin. Klient nie może przekazywać własnej strefy jako autorytetu. Brak lub nieprawidłowa strefa organizacji blokuje operację zamiast używać domyślnej strefy urządzenia.

Testy przekrojowe obejmują eksport w `America/Los_Angeles`, lokalne dni DST 23/25 h, powtarzaną godzinę jesienną, serię cykliczną w strefie innej niż Warszawa, listę kursanta i uprawnienia/izolację tenantów. Dodatkowe dowody przeglądarkowe i pełne bramki CI pozostają warunkiem zamknięcia A17.

## A17 — dodatkowy kontrakt regresji eksportu ICS (PR #441)

Eksport datowy i prywatny kanał instruktora muszą zachować tę samą granicę lokalnego dnia organizacji co kalendarz:
- eksport jednego dnia używa północy organizacji i północy następnego lokalnego dnia, a nie stałego okna 24 h;
- granice dnia w `America/Los_Angeles` są sprawdzone dla doby 23-godzinnej i 25-godzinnej;
- oba wystąpienia powtarzanej lokalnej godziny jesiennej pozostają odrębnymi UTC instants w ICS;
- zdarzenia tuż przed początkiem i dokładnie na końcu lokalnego dnia nie mogą przeciekać do eksportu;
- prywatny feed zachowuje oba instants, bez ujawniania lokalnej tożsamości kursanta i bez ujawniania tokenu w logowalnym URI.

Dowody dodane w PR #441:
- `CalendarEventCoreTest::test_ics_export_uses_exact_23_and_25_hour_local_day_windows_and_preserves_repeated_fall_hour_instants`;
- `CalendarEventCoreTest::test_private_ics_feed_keeps_both_instants_of_the_repeated_organization_local_hour`.

To zamyka dodatkowy kodowy zakres eksportu ICS w A17 po zielonym CI. Nie zamyka całego A17 ani audytu CRM: nadal wymagane są pozostałe dowody CRM i niezależny odbiór operatora. CRM pozostaje **NIE WYDAWAĆ**.
## A17 — dodatkowy dowód przeglądarkowy widoków zasobów (PR #447)

tests/Browser/specs/resources-calendar.spec.js uruchamia Chromium w America/Los_Angeles przy organizacji Europe/Warsaw. Jedna syntetyczna jazda zapisana na wtorek 15 września o 10:00 czasu OSK jest odczytywana bez przesunięcia w:
- tygodniowym planie instruktora,
- tygodniowym planie pojazdu,
- dobowej osi czasu.

Test asercyjnie sprawdza również półotwarte zakresy API: tydzień od lokalnej północy 14 września do lokalnej północy 21 września oraz dzień 15 września do następnej lokalnej północy. Oba zakresy są porównywane z odpowiadającymi im instants UTC, a oś dnia musi zachować etykietę Europe/Warsaw i pełne 24 godziny. To jest dowód przeglądarkowy dla tych trzech projekcji, nie zamknięcie całego A17 ani niezależny odbiór operatora.


## A17 — seria cykliczna zachowuje lokalną godzinę przez DST (PR #448)

Rozszerzono dowody dla serii w `America/Los_Angeles` o oba kierunki zmiany offsetu:
- jesień 2026: piątkowe 10:00 pozostaje 10:00 po przejściu z PDT na PST, a UTC przesuwa się z 17:00 na 18:00;
- wiosna 2027: piątkowe 10:00 pozostaje 10:00 po przejściu z PST na PDT, a UTC przesuwa się z 18:00 na 17:00.

Chromium uruchomione w `America/Los_Angeles` tworzy w formularzu serię OSK `Europe/Warsaw` obejmującą koniec czasu letniego. Weryfikuje trzy instants UTC, wszystkie trzy lokalne daty/godziny oraz zachowanie kursu, instruktora, pojazdu i lokalizacji. Godzina lokalna OSK jest autorytetem, nie strefa przeglądarki.


## A17 — generator propozycji przez DST (PR #449)

Dokumentację dowodu generatora propozycji uzupełnia `docs/403-calendar-a17-proposal-generator-dst.md`: PostgreSQL sprawdza jesienne i wiosenne przejścia America/Los_Angeles, pominięcie niejednoznacznego/nieistniejącego okna oraz trzy kolejne sloty 01:00–03:00 w lokalnej niedzieli po zmianie. Chromium sprawdza wiosenne przejście Europe/Warsaw z przeglądarką America/Los_Angeles i brak zapisów przy podglądzie. PR #448 jest scalony w `77e6094ccd527598b36cc70e7bc06807875b6eae`; A17 nadal wymaga waitlisty, pozostałych projekcji i niezależnego odbioru.


## A17 — waitlista i niejednoznaczne godziny DST (PR #450)

Dokumentację dowodu uzupełnia `docs/404-calendar-a17-waitlist-dst.md`: PostgreSQL odrzuca w America/Los_Angeles nieistniejące 02:30 podczas wiosennego DST i powtórzone 01:30 jesienią; poprawne preferencje po zmianie mapują się do UTC i zwracają właściwy slot. Chromium uruchomione w America/Los_Angeles potwierdza analogiczną walidację dla Europe/Warsaw oraz poprawne zapisanie 10:00–11:00 czasu OSK jako 08:00–09:00 UTC. Żaden błędny formularz nie wysyła POST, a prawidłowy wpis pozostaje oczekujący — bez oferty i rezerwacji.


## A17 — projekcje kursanta w strefie OSK (PR #451)

`docs/405-calendar-a17-learner-projections-timezone.md` opisuje przekrojowy test Chromium: przeglądarka działa w `Pacific/Auckland`, OSK w `America/Los_Angeles`. Test sprawdza formalną jazdę z `/upcoming`, opublikowaną ofertę, wniosek przed/po odświeżeniu oraz historię po jawnej akceptacji biura. Każda etykieta daty i godziny ma odpowiadać strefie OSK. Fixture jest syntetyczny i uruchamia się wyłącznie w CI; nie zmienia ustawień szkoły ani nie tworzy wdrożenia.

Wynik PR #451: head `371f88ed2f1d85bd3205f7c9851c94a0f206ed7f`, Implementation CI `50235584783` + API Contract Gate `50235584795` SUCCESS, Chromium 141/141. Obejmuje także API i renderowane etykiety formalnych jazd, ofert, wniosków oraz historii rezerwacji kursanta. Szczegóły: `docs/405-calendar-a17-learner-projections-timezone.md`.

## A17 — porównanie dostępności zasobów w czasie OSK (PR #452)

`ResourceAvailabilityComparePanel` jest kolejną projekcją grafiku dla biura: porównuje opublikowane sloty kursanta według instruktorów, pojazdów lub kombinacji zasobów. Jej daty i etykiety muszą korzystać z `organizations.timezone`, a nie strefy przeglądarki.

Nowy test Chromium działa w `Pacific/Auckland` dla OSK `America/Los_Angeles`. Ustawia jeden lokalny dzień szkoły, tworzy syntetyczne opublikowane sloty dla dwóch instruktorów, a następnie potwierdza:
- oba żądania availability używają półotwartego zakresu `2026-09-15T07:00:00Z`–`2026-09-16T07:00:00Z` (lokalna północ do następnej lokalnej północy w PDT);
- porównanie pokazuje właściwe sloty i liczniki osobno dla obu instruktorów;
- etykiety godzin pokazują 10:00–11:00 oraz 12:00–13:00 czasu OSK, mimo innej daty/godziny na urządzeniu;
- odczyt pozostaje tylko podglądem; test nie rezerwuje terminów.

To nowy, odrębny dowód dla porównania dostępności zasobów. Nie powtarza testów #448–#451 i nie zamyka A17: pozostałe projekcje oraz niezależny odbiór operatora nadal wymagają osobnego rozliczenia.

## A17 — macierz propozycji instruktor–pojazd w czasie OSK (PR #453)

`DrivingScheduleProposalPanel` wykonuje osobne podglądy dla kombinacji instruktor–pojazd. To odrębny przepływ od opublikowanych terminów sprawdzanych w PR #452. Test PR #453 uruchamia Chromium `Pacific/Auckland` dla OSK `America/Los_Angeles` i sprawdza cztery kombinacje dwóch instruktorów i dwóch pojazdów w lokalnym dniu 2026-09-15. Każde preview musi zwrócić dokładnie dwa wolne kandydaty odpowiadające 09:00 i 10:00 czasu OSK (16:00Z i 17:00Z), niezależnie od daty urządzenia. Po wyborze i jawnej akceptacji sprawdzane są zapisane jazdy i dokładna para zasobów. Szczegóły: `docs/406-calendar-a17-proposal-combination-matrix-timezone.md`.

Ten dowód nie powtarza #448–#452 i nie zamyka A17. Pozostają pozostałe projekcje, pełny audyt i niezależny odbiór operatora.

Wynik PR #453: Chromium 143/143 PASS; Implementation CI `50245817954` i API Contract Gate `50245817980` SUCCESS na SHA `9656c184b38d56580ed417fe1b3e6a9740bd077d`. Test potwierdza cztery preview, dwa instants UTC 16:00Z/17:00Z, lokalne etykiety 09:00/10:00 i zapis wyłącznie wybranej pary. Po zapisaniu tego wpisu dokumentacji oba gate'y muszą być ponowione na nowym finalnym SHA.

## A17 — nakładka grafiku i nieobecności instruktora (PR #454)

Nakładka tygodniowego planera łączy lokalny szablon pracy z absencjami zapisanymi jako instants. Nowy test w `docs/407-calendar-a17-instructor-absence-overlay-timezone.md` uruchamia Chromium `Pacific/Auckland` dla OSK `America/Los_Angeles`, zapisuje absencję wtorek 23:00–środa 01:00 czasu szkoły i sprawdza jej podział na wtorkowe 23:00–24:00 oraz środowe 00:00–01:00. Weryfikuje również kanoniczny zakres UTC 2026-09-16T06:00:00Z–08:00:00Z i lokalny grafik 09:00–12:00. Jest to odrębna projekcja od porównania slotów i generatora propozycji w PR #452–#453. A17 pozostaje otwarte dla pozostałych projekcji i niezależnego odbioru operatora.


## A17 — pozostałe projekcje operacyjne w strefie OSK (pakiet #455)

Pakiet przeglądarkowy obejmuje pięć projekcji operacyjnych, których dotychczasowe testy funkcjonalne nie uruchamiały w strefie przeglądarki odmiennej od strefy organizacji. Chromium działa w `Pacific/Auckland`, a organizacja testowa w `America/Los_Angeles`; kontrolowany instant `2026-09-15T17:00:00Z` jest 10:00 we wtorek 15 września w OSK, ale należy już do następnej daty cywilnej Auckland.

- Dyspozytornia: przydzielona jazda 10:00–11:00 i nieprzydzielona jazda 12:00–13:00 są widoczne w odpowiednich pasach dnia OSK; etykieta dostępnościowa nie przesuwa daty na dzień urządzenia.
- Mobilny plan instruktora: karta jazdy zachowuje datę 15.09.2026 i godzinę 10:00–11:00.
- Mobilny plan pojazdu: ta sama jazda zachowuje datę i godzinę OSK.
- Kolejka nieprzydzielonych jazd: lokalny zapis czasu 12:00 pozostaje 12:00 i 15.09.2026, a nie 07:00 dnia urządzenia.
- PDF planu dnia: parametr cywilnej daty pozostaje 2026-09-15, nagłówek odpowiedzi wskazuje `America/Los_Angeles`, a artefakt zawiera oczekiwany wpis.

Wszystkie rekordy są syntetyczne. Testy nie dodają endpointów, migracji, uprawnień, grantów, automatycznego planowania, zapisów do dostawców ani aktywacji funkcji OSK. Ten pakiet poszerza dowód A17, ale nie jest niezależnym odbiorem operatora i nie zamyka A17. CRM pozostaje **NIE WYDAWAĆ**, A21 `BLOCKED_EXTERNAL_EVIDENCE`.


## A17 — zbiorcze przeplanowanie jazd w strefie OSK (pakiet testowy)

Test Chromium dla `BulkDrivingLessonReschedulePanel` działa w strefie urządzenia `Pacific/Auckland`, podczas gdy organizacja używa `America/Los_Angeles`. Kontrolowany instant `2026-09-15T16:00:00Z` jest 09:00 we wtorek 15 września w OSK i już kolejnym dniem w Auckland.

Operator tworzy dwie syntetyczne jazdy o 10:00 i 12:00 czasu szkoły, zaznacza je i przesuwa o jeden dzień. Test sprawdza:
- wejściowe instants UTC oraz etykiety lokalne obu jazd;
- zakres i etykietę strefy organizacji w panelu;
- dokładne instants UTC po przesunięciu oraz zachowanie godzin 10:00–11:00 i 12:00–13:00 czasu OSK;
- różnicę dat i godzin między OSK a urządzeniem;
- wersję każdej sesji, niezmienione powiązanie z kursem i status planned;
- idempotency key, komunikat potwierdzenia oraz brak wywołań PKK/PWPW.

Test nie zmienia polityki przeplanowania i nie wykonuje automatycznych zapisów poza jawną komendą operatora. To kolejny kodowy dowód A17, nie niezależny odbiór operatora ani zamknięcie A17/A21.


## A17 — planowanie nieobecności i atomowe przełożenie kolizji w strefie OSK

Test Chromium w `tests/Browser/specs/resources-calendar.spec.js` działa w `Pacific/Auckland`, a organizacja używa `America/Los_Angeles`. Ustawia nieobecność instruktora w lokalnym przedziale 09:00–12:00 czasu szkoły, w którym znajduje się zaplanowana jazda 10:00–11:00. Weryfikuje:
- instants UTC jazdy przed i po zapisie oraz lokalną datę/godzinę OSK;
- podgląd kolizji bez mutacji i etykietę jazdy w czasie OSK, nie urządzenia;
- jawny wybór instruktora zastępczego i atomowy zapis nieobecności z przełożeniem jazdy;
- Idempotency-Key, wersję/status jazdy, zapisany przedział nieobecności i brak wywołań PKK/PWPW.

Test obejmuje istniejący przepływ operatora. Nie dodaje automatycznego przeplanowania, nowych uprawnień, notyfikacji ani dostawców. Jest kolejnym dowodem kodowym A17, a nie niezależnym odbiorem operatora ani zamknięciem A17/A21.

## A17 — panel dostępności biura i publikowanie wolnych terminów (PR #468)

Test Chromium działa w `Pacific/Auckland`, a syntetyczna organizacja CI w `America/Los_Angeles`. Obejmuje odrębny przepływ panelu biura, którego dotychczasowy test publikacji pojedynczego terminu działał w strefie Warszawy:
- zakres wrześniowego miesiąca jest pobierany od lokalnej północy 1 września do lokalnej północy 1 października OSK (odpowiednie instants UTC), a nie według daty urządzenia;
- utworzenie terminu 10:00–11:00 czasu OSK zapisuje instants UTC 17:00–18:00;
- lista po zapisie i ponownym wejściu pokazuje datę/godzinę OSK;
- formularz edycji odczytuje te same wartości cywilne 10:00–11:00;
- test nie publikuje oferty kursantom, nie tworzy rezerwacji i nie wywołuje PKK/PWPW.

Jest to kolejny automatyczny dowód kodowy A17 dla panelu dostępności biura. Nie zamyka A17 ani nie zastępuje niezależnego odbioru operatora. CRM pozostaje **NIE WYDAWAĆ**, a A21 `BLOCKED_EXTERNAL_EVIDENCE`.


## A17 — ważność dokumentów pojazdu według daty cywilnej OSK (nowy dowód)

Test Chromium działa w `Pacific/Auckland`, a organizacja syntetyczna w `America/Los_Angeles`. Przy kontrolowanym `2026-09-15T17:00:00Z` data przeglądarki jest już 16 września, podczas gdy lokalna data OSK to 15 września. Test dodaje daty ważności dokumentów pojazdu i potwierdza, że:
- badanie techniczne ważne do 15 września jest oznaczone jako „wygasa dziś”, a nie „wygasło”;
- OC ważne do 15 października mieści się w inkluzywnym limicie 30 dni;
- AC ważne do 16 października nie generuje ostrzeżenia;
- legenda jawnie wskazuje datę lokalną OSK, a ostrzeżenia pozostają informacyjne.

Jest to nowy test regresji granic daty cywilnej dla projekcji ważności dokumentów pojazdu. Nie zmienia walidacji zapisu jazd, uprawnień, danych produkcyjnych ani ustawień realnych OSK. Nie zamyka A17 i nie zastępuje niezależnego odbioru operatora; A21 pozostaje `BLOCKED_EXTERNAL_EVIDENCE`, a CRM **NIE WYDAWAĆ**.


## A17 — ważność dokumentów instruktora według daty cywilnej OSK

Test Chromium działa w `Pacific/Auckland`, a organizacja syntetyczna w `America/Los_Angeles`. Przy kontrolowanym `2026-09-15T17:00:00Z` data urządzenia jest już 16 września, a lokalna data OSK pozostaje 15 września. Test tygodniowego widoku instruktorów sprawdza:
- uprawnienia instruktora ważne do 15 września jako „wygasa dziś”, nie „wygasło”;
- badania lekarskie ważne do 15 października na inkluzywnej granicy 30 dni;
- spójność ostrzeżenia w nagłówku tygodniowej kolumny i filtrze pracowników;
- informacyjny charakter ostrzeżeń i brak wywołań zewnętrznych dostawców.

To odrębny dowód dla projekcji dokumentów pracownika; nie powtarza #469, który sprawdza dokumenty pojazdu. Nie zmienia walidacji planowania, uprawnień, ustawień realnych OSK ani danych produkcyjnych. A17 nadal wymaga niezależnego odbioru operatora; A21 pozostaje `BLOCKED_EXTERNAL_EVIDENCE`, a CRM **NIE WYDAWAĆ**.


## A17 — eksport ICS i prywatny kanał instruktora

Test Chromium działa w `Pacific/Auckland`, a OSK syntetyczne w `America/Los_Angeles`. Przy kontrolowanym `2026-09-15T17:00:00Z` data urządzenia to 16 września, a lokalna data OSK to 15 września. Test obejmuje dwie odrębne projekcje:
- panel eksportu ustawia domyślny zakres września według okresu kalendarza OSK: 1–30 września, a nie daty przeglądarki;
- eksport zawiera jazdę z lokalnego 15 września 10:00–11:00 jako dokładne instants UTC 17:00–18:00;
- prywatny kanał ICS instruktora zawiera te same instants, bez ujawniania prywatnej nazwy jazdy;
- test włącza prywatny kanał wyłącznie przez istniejący jawny przepływ operatora i nie korzysta z zewnętrznych dostawców.

Nie dodano endpointów, migracji, uprawnień, grantów ani automatycznej subskrypcji. A17 pozostaje otwarte do pozostałych projekcji i niezależnego odbioru operatora; A21 pozostaje `BLOCKED_EXTERNAL_EVIDENCE`; CRM **NIE WYDAWAĆ**.


Uzupełnienie PR #471: test wykrył, że eksport w widoku miesiąca brał początek/koniec 42-komórkowej siatki (w tym dni sąsiedniego miesiąca). `CalendarWorkspace.openExport()` używa teraz pierwszego i ostatniego dnia rzeczywistego miesiąca, a dla pozostałych widoków zachowuje zakres widocznego okresu OSK. Regresja jest przypięta asercjami domyślnego zakresu 01–31.12 i zdarzenia mieszczącego się w siedmiodniowym buforze wstecznym prywatnego kanału.


## A17 — tygodniowa siatka czasu i tworzenie z wolnego slotu

Test Chromium działa w `Pacific/Auckland`, a organizacja syntetyczna w `America/Los_Angeles`. Przy `2026-09-15T17:00:00Z` urządzenie jest już w środę 16 września, podczas gdy OSK nadal jest we wtorek 15 września. Tygodniowa siatka musi:
- pokazać siedem dni cywilnych OSK i umieścić jazdę 10:00–11:00 wyłącznie w kolumnie 15 września;
- zachować dokładne instants UTC 17:00–18:00;
- otworzyć formularz z datą 15 września i godziną 11:00 po wybraniu wolnego slotu;
- utrzymać lokalny zakres osi 00:00–23:30 i nie wywoływać dostawców zewnętrznych.

To odrębna projekcja od miesięcznego, dziennego, mobilnego i zasobowego widoku kalendarza. Wykorzystuje istniejące API i istniejące uprawnienia. Nie dodaje automatycznego planowania, nowych grantów, endpointów, powiadomień ani publikacji terminów. A17 pozostaje otwarte do niezależnego odbioru operatora; A21 `BLOCKED_EXTERNAL_EVIDENCE`; CRM **NIE WYDAWAĆ**.


## A17 — sesje teorii grupowej w lokalnym dniu OSK (PR #478)

Wspólny kalendarz pokazuje także sesje teorii grupowej, których źródłem pozostaje `group_training_sessions`. Dodatkowy dowód A17 sprawdza tę projekcję w odrębnej strefie urządzenia: przeglądarka działa w `Pacific/Auckland`, a organizacja w `America/Los_Angeles`. Sesja o 10:00 czasu OSK (17:00Z) musi pozostać we wtorkowym lokalnym dniu OSK, a zakres API biegnie od lokalnej północy do następnej lokalnej północy. Test sprawdza także brak ujawnienia listy uczestników i brak przesunięcia etykiety na 03:00 czasu Auckland. Nie dodaje endpointu, migracji, uprawnienia ani nowego zapisu; nie zmienia źródła prawdy frekwencji grupowej. A17 nadal wymaga pozostałych projekcji i niezależnego odbioru operatora; CRM pozostaje **NIE WYDAWAĆ**, a A21 `BLOCKED_EXTERNAL_EVIDENCE`.


## A17 — kopiowanie dnia instruktora i pojazdu w strefie OSK (nowy dowód)

Dwa odrębne testy Chromium uruchamiają przeglądarkę w `Pacific/Auckland`, a organizację w `America/Los_Angeles`. Kontrolowany instant `2026-09-15T17:00:00Z` oznacza 16 września na urządzeniu, ale 15 września w OSK. Oba istniejące przepływy kopiowania całego dnia muszą używać cywilnych granic OSK:

- źródłowy dzień 15.09.2026 jest pobierany jako półotwarty zakres UTC `2026-09-15T07:00:00Z`–`2026-09-16T07:00:00Z`;
- jazdy 10:00 i 12:00 czasu OSK pozostają odpowiednio 17:00Z i 19:00Z, a docelowy dzień 16.09.2026 zachowuje te godziny i rzeczywisty czas trwania;
- kopiowanie na ten sam dzień/te same zasoby jest blokowane przez preflight i nie wykonuje zapisu;
- kopiowanie instruktora zachowuje kursy i instruktora, a kopiowanie pojazdu zachowuje kursy i instruktora oraz jawnie zmienia pojazd na wybrany docelowy;
- finalny POST jest pojedynczy, ma Idempotency-Key, tworzy wyłącznie nowe planned/version 1 sesje, a źródłowy dzień pozostaje bez zmian.

Dowód obejmuje istniejące projekcje, preflight i atomowy bulk-copy. Nie dodaje endpointu, migracji, uprawnienia, automatycznego planowania, rezerwacji ani publikacji terminów. To kolejny automatyczny dowód kodowy A17, nie niezależny odbiór operatora i nie zamknięcie A17/A21. CRM pozostaje **NIE WYDAWAĆ**, a A21 `BLOCKED_EXTERNAL_EVIDENCE`.
