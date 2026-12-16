# 275. Szybka edycja grafiku instruktora z planera tygodniowego

## Cel
Biuro może przejść z kolumny konkretnego instruktora bezpośrednio do edycji jego tygodniowego grafiku pracy albo nieobecności. Nie musi otwierać ogólnego panelu dostępności i ponownie wyszukiwać instruktora.

## Zachowanie
- Nakładka dostępności w tygodniowym planerze instruktorów udostępnia dwie jawne akcje: „Edytuj grafik” i „Edytuj nieobecności”.
- Każda akcja otwiera istniejący panel „Dostępność i rezerwacje”, rozwija odpowiedni istniejący edytor i wstępnie wybiera instruktora z kolumny.
- Edytory pobierają aktualne dane z istniejących tenant-scoped endpointów weekly-template albo absences. Błąd odczytu pozostaje błędem, nie pustym grafikiem.
- Zapis pozostaje w istniejącym edytorze: walidacja, jawne potwierdzenie nieobecności, endpoint PUT, autoryzacja, audyt i backendowe blokady konfliktów bez zmian.
- Brak automatycznego generowania lub publikowania terminów. Operator nadal musi jawnie uruchomić istniejącą akcję generowania, jeśli jej potrzebuje.
- Kontrolki są klawiaturowo dostępne i nie zasłaniają drag-and-drop jazd poza obszarem nakładki.

## Granice
- Bez nowych endpointów, migracji, uprawnień, grantów, ról, providerów, SMS/e-mail/push, kosztów, zmian PKK/PWPW, produkcji/demo ani aktywacji CRM/OSK.
- CRM pozostaje NIE WYDAWAĆ; A21 pozostaje BLOCKED_EXTERNAL_EVIDENCE.

## Testy akceptacyjne
- Chromium: z kolumny instruktora otworzyć edytor tygodniowego grafiku i potwierdzić automatyczny wybór dokładnie tego instruktora oraz odczyt jego danych.
- Chromium: z tej samej kolumny otworzyć edytor nieobecności i potwierdzić automatyczny wybór instruktora oraz odczyt jego danych.
- Istniejące testy zapisu grafiku, generowania terminów, konfliktów nieobecności, tenant scope i audytu pozostają bez zmian.
- Pełne frontend quality, browser-e2e, PostgreSQL runtime, Implementation CI i API Contract Gate na dokładnym finalnym SHA.
