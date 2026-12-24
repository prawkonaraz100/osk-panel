# 608. Kalendarz — stan ładowania i ponowienie dostępności instruktorów w dyspozytorni tygodnia

## Luka operacyjna

Dyspozytornia tygodnia pobiera okna dostępności instruktorów i pojazdów jednym istniejącym żądaniem. Przy błędzie projekcji komunikat o błędzie i ponowieniu był dostępny wyłącznie w perspektywie pojazdów. Operator pracujący w perspektywie instruktorów nie otrzymywał bezpośredniej informacji, dlaczego okna nie są widoczne ani jak ponowić odczyt.

## Zachowanie

- Perspektywa instruktorów pokazuje stan ładowania wspólnej projekcji dostępności.
- Po błędzie odczytu pokazuje komunikat i jawny przycisk „Ponów”.
- Ponowienie używa istniejącej funkcji pobierania dostępności i istniejącego GET /api/v1/availability-slots; nie wykonuje zapisu.
- Po sukcesie komunikat błędu znika, a opublikowane okna są wyświetlane w dniach według aktywnej strefy IANA OSK.
- Obsługa błędu w perspektywie pojazdów pozostaje bez zmian.

## Integralność i granice

- Bez nowych endpointów, migracji, uprawnień, grantów, claims lub persystencji.
- Dostępność pozostaje projekcją tylko do odczytu i nie gwarantuje braku konfliktu.
- Jawny zapis jazdy nadal korzysta z istniejącego edytora, preflightu, If-Match/ETag i serwerowej walidacji.
- Bez automatycznej rezerwacji/przydziału, SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, aktywacji dla OSK ani zmian PKK/PWPW.
- CRM pozostaje NIE WYDAWAĆ; A17 OPEN; A21 BLOCKED_EXTERNAL_EVIDENCE; default-deny bez zmian.

## Testy akceptacyjne

- Chromium: opóźniona odpowiedź dostępności pokazuje stan ładowania w perspektywie instruktorów.
- Chromium: odpowiedź 503 pokazuje błąd i przycisk „Ponów” w tej samej perspektywie.
- Chromium: ponowienie wykonuje dokładnie drugi GET, a sukces czyści błąd i renderuje okno w lokalnym czasie OSK.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed Ready/merge.

## Diagnostyka regresji Chromium

W pierwszym przebiegu PR #586 shard 2/3 wykazał dwa błędy w istniejących scenariuszach natywnego przeciągania. Artefakt GitHub Actions (run 51596893506, job 159475737271) zawiera trace i screenshoty:
- przesunięcie jazdy: brak jakiegokolwiek zdarzenia drag lifecycle; screenshot pokazał zaznaczanie tekstu;
- kolejka nieprzydzielonych jazd: dragstart/dragenter/dragover wystąpiły, ale gest zakończył się nad przyciskiem „ghost”, bez zdarzenia drop.

W obu przypadkach aplikacyjny handler drop nie otrzymał zdarzenia. To błąd koordynacji gestu w helperze testowym, nie błąd walidacji ani zapisu produktu. Naprawa helpera:
- rozpoczyna gest na widocznym tekście karty będącym potomkiem elementu draggable;
- jawnie przekracza natywny próg drag przed ruchem do celu i potwierdza dragstart;
- dla komórek dni wybiera nieinteraktywny nagłówek dnia jako punkt upuszczenia, tak aby zdarzenie bąbelkowało do istniejącego handlera dnia;
- zachowuje pełną asercję kolejności dragstart → dragenter → dragover → drop → dragend.

Nie zmieniono asercji biznesowych, handlerów produktu, timeoutów ani konfiguracji retry.
