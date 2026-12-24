# 607. Kalendarz — szkic jazdy z okna dostępności instruktora w dyspozytorni tygodnia

## Luka operacyjna

Tygodniowa dyspozytornia pokazywała okna dostępności pojazdów jako cele przeciągania, ale okna instruktora pozostawały wyłącznie kontekstem nakładki grafiku i nieobecności. Operator nie mógł wskazać konkretnego opublikowanego okna instruktora jako celu jazdy, mimo że dzienny widok obsługiwał już taki przepływ.

## Zachowanie

- Zaplanowaną formalną jazdę można przeciągnąć na konkretne opublikowane okno instruktora w tygodniowej dyspozytorni.
- Edytor istniejącej jazdy otwiera się z instruktorem i początkiem okna przeliczonym z UTC na aktywną strefę IANA OSK; dotychczasowy pojazd i pozostałe dane są zachowane.
- Okno musi obejmować co najmniej pełny czas trwania jazdy. Krótsze okno nie otwiera edytora.
- Drop zatrzymuje propagację do komórki dnia, aby nie nadpisać konkretnego celu ogólnym celem dnia instruktora.
- Samo przeciągnięcie nie wykonuje PATCH ani nie zmienia wersji, zasobów lub claims. Operator nadal sprawdza i jawnie zapisuje zmianę w istniejącym edytorze.
- Dotychczasowy drop na cały dzień instruktora, edycja grafiku/nieobecności i jawna akcja edycji jazdy pozostają dostępne.

## Integralność i granice

- Wyłącznie istniejąca projekcja GET /api/v1/availability-slots, kalendarza i istniejący CalendarLessonEditor.
- Bez nowych endpointów, tabel, migracji, uprawnień, grantów, claims, persystencji lub alternatywnej ścieżki zapisu.
- Opublikowane okno jest wskazówką, nie gwarancją rezerwacji; istniejący GET, If-Match/ETag, preflight i serwerowa walidacja konfliktów, dokumentów, tenant scope oraz uprawnień pozostają źródłem prawdy.
- Bez automatycznego przydziału/rezerwacji, auto-save, powiadomień i integracji zewnętrznych.
- Bez SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, automatycznej aktywacji CRM/OSK i zmian PKK/PWPW.
- CRM pozostaje NIE WYDAWAĆ; A17 OPEN; A21 BLOCKED_EXTERNAL_EVIDENCE; default-deny bez zmian.

## Testy akceptacyjne

- Chromium w przeglądarce Pacific/Auckland i OSK Europe/Warsaw: drop na okno instruktora ustawia lokalną godzinę OSK i docelowego instruktora, zachowując pojazd.
- Chromium: okno krótsze niż czas jazdy nie otwiera edytora.
- Chromium: brak PATCH przed jawnym potwierdzeniem; jawny zapis używa istniejącego PATCH i If-Match.
- Istniejące testy slotów, preflightu, claims, tenant/scope, dostępności instruktora i tygodniowej dyspozytorni pozostają aktywne.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed Ready/merge.
