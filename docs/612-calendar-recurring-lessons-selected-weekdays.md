# 612. Kalendarz — cykliczne jazdy w wybrane dni tygodnia

## Luka operacyjna

Istniejąca seria jazd tworzy jedną jazdę w tym samym dniu tygodnia przez 2–12 tygodni. OSK często planuje kursanta w kilku stałych dniach tygodnia (np. poniedziałek i środa). Obecnie operator musi tworzyć osobną serię dla każdego dnia, wielokrotnie wybierać kurs, zasoby i przeprowadzać osobny podgląd oraz zapis. To istotny koszt operacyjny w układaniu regularnego grafiku.

## Zachowanie

- Istniejący edytor serii pozwala wybrać jeden lub więcej dni tygodnia; domyślnie zaznaczony jest dzień wybranej daty.
- Data początkowa musi przypadać na jeden z wybranych dni. Dla każdego z 2–12 tygodni tworzone są wystąpienia wyłącznie w zaznaczone dni, licząc od daty początkowej.
- Godzina lokalna OSK, długość, kursant, aktywny kurs, instruktor oraz opcjonalny pojazd i lokalizacja są wspólne dla wszystkich wystąpień.
- Podgląd pokazuje każdą konkretną datę, dostępność, konflikty i blokady dokumentów. Zmiana któregokolwiek dnia tygodnia unieważnia cały podgląd.
- Jedno jawne zatwierdzenie tworzy wszystkie wystąpienia atomowo przez istniejący endpoint serii. Konflikt dowolnego wystąpienia wycofuje całą serię.
- Dotychczasowy przypadek jednego wybranego dnia zachowuje zgodność: 2–12 wystąpień, ten sam dzień i lokalna godzina.
- Czas pozostaje interpretowany w IANA timezone OSK. Nieistniejące lub niejednoznaczne godziny DST blokują całą serię; operator planuje taki termin osobno.
- Podgląd nie tworzy TrainingSession, rezerwacji ani claims. Zapis nadal wymaga istniejącego training_sessions.create, tenant scope, audytu, idempotency key i ScheduleClaimService.

## Integralność i granice

- Rozszerzenie istniejącego POST /api/v1/calendar/driving-lessons/series; bez nowego endpointu, tabeli, migracji, uprawnienia, grantu, roli lub flagi.
- Lista dni jest walidowana serwerowo jako unikalne wartości ISO weekday 1–7; pusty zbiór, duplikaty i data początkowa poza wybranym dniem są odrzucane.
- Limit 2–12 tygodni dotyczy horyzontu serii, a nie liczby utworzonych jazd. Wszystkie wystąpienia mieszczą się w jednej transakcji i jednym kluczu idempotencji.
- Zachowane zostają limity czasu jazdy, walidacja kursu/zasobów, kontrola konfliktów i dokumentów oraz atomowy rollback.
- Bez automatycznego doboru zasobów, automatycznego planowania, auto-save, rezerwacji kursanta, publikacji slotów i powiadomień.
- Bez SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, automatycznej aktywacji OSK i zmian PKK/PWPW.
- CRM pozostaje NIE WYDAWAĆ; A17 pozostaje OPEN; A21 pozostaje BLOCKED_EXTERNAL_EVIDENCE; default-deny bez zmian.

## Testy akceptacyjne

- Feature: jeden dzień tygodnia tworzy dotychczasowe 2–12 wystąpień bez zmiany semantyki.
- Feature: dwa lub więcej dni tygodnia tworzą dokładny uporządkowany zestaw dat w horyzoncie 2–12 tygodni.
- Feature: data początkowa poza wybranym dniem, pusty zbiór i duplikaty są odrzucane bez zapisów.
- Feature: konflikt w dowolnym dniu/tygodniu wycofuje wszystkie wystąpienia i claims.
- Feature: replay Idempotency-Key nie duplikuje wystąpień; inny payload przy tym samym kluczu zachowuje istniejące zachowanie idempotencji.
- Feature: podgląd jest tylko odczytem i nie tworzy TrainingSession ani claims.
- Feature: zmiana listy dni unieważnia podgląd.
- Feature: strefa OSK, zmiany DST, niejednoznaczne i nieistniejące lokalne godziny pozostają poprawnie obsłużone.
- Chromium: wybór kursanta/kursu/zasobów, zaznaczenie np. poniedziałku i środy, podgląd wszystkich dat, brak mutacji przed zatwierdzeniem i jawny zapis całego zestawu.
- Chromium: zmiana dni po podglądzie blokuje zapis do ponownego sprawdzenia.
- Chromium: pojedynczy dzień i dotychczasowy przepływ serii pozostają kompatybilne.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed Ready/merge.
