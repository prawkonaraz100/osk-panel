# A06 — ochrona formalnej tożsamości kursanta przy edycji profilu

Status: implementacja i regresje kodowe; CRM nadal NIE WYDAWAĆ.

## Zakres

- Edycja telefonu, e-maila, nazwiska lub lokalizacji nie może niejawnie czyścić daty urodzenia.
- PESEL pozostaje przechowywany wyłącznie w postaci szyfrowanej i HMAC lookup; API/UI zwracają wyłącznie maskę.
- Puste pole PESEL podczas edycji oznacza zachowanie istniejącego numeru. Nowy numer wymaga jawnego wpisania.
- Przejście PESEL → brak PESEL wymaga jawnego zaznaczenia i daty urodzenia; przejście brak PESEL → PESEL wymaga jawnego podania numeru.
- Zmiana profilu nie tworzy nowego kursanta, nie przenosi ani nie usuwa kursów i nie zmienia PKK, godzin, egzaminów, finansów ani dostępu do nauki.
- Obowiązują istniejące uprawnienia `students.edit`, tenant/scope checks, If-Match i atomowy audit/outbox. Nie dodano grantów.

## Naprawa

Formularz wysyła `birth_date` wyłącznie dla gałęzi „brak PESEL”. Przy edycji osoby z PESEL pole pozostaje pominięte, jeśli operator nie przełącza jawnie gałęzi formalnej. Ekran informuje, że zapisany PESEL jest zamaskowany i puste pole zachowuje wartość.

## Dowody

- PostgreSQL: przejście PESEL → brak PESEL → PESEL, zachowanie daty urodzenia, maskowanie, brak ujawnienia PESEL w audycie oraz zachowanie tego samego powiązania kursu.
- Chromium: edycja przez interfejs, kontrola payloadu PATCH (brak `birth_date` przy zwykłej edycji), obie gałęzie PESEL, ponowny odczyt kursu.
- Pełne Implementation CI i API Contract Gate wymagane na finalnym SHA PR przed scaleniem.

## Granice

To nie jest odbiór całego A06 ani zgoda na wydanie CRM. Nadal wymagane są niezależne dowody pozostałych kryteriów profilu, ręczny odbiór operatora i blokady z A21. Brak wdrożenia produkcyjnego/demo i brak aktywacji OSK.

## A06 — kontakt i oddział profilu (PR #442)

- Zmiana telefonu, e-maila i domyślnego oddziału pozostaje zmianą profilu tej samej osoby; e-mail przechodzi walidację i normalizację do małych liter.
- Lokalizacja kursanta musi być aktywna i należeć do tej samej organizacji. Obca lub zarchiwizowana lokalizacja jest odrzucana bez zmiany wersji, audytu ani częściowego zapisu.
- Zmiana domyślnego oddziału kursanta nie przepisuje lokalizacji istniejącego kursu. Kurs zachowuje własne `course_enrollments.location_id`.
- PostgreSQL sprawdza poprawny zapis, nieprawidłowy e-mail, obcy i zarchiwizowany oddział, brak częściowych zapisów oraz zachowanie powiązania kursu.
- Chromium sprawdza edycję kontaktu i oddziału przez profil, payload PATCH bez `birth_date` i niezmienność oddziału istniejącego kursu.

Testy: `StudentsCoursesCoreTest::test_a06_profile_contact_and_branch_changes_preserve_course_location_and_reject_invalid_targets` oraz scenariusz A06 w `tests/Browser/specs/organization-student-course.spec.js`.

To rozszerzenie dowodów kodowych A06. Status A06 pozostaje częściowy do niezależnego odbioru operatora i pełnego przeglądu formalnego profilu; nie jest zgodą na wydanie CRM.