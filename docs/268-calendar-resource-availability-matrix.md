# 268. Porównanie dostępności według instruktorów i pojazdów

## Cel

Biuro może porównać opublikowane terminy dla jednego kursanta w dwóch perspektywach: według instruktorów albo według pojazdów. Pozwala to znaleźć zasób z pasującym terminem bez ręcznego przełączania pojedynczego filtra i wykonywania wielu osobnych wyszukiwań.

## Zachowanie

- Operator wybiera kursanta, zakres dat (1–90 dni), wymaganą długość terminu i opcjonalną lokalizację.
- Tryb „Instruktorzy” porównuje maksymalnie sześciu wybranych instruktorów; pojazd pozostaje opcjonalnym filtrem.
- Tryb „Pojazdy” porównuje maksymalnie sześć wybranych pojazdów; instruktor pozostaje opcjonalnym filtrem.
- Każdy zasób otrzymuje osobny wynik z liczbą wolnych opublikowanych terminów i maksymalnie trzema najbliższymi propozycjami.
- Błąd odczytu konkretnego zasobu pozostaje odrębny od wyniku „brak wolnych terminów”; ponowienie dotyczy wyłącznie błędnych odczytów.
- Zmiana trybu, kursanta, zasobów lub kryteriów unieważnia poprzednie porównanie.
- Granice dat są interpretowane w strefie IANA aktywnej organizacji, z końcem zakresu wyłącznym po lokalnej północy następnego dnia.

## Granice bezpieczeństwa

- Odczyty używają istniejącego tenant-scoped endpointu availability-slots z student_id i dokładnym filtrem staff_id albo vehicle_id.
- Istniejące zakresy widoczności kursanta i zasobów pozostają egzekwowane przez serwer; UI nie rozszerza list ani uprawnień.
- Porównanie jest tylko odczytem. Nie tworzy terminów, rezerwacji ani claims i nie wysyła powiadomień.
- Wynik jest podglądem, nie gwarancją dostępności. Każdy zapis i rezerwacja ponownie sprawdzają aktualne claims przez ScheduleClaimService/PostgreSQL.
- Bez migracji, nowych endpointów, nowych uprawnień, automatycznych grantów, aktywacji OSK/CRM, zewnętrznych providerów, kosztów, produkcji/demo i zmian PKK/PWPW.

## Testy akceptacyjne

- Chromium: porównanie kilku instruktorów dla kursanta, niezależne błędy odczytu i ponowienie wyłącznie błędnych wyników.
- Chromium: porównanie co najmniej dwóch pojazdów dla tego samego kursanta i instruktora; oba wyniki zawierają wyłącznie terminy zwrócone przez serwerowe filtry zasobów.
- Frontend lint, typecheck, build, pełne browser-e2e, PostgreSQL runtime, Implementation CI i API Contract Gate.
