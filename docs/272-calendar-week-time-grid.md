# 272. Kalendarz — tygodniowa siatka osi czasu

## Cel

Biuro widzi siedem dni tygodnia równolegle na osi czasu. Pozwala to porównać obciążenie jazdami, kolejność i nakładanie wpisów w całym tygodniu bez otwierania każdego dnia osobno.

## Zachowanie

- Nowy widok „Tydzień · oś” pokazuje siedem kolumn lokalnych dni tygodnia, z osią czasu dla każdego dnia.
- Każda kolumna wyznacza granice lokalnego dnia w IANA timezone organizacji; długość doby wynika z rzeczywistego czasu i może wynosić 23, 24 lub 25 godzin.
- Etykiety co 30 minut pochodzą z rzeczywistych instants. Powtórzone godziny DST są oznaczane offsetem i nie można ich wybrać jako niejednoznacznego czasu rozpoczęcia.
- Jazdy i wydarzenia zachowują geometrię czasu trwania; nakładające się wpisy wykorzystują istniejące deterministyczne tory osi dnia.
- Wpisy formalnych jazd otwierają istniejący drawer szczegółów. Kliknięcie wolnego slotu otwiera istniejący formularz z datą i godziną lokalną wybranego dnia.
- Zaplanowaną formalną jazdę można przeciągnąć bezpośrednio na wybrany slot osi czasu (data i godzina lokalna); upuszczenie otwiera istniejący edytor z przygotowaną zmianą, a zapis wymaga jawnego potwierdzenia i istniejącej kontroli wersji/kolizji po stronie serwera.
- Każda kolumna przewija się pionowo niezależnie, a cały tydzień poziomo; szerokość siatki nie powoduje poziomego overflow całej strony.
- Widok korzysta z istniejącej projekcji wydarzeń, filtrów i uprawnień. Nie dodaje zapytań API, nie zapisuje zmian ani nie tworzy rezerwacji.

## Granice

- Bez nowych endpointów, migracji, uprawnień, automatycznego przesuwania, SMS/e-mail/push, płatnych dostawców, zmian PKK/PWPW, produkcji/demo ani aktywacji CRM/OSK.
- CRM pozostaje NIE WYDAWAĆ; A21 pozostaje BLOCKED_EXTERNAL_EVIDENCE.

## Akceptacja

- Unit: ponowne użycie testów osi dnia dla DST, kolizji i geometrii.
- Chromium: siedem kolumn, wydarzenie w prawidłowym dniu i przedziale, otwarcie szczegółów jazdy, prefill daty/godziny wolnego slotu.
- Pełne Implementation CI oraz API Contract Gate na dokładnym finalnym SHA.
