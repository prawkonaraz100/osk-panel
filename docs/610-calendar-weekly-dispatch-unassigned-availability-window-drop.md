# 610. Kalendarz — przydział brakującego zasobu z opublikowanego okna tygodniowej dyspozytorni

## Luka operacyjna

Tygodniowa dyspozytornia ma kolejkę zaplanowanych jazd bez instruktora lub pojazdu oraz obsługuje przeciąganie jazd na opublikowane okna dostępności. Brakuje pełnego dowodu i instrukcji dla połączenia obu przepływów: operator powinien móc zabrać jazdę z kolejki braków, wskazać konkretne okno brakującego zasobu i zakończyć przydział w istniejącym edytorze bez przepisywania terminu.

## Zachowanie

- Zaplanowana jazda bez instruktora lub bez pojazdu jest dostępna w kolejce braków tygodniowej dyspozytorni.
- Przeciągnięcie jazdy bez instruktora na konkretne opublikowane okno instruktora wypełnia instruktora i lokalny termin OSK.
- Przeciągnięcie jazdy bez pojazdu na konkretne opublikowane okno pojazdu wypełnia pojazd i lokalny termin OSK.
- Zasób, który był już przypisany, pozostaje zachowany. Gdy brakuje obu zasobów, operator może uzupełnić drugi w tym samym edytorze.
- Okno musi obejmować pełny czas trwania jazdy; za krótkie lub nieprawidłowe okno nie otwiera edytora.
- Drop otwiera istniejący edytor wersjonowanej jazdy. Nie wykonuje PATCH, nie zmienia wersji i nie rezerwuje okna.
- Operator uzupełnia pozostałe wymagane dane, sprawdza istniejący preflight i jawnie potwierdza zapis.
- Zapis używa istniejącego PATCH, If-Match/ETag i kanonicznej walidacji tenant, uprawnień, dokumentów, konfliktów i claims.

## Integralność i granice

- Wyłącznie istniejąca kolejka braków, projekcja GET /api/v1/availability-slots i CalendarLessonEditor.
- Bez nowych endpointów, tabel, migracji, uprawnień, grantów, ról, claims lub persystencji.
- Opublikowane okno jest wskazówką, nie gwarancją rezerwacji; serwerowy preflight i transakcyjny zapis pozostają źródłem prawdy.
- Bez automatycznego przydziału, rezerwacji, auto-save, powiadomień i integracji zewnętrznych.
- Bez SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, automatycznej aktywacji CRM/OSK i zmian PKK/PWPW.
- CRM pozostaje NIE WYDAWAĆ; A17 OPEN; A21 BLOCKED_EXTERNAL_EVIDENCE; default-deny bez zmian.

## Testy akceptacyjne

- Chromium: jazda bez instruktora z kolejki braków przeciągnięta na opublikowane okno instruktora otrzymuje lokalny termin i instruktora, zachowując pojazd.
- Chromium: jazda bez pojazdu z kolejki braków przeciągnięta na opublikowane okno pojazdu otrzymuje lokalny termin i pojazd, zachowując instruktora.
- Chromium: żaden drop nie zapisuje przed jawnym potwierdzeniem; zapis używa aktualnego If-Match i zwiększa ETag.
- Chromium: po zapisaniu pierwszej jazdy projekcja kolejki i dyspozytorni odzwierciedla nowy stan przed następną operacją.
- Istniejące testy PostgreSQL, preflight, tenant isolation, claims, dostępności, planowania i drag/drop pozostają aktywne.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed Ready/merge.

## Status

IN_PROGRESS — oczekuje na pełny dowód Chromium i oba wymagane workflow na identycznym finalnym SHA.
