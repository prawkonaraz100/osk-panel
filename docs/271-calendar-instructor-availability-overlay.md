# 271. Nakładka grafiku pracy i nieobecności w tygodniowym planerze instruktorów

## Cel
Biuro widzi w jednym tygodniowym widoku zapisane godziny pracy instruktora oraz jego nieobecności, obok istniejących jazd. Nie musi przechodzić do osobnych edytorów, aby sprawdzić, czy wpis znajduje się w zadeklarowanym oknie pracy lub w czasie nieobecności.

## Zachowanie
- Każda kolumna instruktora w widoku „Instruktorzy” pokazuje siedem dni tygodnia z zapisanymi przedziałami grafiku tygodniowego.
- Nieobecności są nakładane na właściwe lokalne dni i prezentowane oddzielnym oznaczeniem; przedział przechodzący przez granicę dnia jest rozcinany na widoczne fragmenty dnia.
- Dane są pobierane przez istniejące tenant-scoped GET /api/v1/instructors/{id}/weekly-template oraz GET /api/v1/instructors/{id}/absences.
- Strefa czasu pochodzi z kontekstu aktywnej organizacji. Nieobecności są prezentowane po konwersji do tej strefy, a grafiki tygodniowe pozostają lokalnymi godzinami ściennymi.
- Błąd pobrania jest jawnie pokazywany i nie jest interpretowany jako pusty grafik.
- Zmiana instruktora lub strefy unieważnia poprzedni odczyt; spóźniona odpowiedź nie nadpisuje nowszych danych.

## Granice bezpieczeństwa
- Nakładka jest tylko do odczytu. Nie tworzy terminów, rezerwacji, claims ani zmian w grafiku.
- Istniejące edytory pozostają jedyną ścieżką zapisu; backend zachowuje dotychczasowe tenant scoping, autoryzację, audyt i blokady konfliktów.
- Nakładka nie traktuje grafiku jako gwarancji dostępności kursanta, pojazdu lub lokalizacji i nie blokuje operacji zapisu. Backendowa walidacja konfliktów pozostaje źródłem prawdy.
- Bez nowych endpointów, migracji, uprawnień, grantów, powiadomień zewnętrznych, kosztów, aktywacji CRM, produkcji/demo i zmian PKK/PWPW.

## Testy akceptacyjne
- Chromium zapisuje wtorkowy przedział pracy i nakładającą się nieobecność, otwiera tygodniowy planer i sprawdza poprawne wyświetlenie obu przedziałów oraz dni poza grafikiem.
- Pełne browser-e2e, PostgreSQL runtime, frontend quality, Implementation CI i API Contract Gate pozostają wymagane.
