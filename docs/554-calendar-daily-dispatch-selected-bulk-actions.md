# 554. Kalendarz — operacje zbiorcze z zaznaczenia w dziennej dyspozytorni

## Luka potwierdzona na bazie main `82a35d6a15763c74c92adab4b11b8758c147fda3`

Dzienna dyspozytornia udostępniała zbiorcze zakończenie jazd z wyborem 2–20 pozycji. Zbiorcze przeplanowanie, zmiana zasobów i anulowanie istniały jako osobne panele uruchamiane z globalnego paska kalendarza; każdy panel zaczynał od własnej pustej selekcji i listy całego załadowanego okresu. Operator musiał ponownie odszukać jazdy i odtworzyć wybór, a ryzyko objęcia operacją innego dnia rosło wraz z rozmiarem okresu.

## Kompletny przepływ

- Operator wybiera 2–20 zaplanowanych jazd bezpośrednio w sekcji „Zakończ wiele jazd” dziennej dyspozytorni.
- To samo jawne zaznaczenie uruchamia jedną z trzech istniejących operacji: zbiorcza zmiana instruktora/pojazdu/lokalizacji, przeplanowanie albo anulowanie.
- Otwarty panel otrzymuje identyfikatory zaznaczonych jazd jako początkową selekcję i ogranicza listę do tego zbioru; nie może rozszerzyć operacji na pozostałe jazdy załadowanego tygodnia/miesiąca.
- Operator może odznaczyć pozycję w panelu, ale nie może dodać jazdy spoza dziennego wyboru.
- Istniejące podglądy konfliktów, jawne pomijanie, potwierdzenia, uzasadnienie anulowania, If-Match, Idempotency-Key, transakcje, claims, tenant/scope authorization i audyt pozostają bez zmian.
- Przycisk działania jest wyłączony poniżej dwóch zaznaczonych jazd lub powyżej limitu 20.
- Wybór sam w sobie nie wykonuje żądań mutujących ani nie zmienia obecności; zakończenie jazd nadal wymaga osobnego, jawnego wskazania obecności i potwierdzenia.

## Granice

Bez nowych endpointów, migracji, uprawnień, grantów, ról, automatycznego przydziału, automatycznego zapisu, SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, aktywacji funkcji dla OSK i zmian PKK/PWPW. Default-deny i istniejące uprawnienia pozostają bez zmian. CRM **NIE WYDAWAĆ**; A17 **OPEN**; A21 **BLOCKED_EXTERNAL_EVIDENCE**.

## Testy akceptacyjne

- Chromium tworzy trzy jazdy w jednym dniu, zaznacza dwie i otwiera kolejno panele zmiany zasobów, przeplanowania i anulowania.
- Każdy panel pokazuje dokładnie dwie pozycje, z obiema pozycjami wstępnie zaznaczonymi; trzecia jazda spoza wyboru nie jest dostępna.
- Test potwierdza, że samo otwieranie paneli nie zmienia statusu jazd ani nie wykonuje mutacji.
- Istniejące testy PostgreSQL, konfliktów, atomowości, idempotencji, If-Match, tenant scope, audytu, bulk completion i Chromium pozostają aktywne.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed squash-merge.
