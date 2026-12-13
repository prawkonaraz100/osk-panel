# 237. Tygodniowy planer instruktorów

## Cel

Dać biuru szybki obraz obciążenia instruktorów w bieżącym tygodniu i możliwość rozpoczęcia tworzenia formalnej jazdy z kontekstu konkretnego instruktora oraz dnia.

## Widok

- Nowy przełącznik „Instruktorzy” w kalendarzu.
- Okres tygodniowy od poniedziałku do niedzieli.
- Osobna kolumna dla każdego zaznaczonego, aktywnego instruktora.
- W każdej kolumnie dni i przypisane wpisy uporządkowane według początku.
- Wpisy bez instruktora widoczne w oddzielnej kolumnie.
- Kolumny można przewijać poziomo, również na wąskim ekranie.
- Istniejące filtry typów i zasobów nadal sterują widocznością.

## Szybkie rozpoczęcie jazdy

Akcja „Dodaj jazdę” w dniu instruktora ustawia:
- typ: formalna jazda praktyczna,
- instruktora,
- datę dnia,
- pierwszą godzinę, która nie nakłada się na znane zobowiązania tego instruktora.

Propozycja jest liczona od 08:00 do 19:00 co 30 minut, dla domyślnego czasu trwania 60 minut. Jeśli nie ma pasującego okna, akcja jest wyłączona.

Aby nie ufać filtrom widoku ani ukrytym wpisom, obliczenie propozycji używa kompletu typów zdarzeń pobranych dla tygodnia, niezależnie od filtrów prezentacji. Bieżące filtry wpływają na renderowanie, nie na wykrywanie zajętości instruktora.

## Granice bezpieczeństwa i poprawności

- Propozycja bierze pod uwagę zajętość instruktora, nie jest gwarancją dostępności kursanta, pojazdu ani lokalizacji.
- Propozycja nie tworzy rezerwacji i nie blokuje zasobów.
- Zapis używa istniejącego endpointu formalnych jazd, z istniejącą autoryzacją, tenant scoping, idempotency i kontrolą konfliktów.
- Backend i PostgreSQL pozostają ostatecznym źródłem prawdy dla konfliktów kursanta, instruktora, pojazdu i lokalizacji.
- Nie zmieniono uprawnień, ustawień aktywacji ani przełączników per OSK.

## Testy

Chromium E2E przechodzi przez rzeczywisty ekran:
1. tworzy syntetyczną szkołę, instruktora, kursanta, pojazd i lokalizację,
2. otwiera widok „Instruktorzy”,
3. weryfikuje kolumnę i kontekstową akcję,
4. sprawdza prefill typu, daty, instruktora i godziny,
5. zapisuje formalną jazdę przez istniejące API i sprawdza jej projekcję w kolumnie.

## Otwarta praca

Kolejne etapy programu poprawy kalendarza pozostają potrzebne dla rozszerzonych filtrów kursanta/statusu, widoku dostępności biura i zasobów oraz wyszukiwania wolnych slotów. Kolejka oczekujących i powiadomienia wymagają osobnej decyzji Tomasza. Drag-and-drop ma teraz alternatywę klawiaturową i dotykową przez bezpośrednią akcję edycji/przesunięcia; pełna dostępność wszystkich kontrolek kalendarza pozostaje osobnym audytem.


## Follow-up — wyszukiwanie terminów dostępności

- Lista terminów w panelu dostępności ma lokalne filtry dnia (strefa Europe/Warsaw), instruktora, pojazdu, lokalizacji i statusu.
- Filtry działają na pełnej projekcji miesiąca pobranej z endpointu dostępności; zmiana filtra nie wykonuje mutacji ani nie tworzy rezerwacji.
- Domyślna wartość „Wszystkie” dla zasobów zachowuje dotychczasową listę. Filtr dnia ogranicza wynik do wybranego dnia miesiąca.
- Widok nadal przedstawia opublikowane terminy, nie wylicza wolnych okien poza zapisanymi slotami i nie zastępuje transakcyjnej kontroli konfliktów przy rezerwacji.
- Chromium E2E tworzy dwa terminy w różnych dniach (jeden z pojazdem, drugi bez) i weryfikuje filtrowanie dnia oraz pojazdu.


## Follow-up — filtr kursanta w kalendarzu

