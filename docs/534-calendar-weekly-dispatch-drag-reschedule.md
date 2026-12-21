# 534. Kalendarz — przeciąganie jazd w tygodniowej dyspozytorni

## Luka potwierdzona w main przed zmianą

Tygodniowy warsztat dyspozytorski (CalendarWorkspace.vue, widok weekly-dispatch) prezentował jazdy jako przyciski otwierające szczegóły oraz osobne akcje „Edytuj / przypisz”. Nie miały atrybutu draggable, a komórki dni nie obsługiwały dragover/drop. W efekcie operator nie mógł przenieść zaplanowanej jazdy bezpośrednio w głównym tygodniowym pulpicie, mimo że analogiczny mechanizm istniał w tygodniowym planerze instruktora, planie pojazdów i siatce czasu.

Dowód w repo przed zmianą:
- resources/js/modules/CalendarTraining/CalendarWorkspace.vue: sekcje tygodniowej dyspozytorni w okolicach linii 3547–3788 miały przyciski .weekly-dispatch-lesson bez draggable i sekcje .weekly-dispatch-day bez obsługi drop.
- docs/495-calendar-weekly-dispatch-workbench.md: istniejące zachowanie przewidywało otwieranie edytora po kliknięciu i jawny zapis, bez opisanego przeciągania.
- tests/Browser/specs/resources-calendar.spec.js: test tygodniowej dyspozytorni weryfikował widoki, kolejkę, mobile i brak zapisów przy samym otwarciu, ale nie sprawdzał przeciągania jazdy między dniami w tym widoku.

## Zakres kompletnej funkcji

- Zaplanowana formalna jazda w perspektywie instruktora może być przeciągnięta do innego dnia tego samego instruktora.
- Ta sama jazda w perspektywie pojazdu może być przeciągnięta do innego dnia tego samego pojazdu.
- Upuszczenie wyłącznie otwiera istniejący edytor z przygotowaną datą i zachowuje lokalną godzinę, kursanta, kurs, instruktora, pojazd oraz lokalizację.
- Nie ma zapisu przy przeciąganiu. Operator jawnie potwierdza „Zapisz zmianę”.
- Zapis wykorzystuje istniejący PATCH treningowej sesji, If-Match i serwerową walidację konfliktów/tenant scope. Nie dodano alternatywnej ścieżki zapisu.
- Przyciski „Edytuj / przypisz” pozostają dostępne jako alternatywa klawiaturowa i dotykowa; drag-and-drop nie jest jedyną metodą.

## Testy akceptacyjne

Chromium weryfikuje przeciągnięcie jazdy z dnia na dzień w perspektywie instruktora, prefill daty i zachowanie zasobów, brak PATCH przed jawnym potwierdzeniem, zapis z If-Match v1 i ETag v2, przeciągnięcie tej samej jazdy z perspektywy pojazdu na kolejny dzień oraz drugi zapis z If-Match v2 i ETag v3.

Istniejące testy konfliktów, wersjonowania, tenant isolation, default-deny, widoków mobilnych i quick-create pozostają aktywne.

## Granice

Bez nowych endpointów, tabel, migracji, uprawnień, grantów, ról, automatycznego przydziału, automatycznego zapisu, rezerwacji i powiadomień. Bez SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, aktywacji CRM dla OSK i zmian PKK/PWPW.

CRM pozostaje NIE WYDAWAĆ; A17 pozostaje OPEN; A21 pozostaje BLOCKED_EXTERNAL_EVIDENCE.

Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed merge.