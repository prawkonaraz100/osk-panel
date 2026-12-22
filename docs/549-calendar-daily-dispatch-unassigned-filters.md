# 549. Kalendarz — filtrowanie dziennej kolejki braków przydziału

## Luka potwierdzona na main przed zmianą

Po PR #548 dzienna dyspozytornia wyświetlała wszystkie zaplanowane jazdy bez pełnego przydziału w sekcji „Wymaga przydziału”, lecz kolejka nie miała filtrów. Operator musiał ręcznie przeglądać każdą kartę, aby odnaleźć jazdy wymagające konkretnego zasobu.

Tygodniowa dyspozytornia ma już analogiczne filtry z PR #540, ale dzienna projekcja `dispatchUnassigned` była renderowana bezpośrednio, bez odpowiednika `weeklyDispatchUnassignedFiltered`.

## Zachowanie

- „Wszystkie” pokazuje wszystkie zaplanowane jazdy bez instruktora lub pojazdu.
- „Brak instruktora” pokazuje pozycje bez `instructor_id` w otrzymanej projekcji.
- „Brak pojazdu” pokazuje pozycje bez `vehicle_id`.
- Obecny model formalnych jazd nie dopuszcza jazdy bez instruktora: `training_sessions.instructor_id` ma ograniczenie `NOT NULL`, a `POST /api/v1/calendar/driving-lessons` wymaga niepustego `instructor_id`. Filtr instruktora pozostaje zdefiniowany dla zgodności z semantyką projekcji, ale dla obecnych formalnych jazd ma pusty wynik.
- Licznik pokazuje widoczne pozycje względem całej dziennej kolejki; pusty wynik ma jawny komunikat statusu.
- Domyślny filtr to „Wszystkie”; przełączenie filtra nie zmienia źródłowej projekcji ani przydziałów.
- Karty, kolejność jazd, drag-and-drop i istniejący edytor pozostają bez zmian.

## Źródło i integralność

- Wyłącznie lokalne filtrowanie istniejącej autoryzowanej projekcji `GET /api/v1/calendar/events`.
- Filtrowanie nie wykonuje żądań API, zapisów, rezerwacji ani zmian resource claims.
- Walidacja tworzenia formalnej jazdy i ograniczenie bazy danych pozostają bez zmian.
- Bez nowych endpointów, migracji, persystencji, uprawnień, grantów, ról, flag i zmian tenant scope.
- Zapis przydziału nadal wymaga istniejącego edytora, preflight, If-Match i jawnego potwierdzenia.
- Bez automatycznego przydziału, SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, aktywacji CRM/OSK i zmian PKK/PWPW.
- CRM pozostaje **NIE WYDAWAĆ**; A17 **OPEN**; A21 **BLOCKED_EXTERNAL_EVIDENCE**.

## Testy akceptacyjne

- Chromium tworzy formalną jazdę bez pojazdu.
- Próba utworzenia formalnej jazdy z `instructor_id: null` kończy się HTTP 422 i komunikatem walidacji `The instructor id field is required.`.
- Filtr „Wszystkie” pokazuje 1/1 pozycję; „Brak instruktora” pokazuje jawny pusty stan 0/1; „Brak pojazdu” pokazuje 1/1.
- Powrót do „Wszystkie” przywraca pełne 1/1.
- Test potwierdza `aria-pressed`, liczniki, status pustego wyniku oraz brak żądań i mutacji API podczas filtrowania.
- Istniejące testy jawnego zapisu, drag-and-drop, sortowania obciążenia, filtrów tygodniowych, tenant scope i A17 pozostają aktywne.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed squash-merge.
