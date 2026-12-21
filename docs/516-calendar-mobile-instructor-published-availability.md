# 516. Kalendarz — opublikowane okna instruktora w mobilnej agendzie dnia

## Luka potwierdzona na main 7627dc0

Po PR #515 mobilna agenda instruktora pokazuje jego cykliczny grafik pracy i nieobecności przez `InstructorAvailabilityOverlay`, ale nie pokazuje opublikowanych okien dostępności. W tym samym `CalendarWorkspace.vue` mobilna agenda pojazdu już prezentuje opublikowane okna pobierane z istniejącego `GET /api/v1/availability-slots`. Oznacza to niespójność dwóch równoległych mobilnych perspektyw dyspozytora.

## Zachowanie

- W widoku instruktorów i mobilnym viewportcie agenda wybranego instruktora pokazuje wyłącznie opublikowane sloty `available` z przypisanym `instructor_id` dla wybranego dnia.
- Odczyt używa istniejącego endpointu i zakresu dat kalendarza; filtrowanie instruktora, lokalizacji i lokalnego dnia odbywa się w projekcji UI.
- Godziny są prezentowane w strefie IANA OSK, niezależnie od strefy przeglądarki.
- Zmiana dnia, widoku lub strefy unieważnia starsze żądanie; spóźniona odpowiedź nie nadpisuje nowszej projekcji.
- UI pokazuje ładowanie, błąd z ponowieniem i pusty wynik. Zmiana wybranego instruktora natychmiast izoluje widoczne sloty.
- Renderowane są wyłącznie godziny okna. UI nie ujawnia tożsamości kursanta ani identyfikatorów powiązanych rezerwacji.
- Widoczny komunikat wyjaśnia, że publikacja slotu nie gwarantuje braku konfliktu, a zapis jazdy nadal wymaga serwerowego preflightu.

## Bezpieczeństwo i granice

- Wyłącznie istniejący tenant-scoped `GET /api/v1/availability-slots` i istniejące zakresy `calendar.view`.
- Bez nowych endpointów, tabel, migracji, uprawnień, grantów, ról, feature flags, zapisów, rezerwacji, publikacji i automatycznego planowania.
- Nakładka nie autoryzuje ani nie blokuje zapisu jazdy; backendowy preflight i transakcyjne claims pozostają źródłem prawdy.
- Bez SMS/e-mail/push, płatnych dostawców, płatności, produkcji/demo, automatycznej aktywacji OSK i zmian PKK/PWPW.
- CRM pozostaje **NIE WYDAWAĆ**; A17 **OPEN**; A21 **BLOCKED_EXTERNAL_EVIDENCE**.

## Testy akceptacyjne

- Chromium 390 px tworzy dwa sloty z różnymi instruktorami i sprawdza widoczność tylko slotów wybranego instruktora.
- Test sprawdza konwersję UTC do czasu OSK przy innej strefie przeglądarki, zmianę instruktora, komunikat o braku gwarancji konfliktowej i brak danych kursanta.
- Zachowane są istniejące testy mobilnej agendy instruktora, mobilnej agendy pojazdu, publikacji slotów, tenant/scope, preflightu i zapisu.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed merge.
