# 281. Kalendarz — kolejka jazd wymagających przydziału zasobów

## Cel

Biuro dostaje jedno miejsce do odnalezienia zaplanowanych jazd, które nie mają przypisanego instruktora lub pojazdu. Nie musi przełączać osobno widoku instruktorów i pojazdów ani ręcznie wyszukiwać wpisów bez przydziału.

## Zachowanie

- Nowy widok „Do przydzielenia” jest dostępny z przełącznika widoków kalendarza.
- Zakres odpowiada widocznemu tygodniowi kalendarza; nawigacja okresu i strefa czasu pozostają zgodne z istniejącym kontekstem organizacji.
- Kolejka obejmuje wyłącznie formalne jazdy ze źródła `training_session`, ze statusem `planned`, w których brakuje instruktora lub pojazdu.
- Wpisy bez instruktora, bez pojazdu oraz bez obu zasobów są odrębnie oznaczane. Nagłówek pokazuje sumę jazd wymagających przydziału oraz liczbę brakujących instruktorów i pojazdów.
- Każda pozycja pokazuje lokalną datę i godzinę, kursanta, nazwę jazdy i stan przydziału. Kolejność jest stabilna: początek jazdy, następnie identyfikator źródłowy.
- Akcja „Uzupełnij przydział” otwiera istniejący edytor formalnej jazdy z aktualnymi danymi i wersją. Zapis jest oddzielną, jawną czynnością operatora.
- Zapis używa istniejącego PATCH/If-Match, tenant scope, autoryzacji, walidacji kursu i transakcyjnej kontroli ScheduleClaimService/PostgreSQL. Konflikt lub nieaktualna wersja nie jest automatycznie ponawiana.
- Kolejka korzysta z już pobranej projekcji kalendarza; nie dodaje żądań API. Nie interpretuje braku danych jako dostępności zasobu.
- Zmiana zasobów odświeża istniejącą projekcję i usuwa pozycję z kolejki dopiero wtedy, gdy wymagane przydziały są obecne.

## Granice bezpieczeństwa

- Widok jest narzędziem pracy biura, nie automatycznym planerem i nie rezerwuje zasobów.
- Nie wykonuje automatycznych przydziałów, przesunięć, publikacji ani zapisów.
- Nie dodaje endpointów, migracji, uprawnień, grantów, feature flag ani integracji.
- Brak SMS/e-mail/push, płatnych dostawców, produkcji/demo, aktywacji CRM/OSK i zmian PKK/PWPW.
- CRM pozostaje **NIE WYDAWAĆ**; A21 pozostaje `BLOCKED_EXTERNAL_EVIDENCE`.

## Testy akceptacyjne

- Unit: klasyfikacja brakującego instruktora/pojazdu, wykluczenie wpisów nieformalnych, zakończonych, anulowanych i kompletnie przypisanych; stabilne sortowanie.
- Chromium: utworzenie formalnej jazdy bez pojazdu, odnalezienie jej w kolejce, otwarcie edytora, jawne przypisanie pojazdu i zapis istniejącą ścieżką z If-Match; po odświeżeniu pozycja znika z kolejki.
- Chromium: jazda bez wymaganych przydziałów nie jest automatycznie zapisywana ani zmieniana przez samo otwarcie kolejki.
- Pełne frontend quality, browser-e2e, PostgreSQL runtime, Implementation CI i API Contract Gate na dokładnym finalnym SHA.
