# 538. Kalendarz — opublikowana dostępność pojazdów w tygodniowej dyspozytorni

## Luka potwierdzona na main

Tygodniowa dyspozytornia pokazuje zapisane godziny pracy i nieobecności instruktorów, ale w perspektywie pojazdów pokazuje wyłącznie jazdy i metryki obciążenia. Ten sam kalendarz ma już read-only nakładkę opublikowanych okien pojazdu w osobnym planerze tygodniowym i mobilnej agendzie pojazdu. Operator musi zmieniać widok, aby porównać jazdy z opublikowaną dostępnością floty.

## Zachowanie

- Każdy pojazd w tygodniowej dyspozytorni pokazuje opublikowane sloty `available` dla każdego dnia tygodnia OSK.
- Używany jest istniejący tenant-scoped `GET /api/v1/availability-slots?from&to`; dane pobierane są raz dla aktywnego tygodnia, bez żądań per pojazd/dzień.
- Projekcja filtruje lokalnie aktywne pojazdy, status `available`, wybraną lokalizację i lokalny dzień OSK.
- Godziny są formatowane w strefie IANA organizacji niezależnie od strefy przeglądarki.
- Ładowanie, błąd z ponowieniem oraz brak opublikowanych okien mają jawne stany.
- Zmiana widoku, tygodnia lub strefy unieważnia starsze żądanie; spóźniona odpowiedź nie może nadpisać bieżącej projekcji.
- Widoczne są tylko godziny okien. UI nie renderuje tożsamości kursanta ani identyfikatorów rezerwacji.
- Mobilny przełącznik perspektywy pojazdów zachowuje tę samą projekcję i semantykę.

## Semantyka i bezpieczeństwo

- Status `available` oznacza opublikowany stan slotu, nie gwarantuje braku konfliktu z innym zasobem lub zajęciem.
- Nakładka jest tylko do odczytu. Nie rezerwuje, nie publikuje, nie tworzy claims i nie blokuje zapisu jazdy.
- Istniejący serwerowy preflight i transakcyjne claims pozostają jedyną podstawą decyzji o zapisie.
- Zachowane są istniejący tenant scope i `calendar.view`; bez nowych endpointów, tabel, migracji, uprawnień, grantów, ról, feature flags i auto-grantów.

## Testy akceptacyjne

- Chromium: slot pojazdu jest widoczny we właściwym dniu i z godziną OSK przy innej strefie przeglądarki.
- Chromium: slot `booked` i slot innego pojazdu nie są renderowane.
- Chromium: jawne stany ładowania, błędu/ponowienia i braku slotów; spóźnione odpowiedzi nie nadpisują nowego tygodnia.
- Chromium: mobile pokazuje nakładkę tylko w perspektywie pojazdów; brak tożsamości kursanta i brak zapisów.
- Istniejące testy slotów, preflightu, claims, tenant/scope oraz tygodniowej dyspozytorni pozostają aktywne.
- Pełne Implementation CI oraz API Contract Gate muszą przejść na identycznym finalnym SHA przed merge.

## Granice programu

Bez SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, automatycznej aktywacji funkcji dla OSK i zmian PKK/PWPW. CRM pozostaje **NIE WYDAWAĆ**; A17 **OPEN**; A21 **BLOCKED_EXTERNAL_EVIDENCE**.
