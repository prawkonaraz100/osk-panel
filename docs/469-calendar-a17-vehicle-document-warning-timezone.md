# 469. A17 — ostrzeżenia ważności dokumentów pojazdu w strefie OSK

## Luka

Istniejący test `vehicle week planner surfaces document expiry warnings without blocking schedule actions` sprawdzał daty względem daty fixture w domyślnej strefie. Nie rozstrzygał regresji, gdy urządzenie ma już kolejny dzień cywilny, a OSK nadal pozostaje w dniu poprzednim.

## Dowód

Nowy test Chromium `A17 vehicle document warnings use the OSK civil date` działa w `Pacific/Auckland`, a syntetyczna organizacja w `America/Los_Angeles`. Przy `2026-09-15T17:00:00Z`:
- data urządzenia to 16.09.2026;
- data OSK to 15.09.2026;
- dokument badania technicznego ważny do 15.09.2026 ma status „wygasa dziś”, nie „wygasło”;
- OC ważne do 15.10.2026 znajduje się dokładnie na inkluzywnej granicy 30 dni;
- AC ważne do 16.10.2026 nie pokazuje ostrzeżenia.

Test sprawdza renderowaną projekcję pojazdu i legendę czasu OSK. Istniejący helper `summarizeVehicleDocumentReadiness` pozostaje źródłem klasyfikacji dat; zakres nie dodaje endpointu, migracji, uprawnienia ani nowego zapisu domenowego.

## Granice

Ostrzeżenia są informacyjne i nie blokują planowania. Bez SMS/e-mail/push, dostawców, PKK/PWPW, produkcji/demo, automatycznej aktywacji OSK i zmian CRM. A17 pozostaje otwarte dla pozostałych projekcji i niezależnego odbioru; A21 `BLOCKED_EXTERNAL_EVIDENCE`; CRM **NIE WYDAWAĆ**.

Wymagane przed merge: pełne Implementation CI oraz API Contract Gate na identycznym finalnym SHA.
