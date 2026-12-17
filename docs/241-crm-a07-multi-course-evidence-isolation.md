# A07 — izolacja dowodów między kursami jednej osoby

## Luka
Jedna osoba może mieć kilka aktywnych kursów, np. kategorii B i A. Wspólne `student_id` nie oznacza wspólnego przebiegu szkolenia. Każdy kurs ma własny profil wymagań, sesje, obecności, ledger godzin i historię egzaminów.

## Dowód w tej pozycji

- Tworzony jest jeden kursant i dwa aktywne `course_enrollments` dla różnych kategorii.
- Dla drugiego kursu zapisywane są ukończone zajęcia teorii i praktyki z potwierdzoną obecnością, a więc rzeczywiste kredyty w ledgerze.
- Dla drugiego kursu zapisywane są niezależne, niezmienne zaliczenia egzaminu teoretycznego i praktycznego.
- Odczyt godzin i ocena wymagań pierwszego kursu muszą nadal zwrócić zero minut oraz blokady godzin i obu egzaminów.
- Odczyt drugiego kursu musi pokazać wyłącznie jego własne minuty i egzaminy.
- Próba zakończenia pierwszego kursu z dowodami należącymi wyłącznie do drugiego musi zwrócić HTTP 409, bez zmiany etapu ani wersji pierwszego kursu.

## Granice

- `student_id` pozostaje wspólny, ale wszystkie dowody są przypisane do dokładnego `course_enrollment_id`.
- Bez nowych tabel, migracji, endpointów, uprawnień, grantów lub ról.
- Bez automatycznego łączenia kursów, przenoszenia godzin, wyników, sald lub dokumentów.
- CRM pozostaje NIE WYDAWAĆ; A21 pozostaje `BLOCKED_EXTERNAL_EVIDENCE`.
- Bez produkcji/demo, automatycznej aktywacji OSK, PKK/PWPW, komunikacji i dostawców.

## Test odbiorowy
`Tests\\Feature\\InternalExamCoreTest::test_a07_training_and_exam_evidence_never_bleeds_between_courses_of_the_same_student`

Wymagane dalsze pokrycie A07: zmiana profilu wymagań, archiwizacja i ponowienie kursu oraz pełny scenariusz UI/HTTP. Ten PR zamyka wyłącznie izolację godzin i egzaminów między dwoma aktywnymi kursami tej samej osoby.
