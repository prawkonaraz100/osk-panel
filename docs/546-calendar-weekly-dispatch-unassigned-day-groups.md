# 546. Kalendarz — grupowanie tygodniowej kolejki braków przydziału według dnia

## Luka potwierdzona na main przed zmianą

Tygodniowa dyspozytornia zbierała wszystkie jazdy bez pełnego przydziału w jednej płaskiej liście. Karty pokazywały datę, ale przy kilku dniach i większej liczbie braków operator musiał samodzielnie odnajdywać granice dni i liczyć pozycje przypadające na konkretny dzień. Istniejące filtry „Wszystkie”, „Brak instruktora” i „Brak pojazdu” nie porządkowały listy w sekcje dzienne.

Dowód w kodzie bazowym:
- `CalendarWorkspace.vue` wyliczało `weeklyDispatchUnassigned` przez `flatMap` z siedmiodniowej projekcji, a `weeklyDispatchUnassignedFiltered` zwracało pojedynczą listę.
- Szablon `weekly-dispatch-queue` renderował wszystkie karty bezpośrednio w jednym `v-for`; data była jedynie małym tekstem na karcie.
- Testy Chromium weryfikowały filtry i przeciąganie kart, ale nie sprawdzały grupowania i liczników per dzień.

## Zachowanie

- Kolejka jest dzielona na sekcje według daty cywilnej aktywnej strefy IANA OSK, od poniedziałku do niedzieli.
- Sekcja pojawia się wyłącznie wtedy, gdy po zastosowaniu aktualnego filtra zawiera co najmniej jedną jazdę.
- Nagłówek każdej sekcji pokazuje lokalną etykietę dnia oraz liczbę widocznych jazd.
- Karty zachowują chronologiczne sortowanie i istniejące etykiety brakującego zasobu.
- Filtry „Wszystkie”, „Brak instruktora” i „Brak pojazdu” działają przed grupowaniem; liczniki grup odpowiadają dokładnie widocznym kartom.
- Istniejące przeciąganie kart do dni instruktorów i pojazdów oraz jawne edytowanie/przypisywanie pozostają bez zmian.
- Brak wyników filtra nadal pokazuje istniejący stan pustej kolejki; nie renderuje pustych nagłówków dni.

## Źródło i integralność

- Wyłącznie już autoryzowana projekcja tygodniowa `GET /api/v1/calendar/events` i lokalna projekcja `buildWeeklyDispatchDays`.
- Daty i etykiety pochodzą z aktywnej strefy OSK; nie korzystamy z daty przeglądarki.
- Brak nowych endpointów, żądań per dzień/zasób, tabel, migracji, uprawnień, grantów, ról, persystencji lub feature flags.
- Filtrowanie i grupowanie są prezentacyjne. Nie zmieniają jazd, przydziałów, resource claims, wersji, audytu ani tenant scope.
- Drag-and-drop jedynie otwiera istniejący edytor; zapis nadal wymaga jawnego potwierdzenia, If-Match i serwerowej walidacji.

## Testy akceptacyjne

- Chromium tworzy trzy jazdy bez pojazdu w dwóch dniach tygodnia i weryfikuje dwie sekcje z licznikami 2 i 1.
- Chromium sprawdza, że filtr bez instruktora ukrywa wszystkie sekcje, a powrót do „Wszystkie” przywraca obie sekcje i wszystkie trzy karty.
- Istniejące testy filtrów, drag assignment, jawnego zapisu, OSK timezone, tenant scope i wersjonowania pozostają aktywne.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed squash-merge.

## Granice programu

Bez auto-przydziału, automatycznego zapisu, rezerwacji, powiadomień, SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, automatycznej aktywacji OSK i zmian PKK/PWPW. CRM pozostaje **NIE WYDAWAĆ**; A17 pozostaje **OPEN**; A21 pozostaje **BLOCKED_EXTERNAL_EVIDENCE**.
