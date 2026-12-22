# 548. Kalendarz — sortowanie obciążenia zasobów w dziennej dyspozytorni

## Luka potwierdzona na main przed zmianą

Tygodniowa dyspozytornia pozwalała niezależnie sortować instruktorów i pojazdy według minut i liczby zaplanowanych jazd. Dzienna dyspozytornia zachowywała wyłącznie kolejność katalogową: `dispatchInstructorRows` mapowało `activeStaff`, a `dispatchVehicleRows` mapowało `activeVehicles`. W nagłówkach grup nie było kontrolek sortowania.

Przy kilku instruktorach i pojazdach operator musiał ręcznie porównywać liczniki i karty, aby znaleźć zasoby najmniej lub najbardziej obciążone w wybranym dniu.

## Zachowanie

- Instruktorzy i pojazdy mają niezależne, natywne kontrolki kolejności.
- Tryb „Domyślna” zachowuje dotychczasową kolejność katalogową.
- „Najmniejsze obciążenie” sortuje rosnąco po minutach zaplanowanych jazd, następnie po liczbie jazd, a remisy rozstrzyga polska nazwa.
- „Największe obciążenie” sortuje malejąco po minutach i liczbie jazd, z polską nazwą jako stabilnym rozstrzygnięciem remisu.
- Obciążenie jest liczone wyłącznie z istniejącej projekcji formalnych jazd o statusie planned/scheduled/booked/booked_unformalized dla wybranego dnia.
- Liczniki i dostępne karty nadal pokazują pełną bieżącą projekcję zasobu; sortowanie nie zmienia kolejności jazd wewnątrz pasa.
- Sortowanie instruktorów nie zmienia kolejności pojazdów i odwrotnie.
- Filtry zasobów, dzień, kolejka braków przydziału, mobilne przełączanie perspektywy, drag-and-drop i jawny edytor pozostają bez zmian.

## Źródło i integralność

- Wyłącznie już pobrana, autoryzowana projekcja `GET /api/v1/calendar/events` i lokalne dane zasobów.
- Sortowanie jest prezentacyjne i nie wykonuje dodatkowych żądań, zapisów, rezerwacji ani zmian resource claims.
- Nie dodaje endpointów, migracji, uprawnień, grantów, ról, feature flags, persystencji ani nowych danych.
- Zachowane są istniejące tenant scope, filtry, If-Match, serwerowy preflight i jawne potwierdzenie edycji.
- Bez automatycznego przydzielania, SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, automatycznej aktywacji OSK/CRM i zmian PKK/PWPW.
- CRM pozostaje **NIE WYDAWAĆ**; A17 pozostaje **OPEN**; A21 pozostaje **BLOCKED_EXTERNAL_EVIDENCE**.

## Testy akceptacyjne

- Chromium tworzy dwie pary zasobów z rozbieżnym obciążeniem dziennym: jeden instruktor/pojazd ma jedną dłuższą jazdę, drugi ma dwie krótsze jazdy.
- Chromium weryfikuje domyślną kolejność, niezależne sortowanie rosnące i malejące instruktorów oraz pojazdów, a także przywrócenie kolejności domyślnej.
- Sortowanie jednego rodzaju zasobu nie zmienia kolejności drugiego.
- Wszystkie jazdy pozostają widoczne, liczniki pasów odpowiadają rzeczywistym pozycjom, a kolejność jazd wewnątrz pasa pozostaje chronologiczna.
- Sortowanie nie wykonuje dodatkowego GET ani żadnej mutacji API.
- Istniejące testy mobilnego przełączania perspektywy, drag-and-drop, jawnego zapisu, obciążenia tygodniowego, filtrów i tenant scope pozostają aktywne.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed squash-merge.
