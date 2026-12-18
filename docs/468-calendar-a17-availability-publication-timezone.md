# 468. Kalendarz — publikowanie wolnych terminów w strefie OSK (A17)

## Luka

Dotychczasowy test UI tworzenia i edycji pojedynczego terminu w panelu dostępności korzystał ze strefy \`Europe/Warsaw\`. Pozostały bez przekrojowego dowodu miesiąc dostępności biura i formularz terminu, gdy strefa przeglądarki jest inna niż strefa organizacji.

## Zakres dowodu

Test Chromium działa w \`Pacific/Auckland\`, a syntetyczna organizacja CI w \`America/Los_Angeles\`. Kontrolowany instant \`2026-09-15T17:00:00Z\` jest 10:00 dnia 15 września w OSK i należy już do kolejnej daty cywilnej Auckland.

Test weryfikuje:
- zakres GET listy slotów od \`2026-09-01T07:00:00Z\` do \`2026-10-01T07:00:00Z\`, czyli granice września w czasie OSK;
- utworzenie slotu 10:00–11:00 czasu szkoły i zapis instants \`17:00Z\`–\`18:00Z\`;
- lokalną etykietę slotu w panelu, bez przesunięcia na godzinę urządzenia;
- ponowny odczyt po przeładowaniu i wartości cywilne 10:00–11:00 w formularzu edycji.

## Granice

Wyłącznie syntetyczny test CI i dokumentacja istniejącego przepływu. Nie włącza rezerwacji kursantów ani per-OSK opt-in, nie publikuje ofert dla kursantów, nie tworzy rezerwacji, nie wysyła powiadomień i nie wywołuje zewnętrznych dostawców. Bez nowych endpointów, migracji, uprawnień, grantów, produkcji/demo lub zmian PKK/PWPW.

CRM pozostaje **NIE WYDAWAĆ**. A17 pozostaje otwarte do pozostałych projekcji i niezależnego odbioru operatora; A21 pozostaje \`BLOCKED_EXTERNAL_EVIDENCE\`.

## Weryfikacja

Pełne Implementation CI oraz API Contract Gate muszą zakończyć się sukcesem na identycznym finalnym SHA przed merge.
