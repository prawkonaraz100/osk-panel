# 395. A40 — dostępność klawiaturowa edytora i przesuwania jazd

Status: implementacja w toku na gałęzi `fix/calendar-a40-keyboard-editor-accessibility`. CRM pozostaje **NIE WYDAWAĆ**; A21 pozostaje `BLOCKED_EXTERNAL_EVIDENCE`.

## Luka

Kalendarz miał już klawiaturową akcję „Edytuj / przesuń jazdę”, wersjonowany zapis If-Match oraz zarządzanie fokusem w części dialogów. Sam `CalendarLessonEditor` nie był jednak włączony do wspólnego cyklu modali: po otwarciu nie otrzymywał gwarantowanego fokusu, nie był objęty klawiaturową pętlą fokusu, a Escape nie zamykał go z przywróceniem fokusu do przycisku wywołującego.

## Zmiana

- `CalendarWorkspace` obejmuje otwarty `CalendarLessonEditor` wspólnym cyklem zarządzania fokusem.
- Po zakończeniu autorytatywnego odczytu bieżącej jazdy fokus przechodzi na pierwsze aktywne pole edytora.
- Dialog ma własny programowy cel fokusu na czas ładowania.
- Wszystkie aktywne przyciski, pola, linki i kontrolki z tabindex uczestniczą w pętli Tab/Shift+Tab; przycisk zamknięcia nie jest pomijany.
- Escape zamyka edytor bez zapisu i bez PATCH, czyści wyłącznie stan lokalnego celu drag/drop i przywraca fokus do dokładnie tego przycisku, który otworzył edytor.
- Drag-and-drop pozostaje opcjonalnym skrótem; istniejąca jawna akcja edycji/przesunięcia jest ścieżką klawiaturową.
- Nie zmieniono walidacji zasobów, tenant scope, autoryzacji, wersjonowania, If-Match, audytu ani API.

## Test akceptacyjny

Chromium tworzy syntetyczną jazdę, otwiera edytor z klawiatury przez Enter w tygodniowym planie instruktora, sprawdza fokus pierwszego pola, zawijanie fokusu przez Shift+Tab i Tab, Escape, przywrócenie fokusu do wywołującej akcji oraz brak żądania PATCH. Istniejące testy zapisu przesunięcia z If-Match pozostają bez zmian.

## Granice

Brak endpointów, migracji, uprawnień, grantów, automatycznej aktywacji CRM, zmian PKK/PWPW, powiadomień, SMS/e-mail/push, płatności, płatnych dostawców, wdrożeń produkcyjnych/demo. Nie oznacza zamknięcia A40: niezależna ręczna weryfikacja czytnika ekranu, kontrastu i operatora nadal pozostaje zewnętrznym warunkiem akceptacji.
