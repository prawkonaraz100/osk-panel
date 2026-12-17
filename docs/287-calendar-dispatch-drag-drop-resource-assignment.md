# 287. Kalendarz — przeciągnij i upuść w dyspozytorni dnia

## Problem operacyjny

Dyspozytornia dnia zestawia jazdy przy instruktorach i pojazdach, ale przypisanie lub zmiana zasobu nadal wymaga ręcznego otwarcia edytora i wyboru pola. Przy wielu jazdach biuro musi wielokrotnie przełączać uwagę między listą braków i selektorami.

## Zachowanie

- Zaplanowaną jazdę można przeciągnąć z listy „Wymaga przydziału” lub z istniejącej linii zasobu na linię docelowego instruktora albo pojazdu.
- Upuszczenie wyłącznie przygotowuje edycję w istniejącym drawerze; wstępnie uzupełnia docelowy zasób i zachowuje pozostałe dane oraz czas jazdy.
- Żaden zapis nie następuje w wyniku samego przeciągnięcia. Operator widzi wartości i jawnie zatwierdza „Zapisz zmianę”.
- Edytor pobiera aktualną wersję jazdy, zapisuje z If-Match, a serwer ponownie sprawdza tenant/scope, kolizje i dostępność zasobów. Konflikt pozostaje błędem 409, bez częściowej zmiany.
- Przycisk „Edytuj / przypisz” pozostaje dostępną klawiaturowo alternatywą dla przeciągania.
- Działa dla instruktora i pojazdu, na desktopie i ekranach dotykowych z obsługą drag/drop; istniejące widoki tygodniowe pozostają bez zmian.

## Granice bezpieczeństwa

- Wykorzystuje istniejące projekcje wydarzeń i istniejący edytor jazdy oraz PATCH; bez nowych endpointów, uprawnień, grantów, persystencji ani poszerzenia tenant scope.
- Nie wykonuje automatycznych zapisów, zmian kursanta/kursu/statusu, naliczeń ani powiadomień.
- Bez SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, automatycznego włączania CRM/OSK i zmian PKK/PWPW.
- CRM pozostaje NIE WYDAWAĆ; A21 pozostaje BLOCKED_EXTERNAL_EVIDENCE.

## Testy akceptacyjne

- Chromium: przeciągnięcie nieprzydzielonej jazdy do pojazdu otwiera edytor z wybranym pojazdem, ale nie zmienia danych przed zatwierdzeniem.
- Chromium: po jawnym zapisie jazda otrzymuje wersję v2; przeciągnięcie jej do innego instruktora przygotowuje edytor, a jawny zapis z If-Match v2 tworzy wersję v3.
- Pełne frontend quality, PostgreSQL runtime, Chromium, Implementation CI i API Contract Gate na tym samym SHA przed merge.
