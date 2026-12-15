# 270. Przesuwanie jazd w tygodniowym widoku pojazdów

## Cel

Umożliwić biuru zmianę przydziału pojazdu i terminu jazdy bez wychodzenia z tygodniowego grafiku pojazdów. Widok pojazdu otrzymuje taką samą bezpieczną ścieżkę edycji jak widok instruktorów.

## Zachowanie

- Zaplanowana formalna jazda może być przeciągnięta na dzień w kolumnie innego pojazdu.
- Przed zapisem otwiera się istniejący edytor jazdy z uzupełnionym dniem, godziną i pojazdem docelowym.
- Operator może również otworzyć ten sam edytor przez natywny przycisk „Edytuj / przesuń” z klawiatury lub ekranu dotykowego; target ma co najmniej 44 px.
- Godzina docelowa jest rozwiązywana w strefie IANA aktywnej organizacji, nie w strefie przeglądarki. Nieistniejąca lub niejednoznaczna godzina DST wymaga ręcznego wyboru.
- Przesunięcie nie zapisuje się automatycznie po dropie. Operator jawnie potwierdza zmianę w edytorze.

## Integralność

- Zapis używa istniejącego PATCH /api/v1/training-sessions/{id}, aktualnego If-Match ETag i odpowiedzi z nową wersją.
- Backend ponownie sprawdza tenant scope, uprawnienia, aktywność kursu, wszystkie zasoby i kolizje w ScheduleClaimService/PostgreSQL.
- Konflikt lub nieaktualna wersja odrzuca zmianę. Widok i przeciągnięcie nie rezerwują pojazdu.
- Jazdy zakończone i anulowane nie są przeciągane ani edytowane.
- Nie dodano endpointu, migracji, uprawnienia, automatycznego grantu, dostawcy ani powiadomienia.

## Testy

- Chromium: przeciągnięcie zaplanowanej jazdy do innego pojazdu i dnia, prefill OSK-local start/end, PATCH z If-Match i nowym ETag, potwierdzenie pojazdu w odpowiedzi.
- Chromium: dostępna klawiaturowo i dotykowo akcja edycji/przesunięcia z pojazdowego widoku tygodniowego.
- Pełne frontend quality, browser-e2e, PostgreSQL runtime, Implementation CI i API Contract Gate.

## Granice projektu

Bez SMS/e-mail/push, płatnych dostawców/planów/kredytów, produkcji/demo, aktywacji CRM/OSK i zmian PKK/PWPW. CRM pozostaje **NIE WYDAWAĆ**, A21 pozostaje `BLOCKED_EXTERNAL_EVIDENCE`.
