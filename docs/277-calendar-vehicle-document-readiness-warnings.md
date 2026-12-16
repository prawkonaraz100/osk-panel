# 277. Ostrzeżenia o terminach dokumentów pojazdu w planerze tygodniowym

## Cel

Biuro widzi w kolumnie pojazdu tygodniowego planera, czy zapisany termin badania technicznego, OC lub AC już upłynął albo przypada w ciągu najbliższych 30 dni. Nie musi przechodzić do szczegółów każdego pojazdu, aby zauważyć zbliżający się termin.

## Źródło i reguły

- Źródłem pozostają istniejące pola odpowiedzi `GET /api/v1/vehicles`: `next_inspection_at`, `oc_valid_until`, `ac_valid_until`.
- Daty są porównywane jako cywilne daty `YYYY-MM-DD` w strefie aktywnej organizacji; nie są konwertowane na UTC instants.
- Termin wcześniejszy niż bieżąca data OSK jest oznaczony jako wygasły.
- Termin bieżący lub przypadający w ciągu kolejnych 30 dni (włącznie) jest oznaczony jako wygasający.
- Brak daty nie jest interpretowany jako ważny dokument i nie generuje pozytywnego statusu.
- Nieprawidłowa data ze źródła jest widoczna jako ostrzeżenie o nieprawidłowych danych, a nie ukrywana.
- Daty dalsze niż 30 dni nie generują ostrzeżenia.

## Granice bezpieczeństwa

- Jest to wyłącznie projekcja informacyjna istniejących danych dokumentów pojazdu.
- Ostrzeżenie nie jest decyzją o dopuszczeniu pojazdu, poradą prawną ani blokadą zapisu. Nie zmienia zasad wyboru zasobu ani walidacji serwera.
- Brak nowych endpointów, migracji, uprawnień, grantów, zapisów dokumentów, powiadomień, integracji i kosztów.
- Brak aktywacji CRM/OSK, wdrożeń produkcyjnych/demo i zmian PKK/PWPW. CRM pozostaje NIE WYDAWAĆ; A21 pozostaje BLOCKED_EXTERNAL_EVIDENCE.

## Akceptacja

- Testy jednostkowe: daty wygasłe, dzisiejsze, granica 30 dni, daty dalsze, brak daty, nieprawidłowa data i formatowanie komunikatów.
- Chromium: ostrzeżenie jest widoczne wyłącznie w odpowiedniej kolumnie pojazdu i nie blokuje istniejącej ścieżki otwarcia edytora jazdy.
- Frontend lint, typecheck, build, pełne browser-e2e, PostgreSQL runtime, Implementation CI i API Contract Gate na dokładnym finalnym SHA.
