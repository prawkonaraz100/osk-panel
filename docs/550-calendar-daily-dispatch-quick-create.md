# 550. Kalendarz — szybkie tworzenie jazdy z dziennej dyspozytorni

## Luka potwierdzona na main przed zmianą

Tygodniowa dyspozytornia (#506) pozwalała otworzyć istniejący formularz jazdy bezpośrednio z pustego pola pasa instruktora lub pojazdu, z wstępnie wybraną datą, zasobem i pierwszą lokalnie wolną godziną. Dzienna dyspozytornia (#286) pokazywała te same pasy zasobów, ale oferowała wyłącznie szczegóły i edycję już istniejących jazd. Dla nowej jazdy operator musiał wrócić do ogólnego przycisku „Dodaj wydarzenie” i ponownie wybrać zasób oraz czas.

Dowód z bazowego `main` przed zmianą:
- W template `CalendarWorkspace.vue` dzienne `dispatch-resource-lane` zawierały karty istniejących jazd oraz tekst „Brak jazd”; nie miały przycisku szybkiego utworzenia.
- Te same pliki zawierały już `instructorStartTime`, `vehicleStartTime`, `openInstructorLesson` i `openVehicleLesson`, używane w tygodniowym plannerze.
- Tygodniowy widok miał już testy Chromium potwierdzające prefill daty, zasobu i pierwszej wolnej godziny oraz brak POST po anulowaniu.

## Zachowanie

- Każdy pas instruktora w dziennej dyspozytorni pokazuje „+ Dodaj jazdę HH:MM”, jeśli lokalny podgląd znajduje pierwszą wolną godzinę.
- Każdy pas pojazdu działa analogicznie.
- Propozycja uwzględnia zajętość danego zasobu w wybranym dniu, trwa 60 minut i przeszukuje zakres 08:00–19:00 co 30 minut.
- Otwarty formularz ma wstępnie wybrany typ „Jazda praktyczna”, datę w strefie OSK, godzinę i zasób właściwy dla pasa.
- Jeżeli nie ma wolnego okna, przy pustym pasie pojawia się wyjaśnienie zamiast przycisku.
- Otworzenie i anulowanie formularza nie tworzy jazdy ani rezerwacji.
- Zapis wymaga dotychczasowego jawnego potwierdzenia w formularzu; backendowy preflight, tenant authorization, wersjonowanie If-Match i walidacja konfliktów pozostają źródłem prawdy.

## Źródło i integralność

- Wyłącznie lokalne obliczenie na podstawie istniejącej, autoryzowanej projekcji kalendarza i indeksów zasobów.
- Reużywane są istniejące `instructorStartTime`, `vehicleStartTime`, `openInstructorLesson`, `openVehicleLesson` oraz istniejący formularz.
- Bez nowych endpointów, migracji, persystencji, uprawnień, grantów, ról, flag, claims i zmian tenant scope.
- Sugestia nie jest rezerwacją ani gwarancją braku konfliktu.
- Bez automatycznego przydziału, automatycznego zapisu, SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, automatycznej aktywacji CRM/OSK i zmian PKK/PWPW.
- CRM pozostaje **NIE WYDAWAĆ**; A17 **OPEN**; A21 **BLOCKED_EXTERNAL_EVIDENCE**.

## Testy akceptacyjne

- Chromium sprawdza puste pasy: instruktor i pojazd proponują 08:00.
- Chromium potwierdza prawidłowe wstępne wypełnienie daty i właściwego zasobu.
- Po utworzeniu jazdy o 08:00 oba pasy proponują 09:00.
- Anulowanie formularzy nie wykonuje POST i nie tworzy jazd.
- Istniejące testy tygodniowego quick-create, dziennej dyspozytorni, konfliktów zasobów, preflight, If-Match, tenant scope i dostępności pozostają aktywne.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed squash-merge.
