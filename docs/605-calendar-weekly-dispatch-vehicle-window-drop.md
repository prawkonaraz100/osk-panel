# 605. Kalendarz — szkic jazdy z okna dostępności pojazdu w dyspozytorni tygodnia

## Luka operacyjna

Tygodniowa dyspozytornia pokazywała opublikowane okna dostępności pojazdów jako tekstową informację, ale przeciągnięcie jazdy na dzień pojazdu zachowywało dotychczasową godzinę. Operator musiał potem ręcznie przepisać godzinę z widocznego okna do edytora.

## Zachowanie

- Zaplanowaną formalną jazdę można przeciągnąć na konkretne opublikowane okno pojazdu w tygodniowej dyspozytorni.
- Edytor istniejącej jazdy otwiera się z pojazdem i godziną początku wybranego okna, przeliczoną z UTC na aktywną strefę IANA OSK; dotychczasowy instruktor i pozostałe dane są zachowane.
- Okno musi obejmować co najmniej pełny czas trwania jazdy. Nieprawidłowe lub za krótkie okno nie otwiera edytora.
- Drop zatrzymuje propagację do komórki dnia, aby nie nadpisać konkretnego celu ogólnym celem dnia pojazdu.
- Samo przeciągnięcie nie wykonuje PATCH ani nie zmienia wersji, zasobów lub claims. Operator nadal sprawdza i jawnie zapisuje zmianę w istniejącym edytorze.
- Dotychczasowe przeciąganie do całego dnia pojazdu i przycisk „Edytuj / przypisz” pozostają dostępne jako alternatywne ścieżki.

## Integralność i granice

- Wyłącznie istniejąca projekcja GET /api/v1/availability-slots, kalendarza i istniejący CalendarLessonEditor.
- Brak nowych endpointów, tabel, migracji, uprawnień, grantów, claims, persystencji lub alternatywnej ścieżki zapisu.
- Opublikowane okno jest wskazówką, nie gwarancją rezerwacji; istniejący GET, If-Match/ETag, preflight i serwerowa walidacja konfliktów, dokumentów, tenant scope oraz uprawnień pozostają źródłem prawdy.
- Bez automatycznego przydziału/rezerwacji, auto-save, powiadomień i integracji zewnętrznych.
- Bez SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, automatycznej aktywacji CRM/OSK i zmian PKK/PWPW.
- CRM pozostaje NIE WYDAWAĆ; A17 OPEN; A21 BLOCKED_EXTERNAL_EVIDENCE; default-deny bez zmian.

## Testy akceptacyjne

- Chromium w przeglądarce Pacific/Auckland i OSK Europe/Warsaw: drop na okno pojazdu ustawia lokalną godzinę OSK oraz zachowuje instruktora i pojazd.
- Chromium: okno krótsze niż czas jazdy nie otwiera edytora.
- Chromium: brak PATCH przed jawnym potwierdzeniem; jawny zapis używa istniejącego PATCH i If-Match, zwiększa wersję i zachowuje formalny status.
- Istniejące testy slotów, preflightu, claims, tenant/scope oraz tygodniowej dyspozytorni pozostają aktywne.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed Ready/merge.