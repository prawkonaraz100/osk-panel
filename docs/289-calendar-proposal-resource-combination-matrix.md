# 289. Kalendarz — porównanie propozycji dla kombinacji instruktora i pojazdu

## Problem operacyjny

Porównanie propozycji grafiku dla wielu instruktorów (#288) używało jednego, wspólnego filtra pojazdu. Przy planowaniu biuro nadal musiało powtarzać ten sam podgląd dla różnych samochodów, nawet gdy instruktor był już wybrany. Macierz opublikowanych slotów nie zastępowała rzeczywistych propozycji jazd, ponieważ korzysta z innego źródła dostępności.

## Zachowanie

- W trybie porównania operator wybiera od 2 do 8 aktywnych instruktorów i opcjonalnie do 4 pojazdów.
- System generuje osobny, niezależny podgląd generatora propozycji dla każdej pary instruktor–pojazd, maksymalnie 16 kombinacji.
- Bez zaznaczenia pojazdów używany jest pojazd z głównego formularza albo jawny wariant bez pojazdu.
- Każdy wynik pokazuje dokładną parę zasobów, liczbę wolnych i konfliktowych propozycji oraz najbliższy termin. Sortowanie preferuje więcej wolnych propozycji, mniej konfliktów, następnie deterministyczną nazwę zasobu.
- Błąd jednej pary nie ukrywa pozostałych wyników. Każda kombinacja ma odrębny stan i podpisany token preview z istniejącego endpointu.
- Operator wybiera dokładnie jedną kombinację, przegląda jej terminy i może jawnie zapisać tylko zaznaczone propozycje dla tej pary.
- Zmiana kursu, zakresu, długości, kroku, lokalizacji lub pojazdu w głównym formularzu unieważnia poprzednie podglądy. Wybór wyniku nie unieważnia tokenu wybranej kombinacji.

## Integralność i granice

- Wyłącznie istniejący tenant-scoped POST preview oraz POST accept; bez nowych endpointów, migracji, uprawnień, grantów, scope ani persystencji.
- Każda para jest walidowana przez istniejący endpoint i kanoniczną autoryzację zasobów.
- Preview nie tworzy jazd, slotów, rezerwacji ani claims.
- Akceptacja dotyczy jednego wybranego tokenu i pozostaje atomowa, idempotentna, wersjonowana i ponownie walidowana przez backend/PostgreSQL.
- Limit 16 kombinacji ogranicza równoległy fan-out i obciążenie endpointu.
- Brak SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, automatycznego włączania CRM/OSK i zmian PKK/PWPW.
- CRM pozostaje NIE WYDAWAĆ; A21 pozostaje BLOCKED_EXTERNAL_EVIDENCE.

## Testy akceptacyjne

- Chromium: dwa różne grafiki instruktorów × dwa pojazdy dają cztery osobne preview z dokładnymi parametrami par.
- Chromium: wybranie jednej kombinacji ustawia oba zasoby, a jawna akceptacja zapisuje wyłącznie jazdy tej pary.
- Chromium: brak zapisów przed akceptacją; istniejące testy izolacji błędów per instruktor, ponowienia, pojedynczego preview i atomowej akceptacji pozostają aktywne.
- Pełne frontend quality, PostgreSQL runtime, Chromium, Implementation CI i API Contract Gate na tym samym finalnym SHA przed merge.
