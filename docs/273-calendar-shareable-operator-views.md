# 273. Kalendarz — zapamiętywanie i udostępnianie widoku operatora

## Cel

Operator może odświeżyć kalendarz, wrócić do zapisanej zakładki lub przekazać współpracownikowi link do tego samego kontekstu filtrowania. Nie musi za każdym razem odtwarzać wyboru kursanta, zasobów, statusu i rodzaju wpisów.

## Zakres

Stan widoku jest reprezentowany w query string bieżącej ścieżki kalendarza:

- `staff`, `vehicles`, `locations`: rozdzielone przecinkami identyfikatory zaznaczonych zasobów;
- `student`: wybrany kursant;
- `types`: wybrane rodzaje wpisów;
- `status`: status wpisów;
- `q`: tekst wyszukiwania;
- `view`: widok kalendarza;
- `date`: lokalny dzień kursora widoku.

Wsteczna zgodność zachowuje dotychczasowe pojedyncze parametry `w`, `v`, `b`. Po pierwszej zmianie operatora są one normalizowane do parametrów wielokrotnego wyboru.

## Reguły poprawności

- Parametry zasobów są filtrowane względem aktualnie pobranych zasobów aktywnej organizacji; obcy, nieznany lub zarchiwizowany identyfikator nie zostaje zaznaczony.
- Rodzaje, status i typ widoku są ograniczone do jawnej listy wartości obsługiwanych przez kalendarz.
- Data musi być poprawnym kluczem `YYYY-MM-DD`; nieprawidłowa wartość nie zmienia kursora.
- Zmiana filtrów, widoku lub daty aktualizuje bieżący URL przez `history.replaceState`, bez przeładowania strony i bez żądania API.
- Wyczyść filtr usuwa odpowiedni parametr; domyślne wartości nie zaśmiecają linku.
- Query string jest wyłącznie preferencją prezentacji, nigdy uprawnieniem. Każdy odczyt danych nadal podlega istniejącemu tenant scope i autoryzacji serwera.
- Nie zapisujemy preferencji w bazie, nie dodajemy endpointu, migracji, uprawnienia ani zewnętrznej integracji.

## Testy akceptacyjne

- Chromium wybiera kursanta, weryfikuje link, odświeża stronę i potwierdza odtworzenie filtra oraz prawidłową projekcję wpisów.
- Wyczyszczenie filtra przywraca pełną listę i usuwa parametr z URL.
- Zachowana jest zgodność z istniejącymi pojedynczymi parametrami zasobów.
- Pełne frontend quality, browser-e2e, PostgreSQL runtime, Implementation CI i API Contract Gate na dokładnym finalnym SHA.
