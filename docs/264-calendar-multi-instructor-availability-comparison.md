# 264. Porównanie dostępności instruktorów dla kursanta

## Cel

Biuro może porównać opublikowane terminy kilku instruktorów dla konkretnego kursanta w jednym przebiegu, zamiast wielokrotnie zmieniać filtr instruktora i ponawiać wyszukiwanie.

## Zachowanie

- Panel porównania jest dostępny w „Dostępność i rezerwacje”.
- Operator wskazuje kursanta, zakres dat (1–90 dni), długość terminu oraz opcjonalny pojazd i lokalizację.
- Można porównać maksymalnie sześciu instruktorów; zapytania są wykonywane równolegle, osobno dla każdego autoryzowanego instruktora.
- Każda kolumna pokazuje liczbę wolnych opublikowanych terminów oraz maksymalnie trzy najbliższe propozycje w lokalnej strefie IANA organizacji.
- Błąd odczytu konkretnego instruktora jest pokazywany oddzielnie i nigdy nie jest interpretowany jako zero wolnych terminów.
- Porównanie wykorzystuje istniejący endpoint availability-slots z filtrem student_id. Serwer wyklucza terminy kolidujące z bieżącymi claims kursanta, instruktora, pojazdu i lokalizacji.
- W przypadku zmiany strefy czasu granice dnia są wyznaczane w strefie organizacji, a limit 90 dni jest liczony jako dni kalendarzowe, nie jako liczba godzin.

## Granice bezpieczeństwa

- Widoczność instruktorów, kursanta i zasobów pozostaje ograniczona przez istniejące tenant/own/assigned scopes.
- Funkcja jest tylko odczytem; nie tworzy terminów, rezerwacji ani claims i nie wysyła powiadomień.
- Wynik jest podglądem, nie gwarancją dostępności. Każdy zapis i rezerwacja nadal wykonują transakcyjną kontrolę ScheduleClaimService/PostgreSQL.
- Nie zmieniono uprawnień, migracji, API kontraktu, aktywacji OSK ani integracji zewnętrznych.

## Testy akceptacyjne

- Chromium E2E tworzy dwa terminy dla różnych instruktorów, zajmuje jeden z nich jazdą kursanta i potwierdza, że porównanie pokazuje zero wolnych terminów dla instruktora zajętego oraz jeden dla drugiego.
- Frontend lint, typecheck, build i pełny browser-e2e pozostają wymaganymi bramkami.
