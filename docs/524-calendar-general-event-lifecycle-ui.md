# 524. Kalendarz — szczegóły i lifecycle ręcznego wydarzenia

## Potwierdzony brak na bazie main aace9b1

CalendarWorkspace.vue tworzył general_event przez istniejący endpoint, a kalendarz prezentował go na liście. Funkcja openLesson() obsługiwała jednak wyłącznie formalne jazdy i sesje teorii. Kliknięcie ręcznego wydarzenia nie otwierało szczegółów. Istniejące API GET/PATCH /calendar/events/{eventId} oraz POST /complete i /cancel nie miały klienta UI.

## Zakres

- Szczegóły ręcznego wydarzenia pobierane na świeżo z istniejącego tenant-scoped endpointu.
- Data i godzina formatowane w strefie IANA aktywnego OSK.
- Powiązany kursant, instruktor, pojazd i lokalizacja lub tekst własny.
- Edycja przez istniejący formularz i PATCH z If-Match.
- Zakończenie i odwołanie z jawnym potwierdzeniem, If-Match i Idempotency-Key.
- Po statusie terminalnym brak dalszej edycji i ponownej zmiany statusu.

## Granice bezpieczeństwa

Nie dodano nowych endpointów, tabel, uprawnień, grantów, ról ani automatycznych aktywacji. Serwer nadal egzekwuje CalendarEventScopeAuthorizer, walidację zasobów, shared claims, optimistic concurrency, idempotency, audit i append-only lifecycle. Brak hard delete. Brak SMS/e-mail/push, płatnych dostawców/płatności, produkcji/demo i zmian PKK/PWPW.

CRM pozostaje NIE WYDAWAĆ; A17 OPEN; A21 BLOCKED_EXTERNAL_EVIDENCE.

## Akceptacja

Chromium otwiera wydarzenie z wpisu kalendarza, odczytuje szczegóły, edytuje termin i nazwę z If-Match, kończy wydarzenie oraz odwołuje drugie z powodem. Test sprawdza odpowiedzi API, wersje, klucze idempotencji i terminalne statusy.
