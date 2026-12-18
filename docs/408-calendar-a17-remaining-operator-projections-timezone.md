# 408. Kalendarz — pozostałe projekcje operacyjne w strefie OSK (A17)

## Luka

Dotychczasowe testy funkcjonalne obejmowały dyspozytornię, mobilne agendy, kolejkę nieprzydzielonych jazd i PDF planu dnia, ale nie dowodziły dla tych projekcji, że ich cywilna data i godziny pozostają w strefie organizacji, kiedy urządzenie operatora działa w innej strefie.

## Zakres dowodu

PR #455 dodaje pięć scenariuszy Chromium. Przeglądarka działa w `Pacific/Auckland`, organizacja testowa w `America/Los_Angeles`, a kontrolowany instant `2026-09-15T17:00:00Z` odpowiada wtorkowi 15 września, 10:00 w OSK i kolejnej dacie w Auckland.

1. Dyspozytornia pokazuje przypisaną jazdę 10:00–11:00 i jazdę bez pojazdu 12:00–13:00 w prawidłowych pasach.
2. Mobilny plan instruktora pokazuje 15.09.2026 i 10:00–11:00.
3. Mobilny plan pojazdu pokazuje 15.09.2026 i 10:00–11:00.
4. Kolejka jazd do przydzielenia formatuje nieprzydzieloną jazdę jako 15.09.2026, 12:00, bez przesunięcia do godziny urządzenia.
5. PDF planu dnia pobiera datę cywilną 2026-09-15, zwraca nagłówek strefy `America/Los_Angeles` i zawiera syntetyczny wpis 10:00.

## Granice i status

Testy korzystają z syntetycznych rekordów CI i istniejących ścieżek aplikacji. Bez nowych endpointów, migracji, uprawnień, grantów, automatycznego planowania, rezerwacji, powiadomień, płatności, płatnych dostawców, produkcji/demo, PKK/PWPW i aktywacji OSK.

Pakiet dowodzi pięciu kolejnych projekcji, ale nie zastępuje niezależnego odbioru operatora i nie zamyka A17. CRM pozostaje **NIE WYDAWAĆ**; A21 pozostaje `BLOCKED_EXTERNAL_EVIDENCE`.

## Weryfikacja

Pełne Implementation CI, browser-e2e, PostgreSQL runtime shardy, backend/frontend quality, migrations/restore, contracts/traceability, secret scan oraz API Contract Gate muszą zakończyć się sukcesem na identycznym finalnym SHA przed merge.
