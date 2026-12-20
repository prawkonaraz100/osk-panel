# CRM — bezpośrednie planowanie kolejnej jazdy z kolejki spraw kursantów

## Cel

Operator ma przejść z wiersza kolejki spraw kursantów bezpośrednio do istniejącego planera kolejnej jazdy, bez utraty kontekstu konkretnego kursanta i konkretnego aktywnego kursu.

## Przepływ operatora

1. Operator otwiera kolejkę spraw kursantów z CRM.
2. Przy wybranym wierszu uruchamia „Zaplanuj kolejną jazdę”.
3. Nawigacja otwiera `/kalendarz?schedule_student={student_id}&schedule_course={course_id}`.
4. Kalendarz potwierdza, że kursant należy do aktualnie załadowanej listy aktywnych kursantów. Istniejący `QuickNextLessonPanel` pobiera aktywne kursy z tenant-scoped API i wstępnie wybiera dokładnie wskazany kurs tylko wtedy, gdy nadal jest aktywny i należy do kursanta.
5. Operator wybiera zakres dat i czas trwania. Panel pokazuje propozycje po sprawdzeniu dostępności i konfliktów. Podgląd nie tworzy rezerwacji, claimów ani jazd.
6. Wybór terminu otwiera istniejący edytor jazdy z kursem, kursantem, instruktorem i pojazdem wypełnionymi z wybranej propozycji.
7. Edytor wykonuje istniejący serwerowy preflight. Zapis wymaga osobnego, jawnego kliknięcia operatora; backend ponownie waliduje kurs, zasoby i konflikty atomowo, zapisuje audyt i tworzy formalną jazdę.

## Bezpieczeństwo

- Query string przenosi kontekst, nigdy uprawnienia.
- Odczyt kursów, propozycje i preflight pozostają tenant-scoped i wymagają istniejących uprawnień.
- Brak nowych grantów; `training_sessions.create` pozostaje default-deny.
- Strefa czasowa pochodzi z organizacji OSK, nie z zegara ani strefy przeglądarki.
- Niedostępny preflight, brak zasobów lub brak aktywnego kursu muszą pozostać jawnym stanem błędu; nie wolno traktować nieznanej dostępności jako wolnego terminu.
- Brak automatycznego umawiania, automatycznego zapisu, SMS/e-mail/push, płatnych dostawców i zewnętrznych wywołań.

## Granice wydania

CRM pozostaje **NIE WYDAWAĆ**. Brak produkcji, demo, auto-aktywacji szkół i zmian PKK/PWPW. A17 pozostaje otwarte, A21 pozostaje `BLOCKED_EXTERNAL_EVIDENCE`.

## Weryfikacja

Chromium sprawdza bezpośrednie przejście z kolejki, zachowanie identyfikatora kursanta i dokładnego kursu oraz brak jakichkolwiek POST-ów planowania podczas samej nawigacji. Pełne Implementation CI i API Contract Gate muszą przejść na identycznym finalnym SHA.
