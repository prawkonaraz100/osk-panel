# 413. CRM — masowe przypisywanie instruktora prowadzącego z raportu postępów

## Problem operacyjny

Raport postępów pokazuje aktywne kursy, ich prowadzących, etap, zaliczone minuty, braki, ostatnią potwierdzoną obecność i następną jazdę. Zmiana prowadzącego jest jednak dostępna wyłącznie w edycji pojedynczego kursu. Przy przekazaniu kilku kursantów biuro musi otwierać każdy profil osobno.

## Zakres

- Raport postępów udostępnia zaznaczanie rekordów wyłącznie z aktualnie widocznej strony (maksymalnie 10 kursów).
- Operator z istniejącym `courses.edit` wybiera aktywnego instruktora i jawnie potwierdza liczbę wybranych kursów oraz cel przypisania.
- Każdy kurs jest aktualizowany osobnym istniejącym `PATCH /api/v1/course-enrollments/{courseId}` z body zawierającym wyłącznie `lead_instructor_id` oraz `If-Match: "v{version}"` z wersji zwróconej przez raport.
- Backend pozostaje źródłem prawdy dla aktywnego członkostwa, tenant/student scope, `courses.edit`, aktywności instruktora, wersji kursu i audytu.
- Operacje są wykonywane sekwencyjnie. Konflikt lub odmowa jednego kursu nie zatrzymuje pozostałych; UI raportuje sukcesy i rekordy wymagające ręcznej weryfikacji. Nie wykonuje automatycznych ponowień.
- Po zakończeniu raport jest ponownie pobierany, a zaznaczenie i stan potwierdzenia są czyszczone.
- Zmiana filtrów, strony lub ponowne pobranie raportu czyści zaznaczenie. Nie ma zaznaczania między stronami ani akcji dla ukrytych wyników.

## Bezpieczeństwo i niezmienniki

- Nie dodajemy endpointu, tabeli, migracji, uprawnienia, roli, automatycznego grantu ani aktywacji CRM.
- Meta UI ujawnia wyłącznie istnienie już przyznanego `courses.edit`; backend re-autoryzuje każde PATCH i ogranicza operację do dozwolonego kursu.
- Wybór celu ogranicza się do aktywnych instruktorów z bieżącej organizacji. Backend ponownie sprawdza typ i aktywność instruktora.
- Każdy kurs zachowuje własną wersję, optimistic concurrency i historię audytu. Nie zmieniamy lokalizacji, kategorii, PKK, finansów, wymagań, etapu, godzin, sesji ani danych kursanta.
- Brak operacji masowych poza aktualną stroną i brak automatycznych retry.

## Testy akceptacyjne

- PostgreSQL: projekcja raportu zawiera aktualną wersję kursu; istniejące aktualizacje zachowują odmowę dla obcego/nieaktywnego instruktora, tenant/student scope, permission i stale version.
- Chromium: utworzenie trzech kursów, zaznaczenie dwóch, jawne potwierdzenie, dwa odrębne PATCH z właściwym If-Match, zmiana wyłącznie dwóch prowadzących, trzeci kurs bez zmian.
- Chromium: po zmianie filtra i ponownym pobraniu raportu zaznaczenie jest puste; błędy pojedynczych kursów nie są automatycznie ponawiane.
- Pełne Implementation CI oraz API Contract Gate muszą przejść na identycznym finalnym SHA przed merge.

## Granice wydania

CRM pozostaje **NIE WYDAWAĆ**. A21 pozostaje `BLOCKED_EXTERNAL_EVIDENCE`. Bez automatycznej aktywacji OSK, auto-grantów, SMS/e-mail/push, płatnych dostawców, produkcji/demo, płatności i zmian PKK/PWPW.
