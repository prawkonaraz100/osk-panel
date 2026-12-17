# 396. A40 — responsywny kalendarz biura przy 200% efektywnego powiększenia

Status: implementacja w toku na gałęzi `fix/calendar-a40-responsive-operator-layout`. CRM pozostaje **NIE WYDAWAĆ**; A21 pozostaje `BLOCKED_EXTERNAL_EVIDENCE`.

## Luka operacyjna

Przy wąskim obszarze CSS, odpowiadającym między innymi 200% powiększeniu na typowych szerokościach desktopowych, tytuły wydarzeń kalendarza na pulpicie były obcinane do jednej linii. Mobilny plan instruktora utrzymywał cztery ciasne kolumny metryk, a panel edycji jazdy mógł przekraczać szerokość viewportu, ponieważ szerokość 100% nie uwzględniała paddingu.

To utrudniało operatorowi odczytanie pełnej informacji o jeździe i użycie edytora bez poziomego przesuwania całej strony.

## Zmiana

- Tytuły wydarzeń w kalendarzowej karcie pulpitu zawijają się i pozostają w całości dostępne; nie są obcinane wielokropkiem.
- Mobilny plan instruktora przy szerokości do 380 CSS px przechodzi na dwie kolumny metryk, a etykiety otrzymują czytelniejszy rozmiar.
- Jawna akcja „Edytuj jazdę” na wąskim ekranie zajmuje pełną szerokość karty i pozostaje dostępna z klawiatury.
- Panel edycji jazdy używa `box-sizing: border-box`, ograniczenia szerokości do viewportu i responsywnego paddingu. Pola formularza nie zwiększają szerokości ponad kontener.
- Nie zmieniono domenowego przepływu edycji jazdy, źródeł danych, harmonogramu, walidacji, tenant scope, autoryzacji, wersjonowania, If-Match, audytu ani API.

## Test akceptacyjny

Chromium tworzy syntetyczną jazdę o długiej nazwie i sprawdza:
- pełny tytuł w karcie kalendarza pulpitu bez obcięcia,
- pełny tytuł i widoczność akcji edycji w mobilnym planie instruktora,
- brak poziomego overflow całej strony przy 320 i 360 CSS px,
- układ metryk 2-kolumnowy przy 320 i 4-kolumnowy przy 360 CSS px,
- geometrię przycisku edycji w granicach viewportu,
- otwarcie edytora klawiszem Enter, jego granice przy 320 px, fokus pierwszego pola i Escape z przywróceniem fokusu bez zapisu.

Szerokości 320/360 CSS px są testem efektywnego obszaru treści odpowiadającego 200% zoom na viewportach 640/720 CSS px; test nie podszywa się pod sterowanie natywnym zoomem przeglądarki.

## Specyfikacja i traceability

- `specs/screens/main-dashboard.yml` — pełne tytuły wydarzeń i brak obcinania.
- `specs/screens/calendar.yml` — mobilne metryki, akcja edycji i granice edytora.
- `specs/traceability/implementation/CalendarTraining.yml` — powiązanie wymagań z implementacją i testem.
- `docs/393-crm-a40-office-accessibility-contract.md` — uzupełniony dowód implementacyjny A40.

## Granice

Brak nowych endpointów, migracji, uprawnień, grantów, feature flag, automatycznej aktywacji CRM, płatności, SMS/e-mail/push, płatnych dostawców, produkcji/demo i zmian PKK/PWPW. Nie zmieniamy A21. Niezależny przegląd przy rzeczywistym zoomie, czytniku ekranu, kontraście i przez operatora pozostaje otwarty; A40 nie jest zamknięte.
