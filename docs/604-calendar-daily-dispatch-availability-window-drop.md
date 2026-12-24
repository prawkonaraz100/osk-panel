# 604. Kalendarz — szkic jazdy z opublikowanego okna dyspozytorni dnia

## Luka operacyjna

Dzienna dyspozytornia pokazywała opublikowane okna dostępności instruktora i pojazdu, ale były one wyłącznie tekstową projekcją. Operator mógł przeciągnąć jazdę na cały pas zasobu, co zachowywało dotychczasową godzinę. Nie mógł wskazać konkretnego okna jako celu, więc musiał ręcznie poprawiać godzinę w edytorze.

## Kompletny przepływ

- Zaplanowaną formalną jazdę można przeciągnąć bezpośrednio na konkretne opublikowane okno instruktora albo pojazdu w dziennej dyspozytorni.
- Data i godzina docelowa są wyliczane z UTC instant w strefie IANA OSK; nie korzystają ze strefy urządzenia. Niejednoznaczny lokalny czas jest odrzucany zamiast zgadywania offsetu.
- Drop na okno instruktora przygotowuje istniejący edytor z docelowym instruktorem i godziną.
- Drop na okno pojazdu przygotowuje istniejący edytor z docelowym pojazdem i godziną, zachowując instruktora.
- Okno musi obejmować co najmniej pełny czas trwania przeciąganej jazdy; krótsze okno nie jest celem dropu.
- Samo przeciągnięcie wykonuje wyłącznie istniejący odczyt aktualnej jazdy. Nie wykonuje PATCH ani nie zmienia wersji, zasobów lub roszczeń.
- Operator może poprawić wszystkie pola i zapisuje dopiero przez istniejący przycisk „Zapisz zmianę”.
- Edytor nadal używa aktualnego GET, If-Match/ETag, preflight i serwerowej walidacji konfliktów, dokumentów, tenant scope oraz uprawnień. Opublikowane okno pozostaje wskazówką, nie gwarancją rezerwacji.
- Dotychczasowe przeciąganie na cały pas zasobu i jawna akcja „Edytuj / przypisz” pozostają dostępne.

## Integralność i granice

- Wyłącznie istniejące projekcje GET /api/v1/availability-slots i GET /api/v1/calendar/events oraz istniejący CalendarLessonEditor.
- Bez nowych endpointów, tabel, migracji, uprawnień, grantów, ról, claims, persystencji lub alternatywnej ścieżki zapisu.
- Brak automatycznego przydziału/rezerwacji, auto-save, powiadomień i integracji zewnętrznych.
- Bez SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, automatycznej aktywacji CRM/OSK i zmian PKK/PWPW.
- CRM pozostaje NIE WYDAWAĆ; A17 OPEN; A21 BLOCKED_EXTERNAL_EVIDENCE; default-deny bez zmian.

## Testy akceptacyjne

- Chromium: drop na okno instruktora ustawia lokalną datę/godzinę i instruktora; istniejąca jazda pozostaje niezmieniona do jawnego potwierdzenia.
- Chromium: drop na okno pojazdu ustawia lokalną datę/godzinę i pojazd, zachowując instruktora.
- Chromium: okno krótsze niż czas jazdy nie przyjmuje dropu.
- Chromium: po jawnej akcji edytora zapis używa istniejącego PATCH i If-Match; brak PATCH przed potwierdzeniem.
- PostgreSQL/runtime, preflight, tenant isolation, dokumenty, konflikty i istniejące scenariusze dyspozytorni pozostają aktywne.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed Ready/merge.