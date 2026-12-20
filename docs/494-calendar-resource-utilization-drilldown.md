# 494. Kalendarz — szczegółowe obłożenie instruktorów i pojazdów

## Luka operacyjna

Kalendarz pokazywał liczbę i czas jazd w widokach poszczególnych instruktorów oraz pojazdów. Owner Cockpit prezentuje organizacyjne obłożenie zapisanych okien jako jedną agregację, bez nazw zasobów i dziennego rozbicia. Biuro nie miało więc jednego operacyjnego zestawienia, które pozwala porównać obłożenie poszczególnych instruktorów i pojazdów w wybranym okresie i lokalizacji.

## Zachowanie

Nowy widok **Kalendarz → Obłożenie zasobów** udostępnia:

- okres od/do liczony jako włączne daty cywilne aktywnej strefy IANA OSK, maksymalnie 31 dni;
- wybór instruktorów, pojazdów lub obu klas zasobów;
- opcjonalny filtr lokalizacji;
- oddzielne sumy dla instruktorów i pojazdów;
- per-resource liczbę okien zajętych i dostępnych, zajęte i dostępne minuty oraz procent obłożenia;
- rozwijane dzienne rozbicie w strefie OSK;
- sortowanie zasobów od największej liczby zajętych minut, następnie po nazwie;
- jawny stan braku podstawy porównania, gdy nie ma kwalifikujących się okien.

## Źródło i definicja metryki

Źródłem prawdy jest wyłącznie istniejąca tabela `availability_slots`:

- mianownik: minuty okien przypisanych do danego zasobu w statusie `available` lub `booked`, po przycięciu do wybranego okresu; `available` oznacza wyłącznie status slotu i nie gwarantuje konfliktowej dostępności dla każdego kursanta;
- licznik: minuty tych samych okien w statusie `booked`;
- dostępny (niezarezerwowany) czas: minuty okien w statusie `available`;
- `cancelled` jest wyłączony z licznika i mianownika;
- okno przecinające granicę okresu lub lokalnego dnia wnosi tylko rzeczywiste minuty przecięcia;
- DST jest liczony na granicach lokalnych dni OSK, nie przez założenie 24 godzin;
- jeden rekord może zasilać agregat instruktora i agregat pojazdu, ale mianowniki tych dwóch klas są niezależne i nie wolno ich sumować.

Etykieta metryki: **„Obłożenie zapisanych okien dostępności”**. To nie jest całkowite wykorzystanie czasu pracy pracownika, pełne obłożenie floty, pojemność z nieopublikowanych grafików tygodniowych ani prognoza popytu. Nie dopowiadamy wolnych godzin zasobów, dla których nie istnieją zapisane okna.

## Prywatność i autoryzacja

- Odczyt używa istniejącego `AvailabilitySlotService::list` i `AvailabilityScopeAuthorizer`.
- Wymagane są jednocześnie `calendar.resource_utilization.view` oraz istniejące `calendar.view`; drugi grant nadal ogranicza dane do zakresu organization / own / assigned-student / assigned-location.
- `calendar.resource_utilization.view` jest osobnym uprawnieniem `organization_only`, default-deny, w oddzielnej grupie `calendar_reporting`. Nie jest częścią grupy `calendar` ani jawnych zestawów OfficeAdmin/Instructor/Lecturer/HR/Accounting; Owner registration wyklucza je wprost. Każde późniejsze nadanie lub ponowne zastosowanie szablonu pozostaje jawną, audytowaną czynnością administratora.
- Endpoint `/calendar/resource-utilization/access` zwraca `can_view`; UI nie pokazuje nowego widoku bez obu wymaganych uprawnień.
- Nazwy instruktorów i pojazdów pochodzą z aktywnej organizacji i są pobierane wyłącznie dla zasobów widocznych w autoryzowanej projekcji slotów.
- Odpowiedź nie zawiera identyfikatorów kursantów, nazwisk kursantów, identyfikatorów slotów, kursów, danych rezerwacji ani historii.
- Nie dodano nowych uprawnień, grantów, ról ani wyjątków od default-deny.

## API i persistence

Nowy odczyt: `GET /api/v1/calendar/resource-utilization` z parametrami `from`, `to`, opcjonalnym `resource_type` i `location_id`. Odpowiedź jest read-only i `Cache-Control: private, no-store`. Brak nowej tabeli, migracji, joba, rezerwacji lub zapisu.

## Testy akceptacyjne

- PostgreSQL/Feature: tenant i scope isolation, odmowa bez calendar.view, filtr lokalizacji i klasy zasobu, status cancelled, rozdzielne mianowniki instruktora i pojazdu, puste dane oraz zakres odwrotny/ponad 31 dni.
- DST: lokalny dzień 23-godzinny w America/Los_Angeles; okno przecinające północ jest przycięte do dnia raportu, a godzina 01:30–03:30 w dniu wiosennej zmiany czasu wnosi 60 rzeczywistych minut.
- Chromium: tworzenie okien, rezerwacja jednego z nich, porównanie zasobów, dzienne rozbicie, filtr lokalizacji i typu zasobu, brak identyfikatora kursanta w odpowiedzi i DOM.
- OpenAPI, required operations, screen spec i CalendarTraining traceability są aktualizowane razem z implementacją.

## Granice

Brak automatycznego przydziału, rekomendacji AI, predykcji, payroll, wyliczania wynagrodzeń, płatności, płatnych dostawców, SMS/e-mail/push, produkcji/demo, automatycznej aktywacji OSK, auto-grantów i zmian PKK/PWPW. CRM pozostaje **NIE WYDAWAĆ**; A17 pozostaje **OPEN**; A21 pozostaje **BLOCKED_EXTERNAL_EVIDENCE**.

Wymagane przed merge: pełne Implementation CI oraz API Contract Gate SUCCESS na identycznym finalnym SHA.
