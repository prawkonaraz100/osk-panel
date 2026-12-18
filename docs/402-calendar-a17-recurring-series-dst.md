# 402. Kalendarz — seria cykliczna przez zmianę DST

## Cel

A17 wymaga, aby cykliczne jazdy zachowywały lokalny dzień tygodnia i godzinę organizacji, nawet gdy pomiędzy wystąpieniami zmienia się offset UTC. Sam test powtarzania tygodniowego w jednym sezonie nie wykrywa przesunięcia o godzinę po zmianie czasu.

## Dowód backendowy

CalendarRecurringDrivingLessonCoreTest ustawia strefę organizacji na America/Los_Angeles i tworzy serię przez oba przejścia:
- jesień 2026: piątek 10:00 PDT staje się piątkiem 10:00 PST; UTC przesuwa się z 17:00 na 18:00;
- wiosna 2027: piątek 10:00 PST staje się piątkiem 10:00 PDT; UTC przesuwa się z 18:00 na 17:00.

Test sprawdza każdą lokalną datę/godzinę i odpowiadający jej instant UTC, a także sześć zapisanych jazd i dwanaście resource claims.

## Dowód Chromium

Chromium pracuje w America/Los_Angeles, a OSK pozostaje w Europe/Warsaw. Formularz tworzy trzy piątkowe jazdy o 10:00 czasu OSK obejmujące koniec czasu letniego w Warszawie. Test sprawdza UTC instants, lokalne daty/godziny oraz zachowanie kursu, instruktora, pojazdu i lokalizacji.

## Granice

Dowód dotyczy serii cyklicznych przez DST; nie zamyka całego A17. Pozostają generator dostępności/propozycji, waitlista, pozostałe projekcje i niezależny odbiór operatora. CRM pozostaje **NIE WYDAWAĆ**; A21 pozostaje `BLOCKED_EXTERNAL_EVIDENCE`. Bez produkcji/demo, automatycznej aktywacji OSK, SMS/e-mail/push, płatnych dostawców, płatności online i zmian PKK/PWPW.

Wymagane przed merge: pełne Implementation CI oraz API Contract Gate SUCCESS na identycznym finalnym SHA.
