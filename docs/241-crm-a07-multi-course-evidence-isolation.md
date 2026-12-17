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

## Rozszerzenie cyklu kursu i profilu wymagań

- Projekcja `GET /course-enrollments/{id}/requirements` zwraca kontekst przypisany do tego konkretnego kursu: zdana przed kursem teoria państwowa, referencja dowodu i posiadane wcześniej kategorie.
- Operator z `course_requirements.correct` może zmienić ten kontekst wyłącznie w wybranym aktywnym kursie. Serwer przelicza nową rewizję profilu w tej samej transakcji i zapisuje audyt/historię.
- UI szczegółów kursu ładuje i zapisuje kontekst po identyfikatorze wybranego `course_enrollment_id`; po odświeżeniu nie może przejąć danych kontekstu z kursu siostrzanego.
- Anulowanie i przywrócenie kursu są wersjonowanymi, idempotentnymi poleceniami. Zachowują ten sam kurs, jego profil wymagań, historię i powiązanie z osobą. Ponowienie tego samego klucza nie podnosi wersji drugi raz.
- Dla anulowanego kursu operator może jawnie wybrać „Ponów jako nowy kurs”. Formularz tworzy nowe `course_enrollment_id` dla tej samej osoby, wstępnie uzupełnia wyłącznie rodzaj, kategorię i prowadzącego; wymaga nowego PKK i daty. Nie kopiuje godzin, obecności, sesji, egzaminów, uznanych godzin zewnętrznych, dokumentów, salda, ceny ani historii. Nie reaktywuje ani nie modyfikuje starego enrollmentu.
- HTTP/PostgreSQL dowodzi, że nowe enrollment ma własny profil wymagań, świeży etap `unassigned`, zerowe kredyty i brak sesji/egzaminów/dokumentów; idempotent replay tworzenia zwraca ten sam nowy ID bez duplikatu.
- Chromium obejmuje anulowanie starego kursu, jawne otwarcie nowego formularza, kontrolę pustego PKK/zerowych godzin, zapis nowego kursu i odczyt obu enrollmentów.

## Granice

- `student_id` pozostaje wspólny, ale wszystkie dowody są przypisane do dokładnego `course_enrollment_id`.
- Bez nowych tabel, migracji, endpointów, uprawnień, grantów lub ról.
- Bez automatycznego łączenia kursów, przenoszenia godzin, wyników, sald lub dokumentów.
- CRM pozostaje NIE WYDAWAĆ; A21 pozostaje `BLOCKED_EXTERNAL_EVIDENCE`.
- Bez produkcji/demo, automatycznej aktywacji OSK, PKK/PWPW, komunikacji i dostawców.

## Testy odbiorowe
- `Tests\\Feature\\InternalExamCoreTest::test_a07_training_and_exam_evidence_never_bleeds_between_courses_of_the_same_student`
- `Tests\\Feature\\InternalExamCoreTest::test_a07_requirement_context_cancel_restore_and_idempotent_retries_stay_bound_to_one_course`
- `tests/Browser/specs/organization-student-course.spec.js` — A07 multi-course lifecycle/context + explicit fresh enrollment retry

Pierwszy zakres A07 dowodził izolacji godzin i egzaminów. Rozszerzenie kodowe dodaje course-scoped requirement context, wersjonowane anulowanie/przywrócenie i pełną ścieżkę UI/HTTP. A07 pozostaje częściowe do niezależnego odbioru operatora. Przywrócenie anulowanego enrollmentu i utworzenie nowego enrollmentu są rozdzielone, jawne i mają osobne identyfikatory.
