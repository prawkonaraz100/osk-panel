# 514. Kalendarz — opublikowane okna dostępności w tygodniowym grafiku pojazdu

## Luka potwierdzona na bazie main e27c3c5

Tygodniowy widok pojazdu w `CalendarWorkspace.vue` prezentuje jazdy, obłożenie i ostrzeżenia o ważności dokumentów. Nie pobiera ani nie pokazuje opublikowanych okien dostępności przypisanych do pojazdu.

Dla porównania widok instruktora ma już `InstructorAvailabilityOverlay.vue`, który pokazuje godziny pracy i nieobecności. Specyfikacja `specs/screens/calendar.yml` opisuje nakładkę instruktora, ale nie definiuje analogicznego odczytu okien pojazdu. To ograniczenie dotyczy widoczności opublikowanych slotów, nie samego zapisu jazd.

## Zachowanie

- Po otwarciu widoku tygodniowego pojazdów UI pobiera raz opublikowane sloty z zakresu aktywnego tygodnia przez istniejący `GET /api/v1/availability-slots?from&to`.
- Wynik jest filtrowany lokalnie do aktywnych pojazdów, wyłącznie slotów o stanie `available` z przypisanym `vehicle_id` oraz wybranych lokalizacji z filtra kalendarza.
- Sloty są prezentowane w kolumnie pojazdu pod odpowiednim dniem według lokalnej daty rozpoczęcia w aktywnej strefie IANA OSK; etykiety godzin są również formatowane w strefie OSK.
- UI pokazuje wyłącznie czas okna. `location_id` służy wyłącznie do zachowania filtra lokalizacji; UI nie renderuje `booked_student_id`, `training_session_id` ani tożsamości kursanta.
- Nagłówek pojazdu podaje liczbę opublikowanych okien o stanie dostępnym; mobilna agenda wybranego pojazdu pokazuje okna dla wybranego dnia.
- Widok ma jawne stany ładowania, błędu z ponowieniem oraz pustego wyniku.
- Zmiana tygodnia lub widoku unieważnia starsze żądanie. Odpowiedź spóźniona nie może nadpisać aktualnego zakresu.
- Nakładka jest tylko do odczytu. Nie tworzy, nie rezerwuje, nie publikuje ani nie modyfikuje slotów.

## Semantyka i bezpieczeństwo

- „Dostępny” opisuje stan publikacji slotu, nie gwarantuje braku późniejszego konfliktu z innym zasobem lub zajęciem.
- Istniejący serwerowy preflight oraz transakcyjne claims pozostają jedyną podstawą decyzji o zapisie jazdy. Nakładka nie blokuje ani nie autoryzuje zapisu.
- Odczyt używa istniejącego endpointu i `AvailabilityScopeAuthorizer`; tenant scope i istniejące zakresy `calendar.view` pozostają bez zmian.
- Brak nowych endpointów, tabel, migracji, uprawnień, grantów, ról, feature flags i auto-grantów.
- Nie dodano integracji, automatycznego planowania, automatycznego przydziału ani powiadomień.

## Testy akceptacyjne

- Chromium: okno pojazdu jest widoczne w odpowiednim dniu i z godziną OSK, mimo innej strefy przeglądarki.
- Chromium: błąd odczytu jest jawny; ponowienie pobiera dane i pokazuje okno.
- Chromium: projekcja nie renderuje tożsamości kursanta.
- Istniejące `AvailabilitySlotCoreTest` nadal pokrywa tenant/scope, filtr pojazdu, daty i semantykę listowania; istniejące testy preflightu i zapisu pozostają aktywne.
- Brak zapisu, rezerwacji i zmian slotów podczas odczytu.

## Granice programu

Bez SMS/e-mail/push, płatnych dostawców, płatności, produkcji/demo, automatycznej aktywacji funkcji dla OSK i zmian PKK/PWPW. CRM pozostaje **NIE WYDAWAĆ**; A17 pozostaje **OPEN**; A21 pozostaje **BLOCKED_EXTERNAL_EVIDENCE**.

Merge wymaga pełnej zieleni Implementation CI i API Contract Gate na identycznym finalnym SHA.
