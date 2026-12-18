# 407. Kalendarz — nakładka grafiku i nieobecności instruktora w czasie OSK (A17)

## Luka i zakres

Nakładka tygodniowego planera łączy lokalny tygodniowy szablon pracy instruktora z przedziałami nieobecności zapisanymi jako instants. Musi rozcinać absencję na dni cywilne aktywnej organizacji, niezależnie od strefy urządzenia. To osobna projekcja od planów tygodniowych/osi dnia (#447), serii i generatora DST (#448–#453).

## Dowód dodany w PR #454

Chromium działa w `Pacific/Auckland`, a syntetyczna organizacja ma `America/Los_Angeles`. Dla lokalnego wtorku 2026-09-15 test:
- zapisuje wtorkowy grafik pracy 09:00–12:00;
- zapisuje nieobecność od wtorku 23:00 do środy 01:00 czasu OSK;
- sprawdza kanoniczne instants UTC: 2026-09-16T06:00:00Z–2026-09-16T08:00:00Z;
- po ponownym załadowaniu tygodniowego planera potwierdza fragment 23:00–24:00 we wtorek i 00:00–01:00 w środę;
- potwierdza, że nieobecność nie jest przesunięta na datę/godziny urządzenia i że lokalny przedział pracy pozostaje 09:00–12:00.

## Granice

Syntetyczne dane wyłącznie w CI. Nie dodano API, migracji, uprawnień, grantów ani zapisów poza normalną ścieżką ustawienia testowego grafiku/nieobecności. Nie ma automatycznego przeplanowania, rezerwacji ani powiadomień. Bez produkcji/demo, automatycznej aktywacji OSK, PKK/PWPW, SMS/e-mail/push, płatności i płatnych dostawców.

A17 pozostaje otwarte dla pozostałych projekcji, pełnego audytu i niezależnego odbioru operatora. CRM pozostaje **NIE WYDAWAĆ**, A21 `BLOCKED_EXTERNAL_EVIDENCE`.
