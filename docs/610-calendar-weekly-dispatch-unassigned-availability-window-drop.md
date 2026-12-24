# 610. Kalendarz — przydział brakującego zasobu z opublikowanego okna tygodniowej dyspozytorni

## Luka operacyjna

Tygodniowa dyspozytornia ma kolejkę zaplanowanych jazd z niepełnym przydziałem zasobów. Operator powinien móc zabrać jazdę z kolejki braków, wskazać konkretne opublikowane okno brakującego pojazdu i zakończyć przydział w istniejącym edytorze bez przepisywania terminu.

## Ograniczenie modelu danych

Aktualny kontrakt `training_sessions` ma `instructor_id NOT NULL`, a endpoint tworzenia formalnej jazdy wymaga instruktora. Formularz UI dodatkowo odrzuca zapis jazdy bez kursanta lub instruktora przed wysłaniem żądania. Dlatego poprawnym, osiągalnym stanem niepełnego przydziału w obecnym modelu jest zaplanowana jazda bez pojazdu. Nie wolno tworzyć fikcyjnej jazdy bez instruktora ani czekać na odpowiedź API, której UI celowo nie wysyła.

Obsługa jazd bez instruktora wymagałaby osobnej, jawnie zatwierdzonej zmiany kontraktu i kontrolowanej migracji schematu; nie jest częścią tej pozycji i nie jest deklarowana jako wdrożona.

## Zachowanie

- Zaplanowana jazda z instruktorem, ale bez pojazdu, jest dostępna w kolejce braków tygodniowej dyspozytorni.
- Przeciągnięcie jej na konkretne opublikowane okno pojazdu ustawia pojazd i lokalny termin OSK, zachowując istniejącego instruktora.
- Okno musi obejmować pełny czas trwania jazdy; za krótkie lub nieprawidłowe okno nie otwiera edytora i nie zmienia jazdy.
- Drop otwiera istniejący edytor wersjonowanej jazdy. Nie wykonuje PATCH, nie zmienia wersji i nie rezerwuje okna.
- Operator sprawdza istniejący preflight i jawnie potwierdza zapis.
- Zapis używa istniejącego PATCH, If-Match/ETag i kanonicznej walidacji tenant, uprawnień, dokumentów, konfliktów i claims.
- Po potwierdzonym zapisie projekcja dyspozytorni odświeża się i usuwa kompletnie przypisaną jazdę z kolejki.

## Integralność i granice

- Wyłącznie istniejąca kolejka braków, projekcja GET /api/v1/availability-slots i CalendarLessonEditor.
- Bez nowych endpointów, tabel, migracji, uprawnień, grantów, ról, claims lub persystencji.
- Opublikowane okno jest wskazówką, nie gwarancją rezerwacji; serwerowy preflight i transakcyjny zapis pozostają źródłem prawdy.
- Bez automatycznego przydziału, rezerwacji, auto-save, powiadomień i integracji zewnętrznych.
- Bez SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, automatycznej aktywacji CRM/OSK i zmian PKK/PWPW.
- CRM pozostaje NIE WYDAWAĆ; A17 OPEN; A21 BLOCKED_EXTERNAL_EVIDENCE; default-deny bez zmian.

## Testy akceptacyjne

- Chromium: utworzenie jazdy bez pojazdu przez prawdziwy formularz, z zachowaniem wymaganego instruktora.
- Chromium: przeciągnięcie na okno krótsze niż jazda nie otwiera edytora, nie wykonuje PATCH i pozostawia pozycję w kolejce.
- Chromium: przeciągnięcie na właściwe okno ustawia lokalny termin i pojazd, zachowując instruktora.
- Chromium: żaden drop nie zapisuje przed jawnym potwierdzeniem; zapis używa If-Match v1 i zwraca ETag v2.
- Chromium: po zapisaniu projekcja kolejki i dyspozytorni odzwierciedla nowy stan, a pozycja znika z kolejki.
- Istniejące testy PostgreSQL, preflight, tenant isolation, claims, dostępności, planowania i drag/drop pozostają aktywne.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed Ready/merge.

## Status

IN_PROGRESS — oczekuje na pełny dowód Chromium i oba wymagane workflow na identycznym finalnym SHA.
