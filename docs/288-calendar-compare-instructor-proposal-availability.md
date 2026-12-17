# 288. Kalendarz — porównanie dostępności instruktorów w generatorze propozycji

## Problem operacyjny

Generator propozycji grafiku jazd wymagał wskazania jednego instruktora przed podglądem. Przy planowaniu pierwszych jazd po konwersji leada biuro musiało powtarzać ten sam zakres dat i parametry dla kolejnych instruktorów, a następnie ręcznie porównywać wyniki.

## Zachowanie

- Operator wybiera kursanta, aktywny kurs, zakres dat, czas jazdy, krok oraz opcjonalny pojazd i lokalizację.
- Może wskazać od 2 do 8 aktywnych instruktorów i jednym działaniem wygenerować osobny podgląd dostępności dla każdego.
- Wyniki pokazują liczbę wolnych i konfliktowych propozycji oraz najbliższy wolny termin; sortowanie preferuje większą liczbę wolnych terminów, a następnie mniejszą liczbę konfliktów.
- Błąd dla jednego instruktora jest pokazany w jego wierszu i nie ukrywa wyników pozostałych.
- Operator wybiera jednego instruktora, przegląda jego konkretne terminy i może jawnie zapisać tylko jego zaznaczone propozycje.
- Każdy podgląd korzysta z istniejącego, sesyjnego tokenu propozycji; akceptacja nadal jest pojedynczą, atomową operacją dla wybranego instruktora.
- Zmiana kursu, zakresu dat, czasu, kroku, pojazdu lub lokalizacji unieważnia poprzednie podglądy, aby nie użyć nieaktualnych wyników.

## Granice bezpieczeństwa

- Bez nowych endpointów, migracji, uprawnień, grantów, scope ani persystencji.
- Każdy instruktor jest walidowany przez istniejący endpoint preview i jego autoryzację tenant/scope.
- Podgląd nie tworzy jazd, slotów ani rezerwacji. Zapis następuje wyłącznie po świadomej akceptacji dla wybranego instruktora.
- Akceptacja zachowuje istniejącą atomową walidację, idempotencję, kontrolę konfliktów i token związany z sesją/membership/organizacją.
- Brak SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, automatycznego włączania CRM/OSK i zmian PKK/PWPW.
- CRM pozostaje NIE WYDAWAĆ; A21 pozostaje BLOCKED_EXTERNAL_EVIDENCE.

## Testy akceptacyjne

- Chromium: dwa różne grafiki instruktorów, porównanie wyników z odmienną dostępnością, wybór instruktora z większą liczbą wolnych terminów, brak zapisów przed akceptacją oraz zapis wyłącznie propozycji wybranego instruktora.
- Zachowane dotychczasowe testy generatora pojedynczego instruktora, konfliktów, wygasania/ponownej walidacji tokenu i atomowej akceptacji.
- Pełne frontend quality, PostgreSQL runtime, Chromium, Implementation CI i API Contract Gate na tym samym SHA przed merge.
