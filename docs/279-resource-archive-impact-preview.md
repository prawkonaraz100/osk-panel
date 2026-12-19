# 279. Podgląd wpływu archiwizacji instruktora i pojazdu na grafik

## Problem biura

Archiwizacja pracownika lub pojazdu odłącza zasób od bieżącego katalogu, ale zachowuje historię. Istniejące przyszłe jazdy i wydarzenia pozostają w grafiku. Dotychczas operator widział wyłącznie ogólne potwierdzenie archiwizacji, bez informacji, ile zaplanowanych pozycji nadal wskazuje na ten zasób.

## Dostarczone zachowanie

- Przed archiwizacją profilu instruktora UI odczytuje `GET /api/v1/staff/{staffId}/archive-impact`.
- Przed archiwizacją pojazdu UI odczytuje `GET /api/v1/vehicles/{vehicleId}/archive-impact`.
- Projekcja korzysta z kanonicznego `calendar_resource_claims`, czyli tego samego źródła zajętości, którego używa walidacja grafiku.
- Pokazuje liczbę przyszłych i trwających pozycji oraz maksymalnie 100 wpisów z typem i godzinami w strefie IANA OSK. UI prezentuje pierwszych osiem pozycji; odpowiedź oznacza skrócenie wyniku.
- Projekcja nie zwraca nazwisk, danych kontaktowych kursantów ani treści wydarzeń.
- Po potwierdzeniu wpływu operator wykonuje drugie, jawne potwierdzenie archiwizacji.
- Archiwizacja nadal zachowuje istniejące zachowanie: nie przenosi, nie anuluje ani nie usuwa zaplanowanych pozycji; nie zmienia historii ani przydziałów. Rozwiązanie kolizji pozostaje ręcznym działaniem w istniejącym grafiku.

## Bezpieczeństwo i spójność

- Tenant scope i uprawnienie `staff.archive` albo `vehicles.archive` są sprawdzane na każdym odczycie.
- Zakres obejmuje również trwające pozycje (`ends_at > as_of`), a wynik jest stabilnie sortowany po początku i ID.
- Limit 100 chroni panel przed nieograniczonym payloadem; `total` i `truncated` ujawniają, czy lista jest kompletna.
- Podgląd jest tylko odczytem i może się zestarzeć. Nie zastępuje walidacji przy zapisie ani nie obiecuje, że harmonogram nie zmieni się po podglądzie.
- Brak migracji, nowych uprawnień, automatycznego grantowania, komunikacji zewnętrznej, dostawców, produkcji/demo, aktywacji CRM/OSK i zmian PKK/PWPW.

## Testy akceptacyjne

- PostgreSQL/Feature: podgląd instruktora i pojazdu przez prawdziwe zapisy CalendarEventService i projekcję claimów.
- Feature: brak ujawnienia student_id, brak mutacji claimów i profilu, tenant isolation oraz wymagane uprawnienie.
- Chromium: przed archiwizacją pojawia się podgląd z liczbą, kategorią i godzinami; po potwierdzeniu archiwizacja zachowuje istniejącą zaplanowaną jazdę.
- Pełne Implementation CI oraz API Contract Gate na dokładnie tym samym finalnym SHA.


## Follow-up — fail-closed archive precondition (PR #479)

The preview remains read-only. The domain services recheck the same future/ongoing claim boundary inside the archive transaction after locking the organization and resource. If any claim remains, archive returns HTTP 409 before staff membership unlink/suspension or resource mutation. The UI shows the number of remaining assignments and requires the office to reschedule or cancel them first. No claim is automatically moved or cancelled, and history is preserved.