- Pasek narzędzi kalendarza udostępnia jawny filtr kursanta, niezależny od wyszukiwarki tekstowej.
- Domyślna opcja „Wszyscy kursanci” zachowuje dotychczasową projekcję. Wybór kursanta pokazuje tylko wpisy powiązane z jego identyfikatorem.
- Filtr współdziała z filtrami typu, pracownika, pojazdu, lokalizacji i statusu; nie zmienia zapytania API ani danych i nie wpływa na kontrole konfliktów.
- Chromium E2E tworzy dwie jazdy dla różnych kursantów, sprawdza wybór każdego kursanta i przywrócenie pełnej listy.


## Follow-up — reset filtrów dostępności

- Panel dostępności pokazuje licznik wyników względem pełnej projekcji pobranej dla wybranego miesiąca.
- Akcja „Wyczyść filtry” resetuje status, dzień, instruktora, pojazd i lokalizację bez ponownego żądania API.
- Akcja jest nieaktywna, gdy nie ma filtrów do wyczyszczenia; wybór miesiąca i odświeżanie danych pozostają niezależnymi operacjami.
- Chromium E2E sprawdza licznik po filtrowaniu oraz przywrócenie wszystkich terminów i wartości domyślnych jednym działaniem.


## Follow-up — serwerowe filtrowanie dostępności względem kursanta

- Panel dostępności pozwala wskazać kursanta, dla którego biuro porównuje opublikowane terminy.
- GET /api/v1/availability-slots przyjmuje opcjonalny student_id. Serwer sprawdza tenant i zakres widoczności kursanta; identyfikatory obce lub poza zakresem zwracają not found.
- Dla wskazanego kursanta odpowiedź zawiera jego własne istniejące rezerwacje oraz wyłącznie wolne sloty bez aktualnych nakładających się claims kursanta, instruktora, pojazdu lub lokalizacji.
- Porównanie używa półotwartego przedziału czasu i bieżącej projekcji calendar_resource_claims. Nie tworzy claimów ani rezerwacji; finalne book/create nadal przechodzą przez istniejący ScheduleClaimService i PostgreSQL.
- Publikacja nadal nie rezerwuje zasobów. Wynik może się zdezaktualizować po odczycie, dlatego operacja zapisu ponownie waliduje wszystkie zasoby.
- Testy Feature obejmują konflikt kursanta, wynik dla innego kursanta i izolację tenantów. Chromium E2E sprawdza wysłanie student_id, zawężenie listy i powrót do pełnej listy po wyczyszczeniu filtrów.


## Follow-up — wyszukiwanie opublikowanych okien w zakresie dat i zasobów

- Panel dostępności pozwala wskazać początek i koniec zakresu dat (maksymalnie 90 dni) oraz wymagany czas terminu: dowolny albo dokładnie 30, 45, 60, 90 lub 120 minut.
- Wyszukiwanie przekazuje zakres w strefie Europe/Warsaw do istniejącego GET /api/v1/availability-slots. Koniec zakresu jest wyłączny po północy następnego dnia, dzięki czemu ostatni wybrany dzień jest uwzględniony również przy zmianach czasu.
- Filtry instruktora, pojazdu i lokalizacji są przekazywane równocześnie do serwera jako warunki AND, a nie stosowane wyłącznie na lokalnej projekcji. Opcjonalny student_id nadal uruchamia serwerowe wykluczenie bieżących kolizji kursanta i zasobów.
- Filtr czasu pokazuje wyłącznie opublikowane sloty o dokładnie wybranej długości. Nie dzieli slotu na krótsze części i nie tworzy nowych terminów z samego grafiku tygodniowego.
- Wyniki są wyłącznie podglądem istniejących opublikowanych slotów. Nie tworzą claims/rezerwacji; zapis/book nadal ponownie sprawdza aktualny stan zasobów i wersję slotu.
- „Wyczyść filtry” przywraca zakres bieżącego miesiąca i usuwa ograniczenia zasobów, kursanta, statusu, dnia oraz czasu.
- Feature i Chromium E2E pokrywają granice zakresu dat, łączne filtrowanie instruktora i pojazdu, przekazanie wszystkich trzech identyfikatorów zasobów z UI oraz brak efektów ubocznych wyszukiwania.
