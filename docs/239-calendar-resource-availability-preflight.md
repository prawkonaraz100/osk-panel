# 239. Podgląd konfliktów zasobów przed zapisem jazdy

## Zakres

- Formularz dodawania formalnej jazdy pokazuje pomocniczy podgląd nakładających się wpisów dla kursanta, instruktora, pojazdu i zarządzanej lokalizacji.
- Podgląd korzysta z kompletu wpisów już pobranych dla aktualnego zakresu kalendarza, niezależnie od filtrów prezentacji.
- Stosuje przedział półotwarty `[starts_at, ends_at)`: jazdy stykające się końcem/początkiem nie są konfliktem.
- Każdy konflikt pokazuje typ zasobu, nazwę, czas i wpis, który zajmuje zasób.
- Dla terminu poza załadowanym zakresem UI nie pokazuje fałszywego „wolne”, tylko prosi o odświeżenie zakresu.

## Granice bezpieczeństwa

- Podgląd jest wyłącznie informacyjny. Nie rezerwuje zasobów, nie zapisuje claimów i sam nie blokuje przycisku zapisu.
- Nie obejmuje wszystkich reguł serwerowych, w tym nieobecności instruktora. Zmiana danych po pobraniu projekcji może unieważnić wynik.
- Ostatecznym źródłem prawdy pozostają transakcyjne `ScheduleClaimService` i PostgreSQL exclusion constraints; zapis jest atomowo odrzucany przy konflikcie.
- Nie dodano endpointu, migracji, uprawnień, providerów, kolejki oczekujących ani powiadomień.

## Weryfikacja

Chromium E2E tworzy zajętą jazdę, wybiera te same cztery zasoby dla nakładającej się jazdy i sprawdza widoczny konflikt dla kursanta, instruktora, pojazdu i lokalizacji. Test potwierdza, że samo otwarcie podglądu nie tworzy drugiego wydarzenia ani rezerwacji.

## Dalsze braki

To etap informacyjnego preflight. Osobny serwerowy endpoint porównania dostępności, wyszukiwanie wolnych slotów w zakresie wielu zasobów, widok biura/zasobów, pełna obsługa klawiatury i optymalizacja mobilna pozostają osobnymi etapami; nie wolno traktować podglądu klienta jako autorytatywnej dostępności.
