# 519. Quick-create w częściowo zajętym tygodniowym grafiku

## Luka operacyjna

W tygodniowym widoku dispatch przyciski szybkiego dodania jazdy dla instruktora i pojazdu były renderowane wyłącznie wtedy, gdy dany zasób nie miał żadnej jazdy w danym dniu. Jedna zaplanowana jazda ukrywała więc możliwość szybkiego dodania kolejnej, mimo że pozostała część dnia mogła być wolna.

## Zmiana

- Quick-create jest widoczny dla każdego dnia i zasobu, jeżeli istnieje wolne 60-minutowe okno w zakresie 08:00–19:00.
- Sugestia wybiera najwcześniejszą wolną granicę półgodzinną, uwzględniając bieżące zajętości instruktora lub pojazdu.
- Etykieta pokazuje proponowaną godzinę.
- Formularz nadal wymaga jawnego zapisu operatora; otwarcie lub anulowanie formularza nie tworzy rezerwacji ani jazdy.
- Jeżeli dzień jest pusty i nie ma wolnego okna, pozostaje komunikat o braku dostępnego czasu. Gdy dzień ma już jazdy, nie wyświetlamy mylącego komunikatu „Brak jazd”.

## Bezpieczeństwo i granice

Nie dodano endpointów, tabel, uprawnień ani automatycznych rezerwacji. Serwerowy preflight i transakcyjne claims pozostają jedynym autorytatywnym sprawdzeniem konfliktów. Bez SMS/e-mail/push, płatnych dostawców, produkcji/demo, automatycznej aktywacji OSK i zmian PKK/PWPW.

## Akceptacja

Chromium sprawdza częściowo zajęty dzień dla instruktora i pojazdu, propozycję 09:00 po zajętości 08:00–09:00, poprawne wstępne dane formularza i brak POST po anulowaniu obu formularzy.
