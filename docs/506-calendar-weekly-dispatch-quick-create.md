# 506. Kalendarz — szybkie utworzenie jazdy z pustego pola dyspozytorni tygodnia

## Luka operacyjna

Tygodniowa dyspozytornia pozwalała otworzyć i edytować zaplanowane jazdy, ale puste dni w pasach instruktorów i pojazdów były tylko informacją „Brak jazd”. Operator musiał przejść do ogólnego przycisku „Dodaj wydarzenie” i ponownie wskazać datę oraz zasób, tracąc kontekst wybranego pasa.

## Zachowanie

- Puste pole w pasie instruktora pokazuje „Dodaj jazdę”, jeśli lokalny podgląd znajduje pierwszą godzinę 60-minutową bez kolizji w roboczym zakresie 08:00–19:00.
- Puste pole w pasie pojazdu działa analogicznie, z uwzględnieniem zajętości pojazdu.
- Kliknięcie otwiera istniejący formularz nowej jazdy, z typem jazdy, lokalną datą OSK, godziną propozycji oraz wybranym zasobem wstępnie wypełnionymi.
- Jeśli w zakresie nie ma proponowanej godziny, pole pozostaje nieaktywne i wyjaśnia brak wolnego czasu; operator nadal może użyć zwykłego formularza.
- Propozycja jest wyłącznie wygodnym punktem startowym. Nie tworzy jazdy ani rezerwacji i nie zastępuje backendowego preflightu oraz walidacji przy zapisie.
- Zapis następuje wyłącznie po jawnym potwierdzeniu operatora w istniejącym formularzu.

## Integralność i bezpieczeństwo

- Używane są istniejące instructorStartTime, vehicleStartTime, openInstructorLesson, openVehicleLesson i dotychczasowy formularz.
- Bez nowych endpointów, migracji, uprawnień, grantów, ról, zapisów po otwarciu, automatycznego przydziału lub auto-umawiania.
- Daty i godziny pozostają interpretowane w aktywnej strefie IANA OSK; backend nadal jest źródłem prawdy o konflikcie.
- Zakres danych i tenant/resource authorization pozostają bez zmian.

## Testy akceptacyjne

- Chromium: puste pole instruktora otwiera formularz z właściwą datą i instruktorem.
- Chromium: puste pole pojazdu otwiera formularz z właściwą datą i pojazdem.
- Chromium: anulowanie obu formularzy nie wykonuje POST i nie tworzy jazd.
- Zachowane są istniejące testy dyspozytorni tygodnia, dziennej dyspozytorni, preflightu, If-Match, tenant isolation i default-deny.

## Granice

Bez automatycznego planowania, rekomendacji AI, rezerwacji, publikacji slotów, automatycznego zapisu, SMS/e-mail/push, płatnych dostawców, produkcji/demo, automatycznej aktywacji CRM dla OSK i zmian PKK/PWPW. CRM pozostaje NIE WYDAWAĆ; A17 pozostaje OPEN; A21 pozostaje BLOCKED_EXTERNAL_EVIDENCE.

Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed merge.
