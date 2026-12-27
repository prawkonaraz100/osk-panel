# 539. Kalendarz — przeciąganie jazd z tygodniowej kolejki braków przydziału

## Luka potwierdzona na main przed zmianą

Tygodniowy warsztat dyspozytorski ma kolejkę „Wymaga przydziału — cały tydzień”. Karty jazd pokazują brak instruktora lub pojazdu i udostępniają przycisk „Edytuj / przypisz”, ale same karty nie mają `draggable`, `dragstart` ani identyfikatora lekcji dla operacji drag-and-drop.

Jednocześnie docelowe komórki tygodniowego grafiku już obsługują `drop`:
- komórka instruktora otwiera istniejący edytor z docelowym dniem i instruktorem;
- komórka pojazdu otwiera ten sam edytor z docelowym dniem i pojazdem.

Dziennej dyspozytorni nie dotyczy ta luka: jej kolejka „Wymaga przydziału” ma już przeciąganie na pas zasobu. W tygodniowym widoku operator musiał jednak otwierać edytor ręcznie, mimo że gotowe cele upuszczenia i bezpieczna ścieżka zapisu już istnieją.

## Zachowanie

- Zaplanowana formalna jazda z tygodniowej kolejki braków jest przeciągalna.
- Upuszczenie karty na dzień instruktora przygotowuje istniejący edytor z docelową datą OSK i instruktorem.
- Upuszczenie karty na dzień pojazdu przygotowuje istniejący edytor z docelową datą OSK i pojazdem.
- Drugi zasób, kursant, kurs, lokalizacja, czas i pozostałe dane jazdy są zachowane; edytor pokazuje pełny wynik przed zapisem.
- Samo przeciągnięcie nie wykonuje PATCH ani innego zapisu. Operator jawnie wybiera „Zapisz zmianę”.
- Zapis używa istniejącego PATCH treningowej sesji, bieżącej wersji `If-Match`, tenant/scope authorization i kanonicznej walidacji konfliktów.
- Przycisk „Edytuj / przypisz” pozostaje dostępną alternatywą klawiaturową i dotykową.
- Karty zakończone lub anulowane nie są przeciągalne.

## Granice i bezpieczeństwo

- Wyłącznie istniejąca projekcja tygodniowa i istniejące cele `dropLesson` / `dropVehicleLesson`.
- Bez nowego endpointu, migracji, persystencji, uprawnień, grantów, ról, flag, auto-przydziału, automatycznego zapisu lub rezerwacji.
- Bez zmiany logiki backendu, tenant scope, resource claims, wersjonowania, audytu ani API Contract.
- Bez SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, automatycznej aktywacji funkcji dla OSK i zmian PKK/PWPW.
- CRM pozostaje **NIE WYDAWAĆ**; A17 pozostaje **OPEN**; A21 pozostaje **BLOCKED_EXTERNAL_EVIDENCE**.

## Testy akceptacyjne

- Chromium: prawidłowa jazda bez pojazdu jest przeciągana z kolejki na dzień innego instruktora; edytor pokazuje docelowy dzień/instruktora, zachowuje brak pojazdu i nie wykonuje PATCH przed potwierdzeniem.
- Chromium: jawny zapis używa `If-Match: "v1"` i zwraca wersję v2 z nowym instruktorem.
- Chromium: druga prawidłowa jazda bez pojazdu jest przeciągana z kolejki na dzień pojazdu; edytor pokazuje docelowy dzień/pojazd, zachowuje instruktora i nie wykonuje PATCH przed potwierdzeniem.
- Chromium: jawny zapis drugiej jazdy również używa `If-Match: "v1"` i tworzy wersję v2.
- Istniejące testy przeciągania między dniami, dziennej dyspozytorni, edycji klawiaturą/dotykiem, konfliktów, tenant isolation i wersjonowania pozostają aktywne.
- Pełne Implementation CI oraz API Contract Gate muszą przejść na identycznym finalnym SHA przed merge.

## Dowód deterministycznego drag w Chromium

Historycznej przyczyny wcześniejszego braku `dragstart` nie udało się odtworzyć z zachowanego materiału, więc nie przypisujemy jej jako ustalonego faktu. Aktualny test regresyjny rozpoczyna natywny drag z rzeczywistego elementu HTML `draggable`, wybiera hit-testowane punkty źródła i celu oraz rejestruje zdarzenia przechwytywane na dokumencie. Test wymaga pełnej, uporządkowanej sekwencji `dragstart → dragenter → dragover → drop → dragend`; samo dojście kursora do celu nie wystarcza. Potwierdzony w Chromium przypadek retargetowania `drop` do nadrzędnego `.weekly-dispatch-resource` jest obsługiwany przez odczyt ostatniego dnia zapisanego podczas `dragenter`/`dragover` dla tego samego zasobu, przed geometrycznym fallbackiem. Nie zmieniono timeoutów, nie dodano skipów ani nie osłabiono scenariusza. Końcowy dowód runtime musi pochodzić z Chromium E2E na finalnym SHA bieżącego PR.

