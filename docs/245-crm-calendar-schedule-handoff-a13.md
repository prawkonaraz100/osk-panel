# CRM A13 — jawny handoff do planowania grafiku jazd

**Status: PR #357 — weryfikacja CI w toku. CRM pozostaje NIE WYDAWAĆ.**

## Cel

Po jawnej konwersji leada do kursanta operator może przejść bezpośrednio z rekordu sprzedażowego do generatora propozycji grafiku jazd. Handoff przenosi wyłącznie identyfikator już powiązanego kursanta; kalendarz sam pobiera aktywne kursy w aktualnym kontekście organizacji.

## Przebieg operatora

1. Lead musi być jawnie skonwertowany i mieć `converted_student_id`.
2. Link „Zaplanuj jazdy” jest widoczny wyłącznie przy istniejącym powiązaniu kursanta i bieżącym uprawnieniu `training_sessions.create` w zakresie organizacji.
3. Link otwiera `/kalendarz?student={id}#driving-schedule-proposals`.
4. Generator ustawia wskazanego kursanta i pobiera jego aktywne kursy przez istniejący tenant-scoped endpoint. Jeżeli jest dokładnie jeden aktywny kurs, zostaje wstępnie wybrany; przy wielu kursach operator wybiera właściwy.
5. Operator wybiera instruktora, zakres i zasoby, generuje podgląd, sprawdza konflikty i dopiero osobno akceptuje wybrane propozycje.

## Granice bezpieczeństwa

- Query string nie jest źródłem autoryzacji. Odczyt kursów i preview nadal przechodzą przez istniejące uprawnienia, aktywne członkostwo i tenant-scoped API.
- Handoff nie tworzy kursu, jazdy, rezerwacji, slotu ani claimu.
- Sama nawigacja nie wywołuje komendy akceptacji. Zapis jazd wymaga osobnego, jawnego działania operatora i ponownej walidacji zasobów.
- Nowe uprawnienia nie są grantowane. `training_sessions.create` jest już istniejącym uprawnieniem; test browser nadaje je wyłącznie syntetycznemu właścicielowi.
- Brak SMS/e-mail/push, dostawców, kosztów zewnętrznych, produkcji, demo i zmian PKK/PWPW.

## Dowód

- Chromium: pełny syntetyczny przebieg A13 tworzy kurs, otwiera ponownie CRM, wybiera skonwertowany lead i przechodzi do generatora z poprawnym student ID oraz aktywnym course ID.
- Test sprawdza, że nawigacja nie zapisuje jazdy; generator pozostaje w trybie podglądu aż do jawnej akceptacji.
- Implementation CI i API Contract Gate wymagane na dokładnym finalnym SHA przed merge.
