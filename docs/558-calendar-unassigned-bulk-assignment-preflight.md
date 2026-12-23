# 558. Kalendarz — podgląd konfliktów przed zbiorczym przydziałem jazd

## Luka operacyjna

Widok „Do przydzielenia” pozwalał wskazać 2–20 jazd, dobrać instruktora i pojazd osobno dla każdej pozycji, a następnie wykonać atomowy zapis. Operator nie widział jednak wyników dostępności przed zatwierdzeniem. Konflikt zasobu, nieobecność instruktora lub blokada dokumentów ujawniały się dopiero po odrzuceniu całego pakietu przez zapis.

## Zmiana

- Po wybraniu co najmniej dwóch jazd i uzupełnieniu zasobów dla każdej pozycji panel automatycznie wykonuje osobny podgląd dostępności.
- Dla każdej jazdy widoczny jest stan: oczekiwanie, dostępna, konflikt/blokada lub błąd sprawdzenia.
- Podgląd wykorzystuje istniejący endpoint `POST /api/v1/calendar/driving-lessons/{id}/reschedule-preflight`, sprawdzając konflikty roszczeń zasobów, nieobecność instruktora i wymagane dokumenty.
- Zapis jest zablokowany, jeśli choć jedna wybrana jazda ma konflikt, blokadę, błąd lub nieukończony podgląd.
- Zmiana zaznaczenia, instruktora lub pojazdu uruchamia nowy podgląd. Odpowiedzi ze starszych żądań są ignorowane.
- Po udanym podglądzie operator nadal musi jawnie potwierdzić pakiet. Istniejące atomowe polecenie bulk-assign ponownie waliduje wszystkie wersje i roszczenia.

## Integralność i granice

Podgląd nie rezerwuje zasobów i niczego nie zapisuje. Bez nowych endpointów, migracji, uprawnień, grantów i trwałej persystencji. Zachowane są istniejące tenant scope, wersjonowanie, Idempotency-Key, transakcyjna atomowość i serwerowa kontrola konfliktów. Bez auto-przydziału, SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, aktywacji CRM/OSK i zmian PKK/PWPW.

CRM pozostaje **NIE WYDAWAĆ**; A17 **OPEN**; A21 **BLOCKED_EXTERNAL_EVIDENCE**; default-deny bez zmian.

## Testy akceptacyjne

- Chromium: dwie jazdy, jawny dobór zasobów, dwa podglądy dostępności zakończone sukcesem, jawne potwierdzenie i atomowy zapis dokładnie dwóch jazd.
- Chromium: konflikt jednego zasobu blokuje cały pakiet; pozycja bez konfliktu pozostaje oznaczona jako dostępna; polecenie bulk-assign nie jest wysyłane.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed merge.


## Korekta regresji testu konfliktu — 2026-12-23

### Dowód nieudanego przebiegu

- PR #558, poprzedni head: c4374bfd0f0e22a0e0072db19a24d7edb4fc289e.
- Implementation CI run 51251921457: jedyny nieudany job to browser-e2e (2) / 158313318412; pozostałe joby zakończyły się SUCCESS, a release-artifact był SKIPPED.
- Test: calendar unassigned bulk assignment blocks the whole batch when any selected resource preview conflicts, resources-calendar.spec.js:5691.
- Przygotowanie blokera (linia 4414) otrzymało CALENDAR_RESOURCE_CONFLICT: Student is already occupied in the requested time range. Odpowiedź nie powstała podczas podglądu konfliktu; serwer odrzucił wcześniejsze utworzenie jazdy.

### Przyczyna źródłowa

Scenariusz tworzył jazdę docelową i jazdę-bloker w tym samym przedziale czasu, przypisując obie do tego samego course_enrollment_id (fixture.courseId). Zmiana instruktora w blokerze izolowała konflikt instruktora, ale nie konflikt kursanta: obie jazdy nadal dotyczyły tej samej osoby. Reguła domenowa poprawnie odrzucała drugą jazdę jako nakładającą się w czasie. To nie był wyścig ani flake — dane testowe naruszały niezmiennik zajętości kursanta, zanim test dotarł do podglądu zasobu pojazdu.

### Naprawa deterministyczna

Test tworzy teraz drugiego kursanta/kurs (calendarFixture(..., true)) i przypisuje jazdę-bloker do fixture.other.courseId. Bloker nadal używa tego samego pojazdu i tego samego przedziału czasu co jazda docelowa, ale innego instruktora i innego kursanta. Dzięki temu jedynym zamierzonym konfliktem pomiędzy tymi jazdami jest pojazd; właściwy preflight musi wykryć konflikt zasobu i zablokować cały batch. Nie zmieniono walidacji produkcyjnej, nie osłabiono asercji ani testów.


## Druga korekta regresji Chromium — 2026-12-23

### Dowód nieudanego przebiegu na head 7833fdfa29a5c62026bdb3cff265fd648beafe65

- Implementation CI run 51254339844, job browser-e2e (2) / 158321206623: 1 failed, 75 passed; pozostałe joby wymagane zakończyły się SUCCESS, API Contract Gate 51254339543 był SUCCESS na tym samym SHA.
- Test: calendar unassigned bulk assignment blocks the whole batch when any selected resource preview conflicts.
- Dokładny błąd: Test timeout of 45000ms exceeded; page.waitForResponse nie otrzymał GET /api/v1/calendar/events, wskazany w resources-calendar.spec.js:4429.
- Artefakt Playwright error-context.md pokazuje, że strona w chwili awarii była na widoku Pracownicy, z wpisem utworzonego instruktora unassigned-conflict-other.
- Log Laravel potwierdza, że endpoint /api/v1/calendar/events działał i zwracał HTTP 200 w trakcie fixture setup; nie ma dowodu awarii endpointu.

### Przyczyna źródłowa

Scenariusz startuje na /kalendarz (calendarFixture), ale później tworzy dodatkowego instruktora przez helper createInstructor. Ten helper jawnie wykonuje page.goto('/pracownicy') i pozostawia przeglądarkę na stronie Pracownicy. Test wykonywał następnie page.reload() i oczekiwał GET /api/v1/calendar/events. Reload odświeżał jednak /pracownicy, który nie pobiera zdarzeń kalendarza; dlatego oczekiwane żądanie nigdy nie następowało. To deterministyczny błąd przepływu nawigacji w scenariuszu, nie timeout endpointu, problem backendu ani race.

### Naprawa deterministyczna

W tym teście page.reload() zastąpiono jawnym page.goto('/kalendarz'), a waiter na GET /api/v1/calendar/events nadal jest rejestrowany przed nawigacją. Dzięki temu strona przechodzi z widoku Pracownicy do właściwego kalendarza, wykonuje rzeczywisty fetch danych, a dalsze asercje testują kolejkę i preflight. Bez zmian limitu czasu, bez modyfikacji produkcyjnej walidacji, bez usuwania lub osłabiania testów.
