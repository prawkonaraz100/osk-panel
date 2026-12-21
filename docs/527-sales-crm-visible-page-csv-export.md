# 527. CRM — bezpieczny eksport widocznej strony leadów do CSV

## Potwierdzony brak na bazie main 345be7e

Lista leadów obsługiwała wyszukiwanie, filtry, sortowanie i stronicowanie, ale nie udostępniała eksportu. Import CSV był dostępny, natomiast brakowało eksportu aktualnie widocznej strony. Nie istniał endpoint ani operacja OpenAPI eksportu.

## Zakres

- Eksportuje wyłącznie rekordy aktualnie załadowanej i ostatnio poprawnie odświeżonej strony.
- Zachowuje bieżącą kolejność i filtry listy; nie pobiera kolejnych stron ani leadów spoza widocznego wyniku.
- Plik UTF-8 z BOM, wiersze CRLF, wszystkie pola cytowane, cudzysłowy podwajane.
- Wartości tekstowe rozpoczynające się od znaków formuł arkusza (=, +, -, @; również po białych znakach) otrzymują apostrof ochronny.
- Eksport zawiera pola rejestrowe i operacyjne listy; nie dodaje PESEL, PKK, dokumentów, danych płatniczych, historii kontaktów ani danych kursanta.
- Eksport jest wyłączony przy błędzie odświeżenia, pustej stronie lub braku poprawnego wyniku listy.

## Granice bezpieczeństwa

- Bez nowego endpointu, tabeli, uprawnienia, grantu lub automatycznej aktywacji.
- Korzysta wyłącznie z danych już zwróconych do autoryzowanej listy w aktywnej organizacji; eksport nie rozszerza zakresu danych.
- Nie wykonuje żadnej komunikacji, konwersji, zapisu ani działania na danych źródłowych.
- Bez zewnętrznych dostawców, SMS/e-mail/push, płatności, produkcji/demo i zmian PKK/PWPW.

## Akceptacja

- Test jednostkowy sprawdza BOM, CRLF, cytowanie pól i neutralizację formuł.
- Chromium pobiera plik z widocznej strony i sprawdza nazwę, UTF-8 BOM, formułę ochronną i wartości.
- Typecheck, lint, testy przeglądarkowe i pełne bramki CI pozostają wymagane.
