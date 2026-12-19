# 474. Kalendarz — indywidualne sesje teorii w widoku wspólnym

## Problem biura

Dotychczas wspólny kalendarz prezentował jazdy praktyczne, wydarzenia ogólne, ważne daty i sesje teorii grupowej. Indywidualne sesje teorii były dostępne w profilu kursanta, ale nie były widoczne na wspólnym grafiku. Dyspozytor nie mógł więc w jednym widoku ocenić zajętości instruktora i lokalizacji przez szkolenia teoretyczne.

## Funkcja

- Istniejące indywidualne sesje teorii pojawiają się w kalendarzu miesiąca, tygodnia, dnia i widokach zasobów.
- Nowy filtr „Sesje teorii indywidualnej” pozwala oddzielić je od jazd i teorii grupowej.
- Wpis pokazuje datę/godzinę, kursanta, instruktora, lokalizację, status i istniejącą nazwę, jeśli została zapisana.
- Otwarcie wpisu korzysta z istniejącego szczegółowego drawer sesji szkoleniowej; dla teorii zachowuje istniejące potwierdzanie obecności i zakończenie, bez udostępniania akcji edycji jazdy.
- Filtry kursanta, instruktora, pojazdu i lokalizacji oraz ograniczenia widoczności pozostają tenant-scoped.

## Granice i bezpieczeństwo

Projekcja jest tylko do odczytu. Źródłem prawdy są istniejące `training_sessions`, `course_enrollments` i opcjonalne `training_session_calendar_details`. Zapytanie łączy rekordy po `organization_id` i zachowuje zakresy `calendar.view` (organizacja, własny instruktor, przypisani kursanci/lokalizacje). Nie ujawnia kolekcji uczestników ani danych innych kursów/OSK. Operacje zapisu pozostają w istniejącym profilu kursanta i API sesji szkoleniowych.

Bez migracji, nowych endpointów, nowych uprawnień/grantów, powiadomień, integracji zewnętrznych, automatycznego planowania, produkcji/demo lub zmian PKK/PWPW. A17 pozostaje do niezależnego odbioru operatora; A21 `BLOCKED_EXTERNAL_EVIDENCE`; CRM **NIE WYDAWAĆ**.
