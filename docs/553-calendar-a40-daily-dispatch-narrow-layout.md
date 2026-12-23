# 553. A40 — dostępna dzienna dyspozytornia przy wąskim viewport

## Luka potwierdzona na bazie main `07d283dc8739c4f1e3e9e2bb1231d2027a98ca57`

A40 ma już ogólny test braku poziomego overflow kalendarza przy 320/360/640/768/1280 CSS px oraz osobny pakiet 200% efektywnego powiększenia dla karty pulpitu, mobilnej agendy instruktora i edytora jazdy. Te testy nie weryfikowały jednak wypełnionej dziennej dyspozytorni z obiema perspektywami zasobów i nowo dodanymi oknami dostępności (#552). CSS nagłówka zasobu utrzymywał nazwę i licznik w jednym rzędzie, a jawna akcja edycji miała wysokość 40 px.

## Zmiana

- Nagłówek pasa zasobu może zawijać nazwę i licznik w osobnych wierszach; długie nazwy nie wypychają karty poza jej kontener.
- Jawna akcja „Edytuj / przypisz jazdę” ma minimalną wysokość 44 CSS px.
- Dodano Chromium E2E dla wypełnionej dziennej dyspozytorni przy szerokości 320 i 360 CSS px. Test przełącza perspektywę instruktorów/pojazdów, sprawdza widoczność opublikowanej dostępności, długi tytuł jazdy, geometrię akcji i brak overflow strony oraz karty zasobu.
- Zaktualizowano specyfikację ekranu i traceability A40.

## Granice

Wyłącznie prezentacja istniejących projekcji. Bez nowych endpointów, migracji, uprawnień, grantów, zapisów, rezerwacji, auto-przydziału, powiadomień, SMS/e-mail/push, płatnych dostawców, płatności, produkcji/demo, aktywacji CRM/OSK i zmian PKK/PWPW. Nie zmieniono logiki harmonogramu, tenant scope, claims, preflightu, If-Match ani jawnego zapisu jazdy.

CRM pozostaje **NIE WYDAWAĆ**; A17 **OPEN**; A21 **BLOCKED_EXTERNAL_EVIDENCE**. Automatyczny test nie zastępuje niezależnego odbioru czytnika ekranu, kontrastu i operatora.

## Weryfikacja

Wymagane pełne Implementation CI oraz API Contract Gate SUCCESS na identycznym finalnym SHA przed squash-merge.
