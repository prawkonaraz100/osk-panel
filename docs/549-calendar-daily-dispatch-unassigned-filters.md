# 549. Kalendarz — filtrowanie dziennej kolejki braków przydziału

## Luka potwierdzona na main przed zmianą

Po PR #548 dzienna dyspozytornia wyświetlała wszystkie zaplanowane jazdy bez pełnego przydziału w sekcji „Wymaga przydziału”. Każda karta wskazywała brak instruktora i/lub pojazdu, lecz kolejka nie miała filtrów. Operator musiał ręcznie przeglądać każdą kartę, aby odnaleźć jazdy wymagające konkretnego zasobu.

Tygodniowa dyspozytornia ma już analogiczne filtry z PR #540, ale dzienna projekcja `dispatchUnassigned` była renderowana bezpośrednio, bez odpowiednika `weeklyDispatchUnassignedFiltered`.

## Zachowanie

- „Wszystkie” pokazuje wszystkie zaplanowane jazdy bez instruktora lub pojazdu.
- „Brak instruktora” pokazuje wyłącznie jazdy bez `instructor_id`.
- „Brak pojazdu” pokazuje wyłącznie jazdy bez `vehicle_id`.
- Jazda bez obu zasobów pojawia się w obu odpowiednich filtrach.
- Licznik pokazuje widoczne pozycje względem całej dziennej kolejki.
- Brak wyników filtra ma jawny komunikat statusu.
- Domyślny filtr to „Wszystkie”; przełączenie widoku/dnia nie zmienia źródłowej projekcji ani przydziałów.
- Karty, kolejność jazd, drag-and-drop i istniejący edytor pozostają bez zmian.

## Źródło i integralność

- Wyłącznie lokalne filtrowanie istniejącej autoryzowanej projekcji `GET /api/v1/calendar/events`.
- Filtrowanie nie wykonuje żądań API, zapisów, rezerwacji ani zmian resource claims.
- Bez nowych endpointów, migracji, persystencji, uprawnień, grantów, ról, flag i zmian tenant scope.
- Zapis przydziału nadal wymaga istniejącego edytora, preflight, If-Match i jawnego potwierdzenia.
- Bez automatycznego przydziału, SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, aktywacji CRM/OSK i zmian PKK/PWPW.
- CRM pozostaje **NIE WYDAWAĆ**; A17 **OPEN**; A21 **BLOCKED_EXTERNAL_EVIDENCE**.

## Testy akceptacyjne

- Chromium tworzy trzy formalne jazdy: brak instruktora, brak pojazdu i brak obu zasobów.
- Filtr „Wszystkie” pokazuje 3/3 pozycje.
- Filtr „Brak instruktora” pokazuje 2 pozycje, w tym jazdę bez obu zasobów, i ukrywa jazdę bez samego pojazdu.
- Filtr „Brak pojazdu” pokazuje 2 pozycje, w tym jazdę bez obu zasobów, i ukrywa jazdę bez samego instruktora.
- Powrót do „Wszystkie” przywraca pełne 3/3.
- Test potwierdza aria-pressed, liczniki, brak żądań i brak mutacji API.
- Istniejące testy jawnego zapisu, drag-and-drop, sortowania obciążenia, filtrów tygodniowych, tenant scope i A17 pozostają aktywne.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed squash-merge.
