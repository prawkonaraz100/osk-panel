# 541. Kalendarz — sortowanie obciążenia zasobów w tygodniowej dyspozytorni

## Luka i wartość operacyjna

Tygodniowa dyspozytornia pokazywała obciążenie każdego instruktora i pojazdu, ale zachowywała wyłącznie kolejność katalogową. Przy wielu zasobach operator musiał ręcznie porównywać liczbę jazd i sumę minut, aby znaleźć zasoby z wolniejszym lub największym obłożeniem. Utrudniało to równoważenie grafiku i szybkie rozpoznanie przeciążonych zasobów.

## Zachowanie

- Instruktorzy i pojazdy mają niezależne kontrolki kolejności.
- „Domyślna” zachowuje dotychczasową kolejność źródłową.
- „Najmniejsze obciążenie” sortuje rosnąco po minutach zaplanowanych jazd, następnie po liczbie jazd, a remisy rozstrzyga polska nazwa.
- „Największe obciążenie” sortuje malejąco po minutach i liczbie jazd, z polską nazwą jako stabilnym rozstrzygnięciem remisu.
- Obciążenie jest liczone wyłącznie z istniejącej, aktualnie przefiltrowanej projekcji tygodniowych zaplanowanych jazd.
- Sortowanie instruktorów nie zmienia kolejności pojazdów i odwrotnie.
- Kolejność jazd wewnątrz dnia, kolejka braków przydziału, filtry, zakres tygodnia i obsługa przeciągania pozostają bez zmian.

## Bezpieczeństwo i granice

Wyłącznie lokalne sortowanie projekcji już autoryzowanych przez kalendarz. Bez dodatkowych żądań, zapisów, rezerwacji, claims, migracji, endpointów, uprawnień, grantów ani automatycznego przydziału. Brak zmian tenant scope, wersjonowania, audytu i API Contract.

Bez produkcji/demo, automatycznej aktywacji OSK, płatności, płatnych dostawców, SMS/e-mail/push i zmian PKK/PWPW. CRM pozostaje **NIE WYDAWAĆ**; A17 **OPEN**; A21 **BLOCKED_EXTERNAL_EVIDENCE**.

## Testy akceptacyjne

- Chromium tworzy dwóch instruktorów i dwa pojazdy o nierównym obciążeniu.
- Domyślna kolejność zasobów pozostaje niezmieniona.
- Sortowanie rosnące i malejące daje oczekiwaną kolejność instruktorów.
- Sortowanie pojazdów działa niezależnie od instruktorów.
- Przywrócenie trybu domyślnego odtwarza kolejność źródłową.
- Wszystkie jazdy pozostają widoczne; nie występują żądania ani zapisy wywołane sortowaniem.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed merge.
