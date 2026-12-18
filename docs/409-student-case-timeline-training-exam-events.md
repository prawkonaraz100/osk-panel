# 409. Oś sprawy kursanta — historia szkolenia i egzaminów

## Luka

Dotychczasowa oś sprawy prezentowała historię sprzedaży, zmiany kursu, finanse i formalne dokumenty. Brakowało w niej jednak zdarzeń wykonania szkolenia i podejść do egzaminów, przez co operator musiał przechodzić do osobnych paneli, aby odtworzyć ciągłość sprawy.

## Zakres

- Oś sprawy kursanta dodaje zdarzenia zaplanowania formalnej sesji, potwierdzenia obecności, zakończenia i anulowania zajęć.
- Dla egzaminów pokazuje utworzenie, rozpoczęcie, zakończenie, techniczne przerwanie i unieważnienie podejścia.
- Wynik (zdany/niezdany oraz wynik punktowy, jeśli występuje) jest dodawany wyłącznie przy odrębnym `exams.results.view`.
- Zdarzenia są odczytywane z istniejących rekordów `training_sessions`, `training_session_attendance`, `internal_exam_attempts` i `internal_exam_results`; nie powstaje drugi ledger ani nowe tabele.
- Każde zdarzenie zachowuje identyfikator kursu, kolejność i źródłowy czas zdarzenia. Oś nadal sortuje wszystkie działy chronologicznie.
- Dla zakresu `own` instruktor widzi wyłącznie własne sesje; dla pozostałych scope obowiązują dotychczasowe reguły organizacji lub przypisanych kursantów.
- Brak uprawnienia do jednego działu nie blokuje pozostałych działów i nie jest prezentowany jako zero zdarzeń lub zero salda.

## Granice

Tylko odczyt. Bez nowych uprawnień, grantów, ról, migracji, endpointów, zapisów, zmian historii finansowej, komunikacji, automatyzacji, płatności, płatnych dostawców, produkcji/demo, automatycznej aktywacji CRM/OSK i zmian PKK/PWPW. CRM pozostaje **NIE WYDAWAĆ**; A21 pozostaje `BLOCKED_EXTERNAL_EVIDENCE`.

## Weryfikacja

- PostgreSQL: zdarzenia szkolenia i podejść do egzaminów pojawiają się w osi wyłącznie w zakresie wybranego kursu i aktywnych uprawnień.
- PostgreSQL: cofnięcie `training_sessions.view` ukrywa zdarzenia szkolenia bez ukrywania egzaminów; cofnięcie `exams.view` ukrywa podejścia bez ukrywania szkolenia.
- PostgreSQL: brak `exams.results.view` nie ujawnia wyników egzaminu.
- Chromium: po zapisaniu obecności i zakończeniu jazdy oś sprawy pokazuje planowanie, obecność i zakończenie bez ujawniania dodatkowych danych.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się sukcesem na identycznym finalnym SHA przed merge.
