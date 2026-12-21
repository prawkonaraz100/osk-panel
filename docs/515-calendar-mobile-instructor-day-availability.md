# 515. Kalendarz — dostępność instruktora w mobilnej agendzie dnia

## Luka potwierdzona na bazie main a282eb2

Mobilna agenda instruktora w `CalendarWorkspace.vue` pokazuje wyłącznie wpisy dnia i metryki jazd. Nie prezentuje cyklicznych godzin pracy ani nieobecności wybranego instruktora.

Dla porównania:
- desktopowy tygodniowy planer instruktora już używa `InstructorAvailabilityOverlay.vue`;
- tygodniowa dyspozytornia również pokazuje ten sam overlay (PR #507);
- mobilna agenda pojazdu ma już kontekst opublikowanych okien dostępności (PR #514), ale mobilna agenda instruktora nie ma analogicznego kontekstu grafiku i absencji.

Operator mobilny musi więc przejść do osobnego edytora lub większego widoku tygodniowego, aby odpowiedzieć na podstawowe pytanie: czy wybrany instruktor ma zapisane okno pracy lub nieobecność w dniu, który właśnie planuje.

## Zachowanie

- W widoku instruktorów i viewportach do 760 CSS px agenda wybranego instruktora pokazuje jeden dzień dostępności pod metrykami dnia.
- Projekcja używa istniejącego `InstructorAvailabilityOverlay.vue` i pobiera istniejące tenant-scoped `GET /api/v1/instructors/{id}/weekly-template` oraz `GET /api/v1/instructors/{id}/absences`.
- Pokazuje wyłącznie przedziały tygodniowego szablonu odpowiadające wybranemu dniowi tygodnia oraz fragmenty nieobecności nachodzące na wybraną lokalną datę OSK.
- Etykieta dnia pochodzi z rzeczywistej daty, a nie pozycji w siedmiodniowej tablicy.
- Zmiana instruktora odświeża projekcję i odrzuca spóźnione odpowiedzi; zmiana dnia przelicza fragmenty absencji bez dodatkowego pobrania niezmienionego szablonu.
- Akcje „Edytuj grafik” i „Edytuj nieobecności” otwierają dotychczasowe edytory z wybranym instruktorem.
- Komponent mobilny jest montowany tylko przy szerokości do 760 CSS px; desktop nie wykonuje dodatkowych, zduplikowanych odczytów. Desktopowy tygodniowy planer i dyspozytornia pozostają bez zmian.

## Semantyka i bezpieczeństwo

- Godziny szablonu są lokalnymi godzinami ściennymi dnia tygodnia.
- Nieobecności są instantami i wyświetlane po konwersji do aktywnej strefy IANA organizacji.
- Nakładka jest tylko do odczytu. Nie rezerwuje czasu, nie tworzy claims i nie blokuje zapisu jazdy.
- Istniejący serwerowy preflight oraz transakcyjne claims pozostają jedyną podstawą decyzji o zapisie.
- Zachowane są istniejące tenant scoping, autoryzacja, audyt i uprawnienia; bez nowych endpointów, migracji, grantów, ról lub auto-grantów.

## Testy akceptacyjne

- Chromium 390 px: utworzony wtorkowy szablon 09:00–16:00 i nieobecność 14:00–15:00 są widoczne w mobilnej agendzie wybranego instruktora.
- Etykieta wskazuje rzeczywisty dzień tygodnia; po zmianie instruktora projekcja pokazuje jego własny stan, nie poprzedniego instruktora.
- Istniejąca nawigacja dnia i filtrowanie jazd pozostają działające.
- Pełne frontend quality, PostgreSQL runtime, Chromium, Implementation CI i API Contract Gate muszą przejść na identycznym finalnym SHA przed merge.

## Granice programu

Bez SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, automatycznej aktywacji CRM/OSK i zmian PKK/PWPW. CRM pozostaje **NIE WYDAWAĆ**; A17 **OPEN**; A21 **BLOCKED_EXTERNAL_EVIDENCE**.
