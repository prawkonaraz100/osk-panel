# 507. Kalendarz — dostępność instruktora w dyspozytorni tygodnia

## Luka operacyjna

Widok „Instruktorzy” prezentuje zapisane godziny pracy i nieobecności przez istniejącą nakładkę InstructorAvailabilityOverlay. Dyspozytornia tygodnia pokazuje obciążenie oraz jazdy siedem dni, ale nie prezentuje obok nich tych samych informacji. Dyspozytor musi przełączyć widok, aby ocenić kontekst grafiku i nieobecności.

## Zakres

- Każdy wiersz instruktora w tygodniowej dyspozytorni pokazuje istniejącą nakładkę godzin pracy i nieobecności dla tego samego tygodnia OSK.
- Nakładka korzysta z istniejących tenant-scoped GET /api/v1/instructors/{id}/weekly-template i GET /api/v1/instructors/{id}/absences.
- Daty nieobecności są konwertowane do aktywnej strefy IANA OSK; lokalne przedziały grafiku tygodniowego pozostają godzinami ściennymi.
- Istniejące akcje „Edytuj grafik” i „Edytuj nieobecności” otwierają dotychczasowy AvailabilityPanel z wybranym instruktorem i właściwą sekcją.
- Stan ładowania, błąd pobrania i pusty dzień zachowują semantykę istniejącej nakładki.
- Zmiana instruktora lub strefy unieważnia starsze żądania; spóźniona odpowiedź nie nadpisuje nowszych danych.

## Granice

Nakładka jest tylko do odczytu. Nie tworzy terminów, rezerwacji ani claims, nie blokuje zapisu jazdy i nie zastępuje backendowego preflightu. Godziny pracy nie są gwarancją dostępności pojazdu, kursanta ani lokalizacji. Brak nowych endpointów, migracji, uprawnień, grantów, ról, integracji zewnętrznych, powiadomień, produkcji/demo lub aktywacji CRM. CRM pozostaje NIE WYDAWAĆ; A17 OPEN; A21 BLOCKED_EXTERNAL_EVIDENCE.

## Test akceptacyjny

Chromium sprawdza widoczność godzin pracy i nieobecności we właściwym dniu OSK w tygodniowej dyspozytorni oraz otwarcie istniejącego edytora grafiku z dokładnym kontekstem instruktora.
