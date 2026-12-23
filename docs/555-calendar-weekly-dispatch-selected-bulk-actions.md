# 555. Kalendarz — operacje zbiorcze z zaznaczenia w tygodniowej dyspozytorni

## Luka potwierdzona na bazie main `e1a99ed33b2ea45bd5e6973929ed0c7d69bb2eb0`

Po PR #554 dzienna dyspozytornia pozwalała wybrać 2–20 zaplanowanych jazd i otworzyć istniejące panele zmiany zasobów, przeplanowania lub anulowania z ograniczeniem do dokładnego wyboru. Tygodniowy warsztat dyspozytorski prezentował te same formalne jazdy w siedmiu dniach, w dwóch perspektywach zasobów, ale nie oferował selekcji ani akcji zbiorczych. Operator planujący kilka dni musiał zmieniać widok i odtwarzać wybór.

Dowód w kodzie bazowym:
- `CalendarWorkspace.vue` zawierał `weeklyDispatchLessons` i oba tygodniowe pasy zasobów, ale nie miał tygodniowej selekcji ani przycisków operacji zbiorczych.
- Tylko sekcja `dispatch-bulk-completion` (dzienna dyspozytornia) zawierała checkboxy i akcje zbiorcze.
- Istniejące panele zbiorcze obsługiwały już `initial-selected-ids` i `selection-scope-ids`, wprowadzone w #554; można je ponownie wykorzystać bez zmian API.

## Kompletny przepływ

- Operator wybiera 2–20 zaplanowanych formalnych jazd bezpośrednio w pasach instruktorów lub pojazdów tygodniowej dyspozytorni.
- Ta sama jazda pojawia się w obu perspektywach zasobów, ale obie kontrolki checkbox współdzielą jeden identyfikator i jeden stan zaznaczenia; wybór tej samej jazdy w obu perspektywach nie podwaja licznika.
- Osobny pasek tygodniowych operacji pokazuje liczbę wybranych jazd i umożliwia zmianę zasobów, przeplanowanie albo anulowanie.
- Otwarty panel otrzymuje dokładne ID zaznaczonych jazd tygodnia i ogranicza dostępne pozycje wyłącznie do tego zbioru. Można odznaczyć pozycję, ale nie można dodać jazdy spoza zakresu.
- Wybór jest czyszczony, gdy zmienia się zawartość filtrowanej projekcji tygodnia; zapobiega to przenoszeniu starego zaznaczenia do innego tygodnia lub zestawu filtrów.
- Przycisk operacji jest aktywny tylko dla 2–20 aktualnie wybranych zaplanowanych jazd.
- Samo zaznaczenie i otwarcie panelu nie wykonuje mutacji ani nie zmienia jazd.

## Integralność i granice

- Wykorzystywana jest istniejąca autoryzowana projekcja tygodniowa `GET /api/v1/calendar/events` oraz istniejące panele zbiorcze.
- Bez nowych endpointów, migracji, persystencji, uprawnień, grantów, ról, automatycznego przydziału lub automatycznego zapisu.
- Istniejące preflighty konfliktów, jawne potwierdzenia, uzasadnienia anulowania, If-Match, Idempotency-Key, transakcje, resource claims, tenant/scope authorization i audyt pozostają bez zmian.
- Bez SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, automatycznej aktywacji funkcji dla OSK i zmian PKK/PWPW.
- CRM pozostaje **NIE WYDAWAĆ**; A17 **OPEN**; A21 **BLOCKED_EXTERNAL_EVIDENCE**; default-deny bez zmian.

## Testy akceptacyjne

- Chromium tworzy trzy jazdy w jednym tygodniu, zaznacza dwie i sprawdza synchronizację checkboxów w perspektywie instruktora i pojazdu.
- Zaznaczenie tej samej jazdy w obu perspektywach liczy ją tylko raz; trzecia jazda pozostaje poza wyborem.
- Każdy z trzech paneli pokazuje dokładnie dwie wstępnie zaznaczone jazdy i nie pokazuje trzeciej.
- Test potwierdza brak mutacji i niezmieniony status wszystkich jazd po samym otwarciu paneli; wyczyszczenie selekcji blokuje akcje.
- Zachowane są istniejące testy dziennej dyspozytorni, tygodniowych filtrów, drag-and-drop, jawnego zapisu, PostgreSQL, konfliktów, atomowości, idempotencji, If-Match, tenant scope i audytu.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed squash-merge.
