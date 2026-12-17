# 397. Kalendarz — mobilna agenda dnia pojazdu

## Problem operacyjny

Tygodniowy widok pojazdów jest użyteczny na szerokim ekranie, ale na wąskim viewportie operator nadal musiał przeglądać wiele kolumn i dni. Agenda mobilna była dostępna wyłącznie dla instruktora. Biuro nie miało równoważnego, szybkiego widoku jednego pojazdu na wybrany dzień, mimo że codzienna dyspozycja samochodów jest osobnym zadaniem operacyjnym.

## Zachowanie

- W widoku pojazdów na szerokości do 760 CSS px pojawia się agenda dnia z selektorem aktywnego pojazdu.
- Lista zawiera wyłącznie wydarzenia przypisane do wybranego pojazdu, w kolejności rozpoczęcia.
- Operator może przejść do poprzedniego/następnego dnia albo wrócić do dnia bieżącego według istniejącej strefy IANA OSK.
- Podsumowanie pokazuje liczbę jazd, zaplanowane i zakończone pozycje oraz czas pracy.
- Szczegóły jazdy otwierają istniejący panel. Zaplanowaną jazdę można edytować istniejącym przyciskiem, także z klawiatury.
- Zmiana pojazdu natychmiast izoluje listę i metryki; nie miesza jazd z innych samochodów.
- Na szerokim ekranie pozostaje dotychczasowy tygodniowy plan pojazdów z kolumnami i operacjami drag/drop.

## Źródła i bezpieczeństwo

Agenda jest wyłącznie projekcją istniejącego, autoryzowanego `GET /api/v1/calendar/events`. Nie dodaje endpointu, migracji, persystencji, rezerwacji ani automatycznego przydziału. Szczegóły i edycja używają istniejących endpointów, tenant scope, walidacji konfliktów, If-Match, idempotencji i audytu. Nie poszerza uprawnień ani zakresu widoczności pojazdów.

## Test akceptacyjny

Chromium tworzy dwa aktywne pojazdy i syntetyczne jazdy w różne dni. Test sprawdza:
- domyślną agendę pierwszego pojazdu i brak wpisów drugiego;
- zmianę selektora i izolację pojazdów;
- nawigację do kolejnego dnia i pojawienie się właściwej jazdy;
- widoczność i geometrię przycisku edycji w granicach viewportu;
- otwarcie edytora klawiszem Enter, fokus pierwszego pola, zamknięcie Escape i przywrócenie fokusu;
- brak poziomego overflow całej strony.

## Granice wydania

CRM pozostaje **NIE WYDAWAĆ**; A21 pozostaje `BLOCKED_EXTERNAL_EVIDENCE`. Bez produkcji/demo, automatycznej aktywacji CRM dla OSK, SMS/e-mail/push, płatności, płatnych dostawców i zmian PKK/PWPW.
