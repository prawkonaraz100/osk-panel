# Sales CRM A15/A16 — retencja, anonimizacja i zgody

**Status programu: NIE WYDAWAĆ.** Ten pakiet realizuje decyzję B2 nadzorcy, ale nie jest zgodą na wdrożenie ani demo.

## A15 — retencja i archiwizacja

- Archiwizacja jest jawnym, odwracalnym stanem leada; nie usuwa rekordu.
- Operacja wymaga bieżącego uprawnienia, wersji rekordu, powodu, klucza idempotencji i audytu.
- Polityka retencji jest konfigurowana oddzielnie dla każdej organizacji. Okres może wynosić 1–120 miesięcy, ale nie ma wartości domyślnej. `null` oznacza, że wykonanie retencji jest wyłączone.
- Włączenie okresu wymaga referencji do zatwierdzonej polityki OSK i daty wejścia w życie. Aplikacja nie narzuca jednego prawnego okresu.
- Przed anonimizacją operator otrzymuje podgląd kwalifikujących się rekordów. Anonimizacja dotyczy tylko zarchiwizowanych leadów po upływie skonfigurowanego okresu, bez otwartych zadań, aktywnego hold i wcześniejszej anonimizacji.
- Anonimizacja nie usuwa wiersza, ID leada, powiązania z kursantem, historii kontaktów, dowodów zgód, historii etapów, audytu ani outbox. Redaguje pola identyfikujące lead i tytuły zadań.
- Proces nie dotyka tabel kursantów, kursów, szkoleń, egzaminów ani dokumentów formalnych. Nie wykonuje DELETE.

## A16 — zgody marketingowe

- Brak rekordu zgody oznacza brak zgody. Samo przekazanie telefonu/e-maila lub zapytanie o kurs nie jest zgodą.
- Zgoda jest zapisywana osobno dla celu marketingowego i kanału, z wersją treści, źródłem, czasem i aktorem.
- Wycofanie jest nowym zdarzeniem append-only. Aktualny stan wylicza się z ostatniego zdarzenia dla leada/celu/kanału.
- Zmiana zgody nie wysyła wiadomości. W tym pakiecie nie ma SMS, e-mail, push, kampanii, dostawcy ani kosztów.

## Bezpieczeństwo i wdrożenie

- Nowe uprawnienia `sales_leads.privacy.manage` i `sales_leads.consent.manage` są default-deny. Nie są automatycznie grantowane istniejącym szkołom.
- Polityka, hold, archiwizacja, anonimizacja i zgody są tenant-scoped i audytowane.
- Dane kursanta oraz dokumentacja formalna pozostają poza zakresem anonimizacji leadów.
- Migracja jest addytywna i kontrolowana Stage-5; bez edycji historycznych migracji i bez domyślnego Laravel migrate.
- Testy muszą objąć PostgreSQL, idempotencję, tenant isolation, odmowy 401/403/409/422, append-only oraz pełną ścieżkę browser.

## Domknięcie akceptacji PostgreSQL

Rozszerzone testy SalesCrmPrivacyCoreTest sprawdzają teraz dodatkowo:
- istniejące członkostwa nie otrzymują automatycznie sales_leads.privacy.manage ani sales_leads.consent.manage; odczyt polityki, odczyt zgód i zapis zgody zwracają 403, bez utworzenia polityki lub zdarzenia;
- aktywny otwarty task blokuje zarówno podgląd kwalifikacji, jak i bezpośrednią komendę anonimizacji; próba kończy się 409 i nie anonimizuje leada;
- po zamknięciu taska nadal niezależnie blokuje anonimizację aktywny privacy hold; dopiero po zwolnieniu hold lead kwalifikuje się do anonimizacji;
- zdarzenia udzielenia i wycofania zgody zachowują cel, kanał, status, wersję treści, źródło, aktora i czas; grant nie ma revoked_at, a revoke ma własny czas wycofania;
- istniejąca niezmienność append-only jest sprawdzana na poziomie bazy.
