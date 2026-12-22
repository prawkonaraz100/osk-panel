# 544. CRM — raport sprzedaży z przejściem do listy leadów

## Luka operacyjna

Raport sprzedaży prezentował podział leadów według etapu, źródła, preferowanego kanału kontaktu, kategorii i opiekuna, ale liczby były wyłącznie statycznym odczytem. Operator musiał ręcznie odtworzyć filtry w liście leadów, co utrudniało przejście od wykrycia problemu do pracy na konkretnych rekordach i zwiększało ryzyko pomyłki filtra.

## Zakres

- Każda niepusta pozycja w rozbiciach statusu, źródła, kanału kontaktu, kategorii i opiekuna staje się klawiaturowo dostępną akcją „pokaż leady”.
- Akcja ustawia dokładnie jeden filtr odpowiadający klikniętemu wymiarowi i czyści pozostałe filtry listy, aby wynik raportu nie został przypadkowo przecięty starym wyszukiwaniem lub filtrem.
- Lista jest pobierana przez istniejący tenant-scoped GET /api/v1/sales/leads. Nie powstaje nowy endpoint ani alternatywny odczyt raportowy.
- Filtr kategorii i opiekuna używa istniejących identyfikatorów; etykieta w raporcie pozostaje prezentacyjna.
- Wiersze „Nie podano” / „Nieprzypisany” pozostają informacyjne, jeżeli istniejący kontrakt listy nie ma jednoznacznego filtra null. Nie udajemy, że można otworzyć dokładny segment.
- Raport pozostaje widoczny, a wynik listy można dalej otworzyć i obsłużyć standardowymi akcjami CRM.

## Integralność i bezpieczeństwo

- Bez nowych endpointów, migracji, uprawnień, grantów, automatycznej aktywacji CRM lub zmian OpenAPI.
- Zachowane istniejące uprawnienia sales_leads.view oraz sales_lead_tasks.view; backend nadal rozstrzyga tenant scope i uprawnienia.
- Kliknięcie nie wykonuje zapisu, konwersji, zadania, zmiany statusu ani kontaktu z leadem.
- Brak SMS/e-mail/push, dostawców, płatności, produkcji i demo.
- CRM pozostaje **NIE WYDAWAĆ**; A17 pozostaje OPEN; A21 pozostaje BLOCKED_EXTERNAL_EVIDENCE.

## Testy akceptacyjne

- Chromium: kliknięcie źródła „web” wysyła istniejący GET listy z dokładnym source_code=web i zwraca wyłącznie pasujący lead.
- Weryfikacja komponentu: status, źródło, kanał, kategoria i opiekun emitują odpowiednie filtry; wartości puste nie tworzą fałszywych filtrów.
- Kontrole dostępności: akcje są natywnymi przyciskami, mają nazwę kontekstową i widoczny fokus.
- Pełne Implementation CI i API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed merge.
