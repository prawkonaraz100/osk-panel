# 521. Kalendarz — egzekwowanie dnia OSK przy zbiorczym zakończeniu jazd

## Dowód luki w main przed zmianą

Dyspozytornia dnia ograniczała wybór do 2–20 zaplanowanych jazd praktycznych z wybranego dnia lokalnego OSK, ale endpoint `POST /api/v1/calendar/driving-lessons/bulk-complete` i `TrainingSessionService::bulkComplete()` sprawdzały tenant, typ, status, wersję, kurs, obecność i zakres uprawnień bez ponownego sprawdzenia wspólnej daty lokalnej. Ręcznie skonstruowane żądanie mogło więc zakończyć jedną partią jazdy z różnych dni, wbrew kontraktowi dyspozytorni.

## Zmiana

- Backend odczytuje strefę IANA aktywnej organizacji i wymaga, aby data rozpoczęcia każdej jazdy po konwersji do tej strefy była identyczna w całej partii.
- Dzień jest liczony po czasie OSK, nie po UTC ani strefie przeglądarki.
- Naruszenie odrzuca całą partię przed zapisem obecności, kredytów, statusów, audytu i zwolnienia claims.
- Dotychczasowy przepływ dyspozytorni, jawny wybór present/absent, drugie potwierdzenie, idempotencja, wersje, tenant scope i autoryzacja każdej jazdy pozostają bez zmian.

## Testy

- PostgreSQL: dwie jazdy mają ten sam dzień UTC, ale różne dni w `America/Los_Angeles`; endpoint odrzuca partię i pozostawia obie jazdy planned, bez attendance/credit i z zachowanymi claims.
- Istniejący Chromium E2E nadal przechodzi pełny przepływ biura: wybór dwóch jazd, jawne present/absent, drugie potwierdzenie, zapis i sprawdzenie minut.
- Brak nowych endpointów, uprawnień, grantów, tabel, migracji i efektów zewnętrznych.

## Granice

CRM pozostaje **NIE WYDAWAĆ**; A17 pozostaje OPEN; A21 pozostaje BLOCKED_EXTERNAL_EVIDENCE. Bez produkcji/demo, automatycznej aktywacji OSK, SMS/e-mail/push, płatnych dostawców, płatności i zmian PKK/PWPW.
