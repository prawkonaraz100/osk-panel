# 557. Kalendarz — jawne zbiorcze zakończenie jazd z tygodniowej dyspozytorni

## Luka potwierdzona na bazie main `f6b5d1407d97494e2d6594f8568200ef51eb3cff`

Tygodniowa dyspozytornia pozwalała zaznaczyć 2–20 zaplanowanych jazd i uruchomić zbiorczą zmianę zasobów, przeplanowanie lub anulowanie. Zbiorcze zakończenie jazd z jawnym rozliczeniem obecności było dostępne wyłącznie w dyspozytorni dnia. Operator rozliczający kilka dni tego samego tygodnia musiał zmieniać widok i odtwarzać selekcję.

## Zmiana

- Tygodniowe zaznaczenie jazd w perspektywie instruktora lub pojazdu udostępnia także jawne rozliczenie obecności i zbiorcze zakończenie.
- Lustrzane karty współdzielą `source_id`; ta sama jazda jest liczona tylko raz.
- Każda zaznaczona jazda wymaga osobnego wyboru `Obecny` albo `Nieobecny`. Pusta wartość blokuje potwierdzenie.
- Podgląd i potwierdzenie pokazują dokładną liczbę wybranych jazd; żądanie używa istniejącego polecenia `POST /api/v1/calendar/driving-lessons/bulk-complete`.
- Po sukcesie selekcja, obecność i potwierdzenie są czyszczone. Jazdy spoza zaznaczenia pozostają nietknięte.

## Integralność i granice

Bez nowych endpointów, migracji, uprawnień, grantów, persystencji ani automatycznego rozliczania obecności. Zachowane są istniejące wersjonowanie, Idempotency-Key, transakcyjna atomowość, audyt, zwalnianie zasobów oraz naliczanie godzin wyłącznie dla obecnych kursantów. Bez SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, aktywacji CRM/OSK i zmian PKK/PWPW.

CRM pozostaje **NIE WYDAWAĆ**; A17 **OPEN**; A21 **BLOCKED_EXTERNAL_EVIDENCE**; default-deny bez zmian.

## Test akceptacyjny

Chromium tworzy trzy jazdy, wybiera dwie w tygodniowej dyspozytorni, jawnie oznacza jedną jako obecną i drugą jako nieobecną, zatwierdza istniejące polecenie i weryfikuje: dokładnie dwie jazdy zakończone, trzecia nadal zaplanowana, naliczenie godzin tylko dla obecnej jazdy, Idempotency-Key oraz brak wywołań PKK/PWPW.

Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed squash-merge.
