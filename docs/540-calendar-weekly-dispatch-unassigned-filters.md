# 540. Kalendarz — filtrowanie tygodniowej kolejki braków przydziału

## Luka potwierdzona na main po PR #539

Na `main` po scaleniu #539 tygodniowa dyspozytornia prezentowała wszystkie zaplanowane jazdy bez pełnego przydziału w jednej kolejce. Karty wskazywały brak instruktora lub pojazdu, ale operator nie mógł zawęzić kolejki do jednego rodzaju braku. Przy większej liczbie pozycji trzeba było ręcznie przeglądać każdą kartę, aby znaleźć jazdy wymagające konkretnego zasobu.

Dowód w kodzie bazowym: `weeklyDispatchUnassigned` wyliczało jedną listę braków, a sekcja `weekly-dispatch-queue` renderowała ją bez kontroli filtrowania. W PR #539 dodano przeciąganie kart, lecz nie dodano filtrowania.

## Zachowanie

- „Wszystkie” pokazuje zaplanowane jazdy bez instruktora lub pojazdu.
- „Brak instruktora” pokazuje wyłącznie jazdy, dla których `instructor_id` jest pusty.
- „Brak pojazdu” pokazuje wyłącznie jazdy, dla których `vehicle_id` jest pusty.
- Pozycja bez obu zasobów pojawia się w obu odpowiednich filtrach.
- Licznik pokazuje liczbę widocznych pozycji względem całej kolejki tygodnia.
- Pusty wynik filtra korzysta z istniejącego stanu pustej kolejki.
- Filtrowanie jest lokalne i nie wykonuje dodatkowych żądań ani zapisów.
- Przeciąganie, jawny edytor, filtry kalendarza i zakres tygodnia pozostają bez zmian.

## Bezpieczeństwo i granice

Wyłącznie prezentacja istniejącej autoryzowanej projekcji `GET /api/v1/calendar/events`. Bez nowych endpointów, migracji, persystencji, uprawnień, grantów, ról, auto-przydziału lub automatycznego zapisu. Brak zmian tenant scope, claims, wersjonowania, audytu i API Contract.

Bez produkcji/demo, automatycznej aktywacji funkcji dla OSK, płatności, płatnych dostawców, SMS/e-mail/push i zmian PKK/PWPW. CRM pozostaje **NIE WYDAWAĆ**; A17 **OPEN**; A21 **BLOCKED_EXTERNAL_EVIDENCE**.

## Testy akceptacyjne

- Chromium: filtr „Wszystkie” pokazuje całą kolejkę i ma `aria-pressed=true`.
- Chromium: filtr „Brak instruktora” nie pokazuje jazdy, która ma instruktora.
- Chromium: filtr „Brak pojazdu” pokazuje jazdę bez pojazdu.
- Chromium: licznik widocznych i wszystkich pozycji jest spójny.
- Chromium: powrót do „Wszystkie” przywraca pełną kolejkę.
- PostgreSQL/runtime, testy tenant isolation, przeciągania, jawnego zapisu i wersjonowania pozostają aktywne.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed merge.
