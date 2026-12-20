# 495. Kalendarz — tygodniowy warsztat dyspozytorski

## Luka operacyjna

Istniejąca „Dyspozytornia dnia” (#286–#287) zestawia instruktorów i pojazdy dla jednego dnia. Widok tygodniowy (#276, #272) pokazuje obciążenie i oś czasu, ale nie zapewnia jednego operacyjnego pulpitu, w którym biuro może przejrzeć braki przydziałów i obciążenie zasobów przez cały tydzień. Operator musi zmieniać datę i odtwarzać kontekst przy planowaniu zmian obejmujących kilka dni.

## Zakres funkcjonalny

- Nowy widok „Dyspozytornia tygodnia” obejmuje poniedziałek–niedzielę w aktywnej strefie IANA OSK.
- Widok ma dwa zsynchronizowane obszary: instruktorzy oraz pojazdy. Każdy zasób ma siedem kolumn dni; jazda pozostaje tą samą pozycją projekcji w obu obszarach.
- Nagłówek dnia podaje liczbę formalnych jazd, kompletnie przydzielonych jazd oraz braków instruktora/pojazdu. Podsumowania zasobu pokazują liczbę jazd i rzeczywiste minuty zaplanowanych/zakończonych jazd, bez interpretacji jako wolnej dostępności lub czasu pracy.
- Sekcja „Wymaga przydziału” jest widoczna dla całego tygodnia, grupuje jazdy według dnia i jawnie wskazuje brakujący zasób.
- Istniejące filtry daty/typu/statusu/instruktora/pojazdu/lokalizacji i wyszukiwanie zachowują semantykę. Przełączenie widoku nie może wyzerować filtrów.
- Kliknięcie jazdy otwiera istniejący drawer/edytor. Edycja zasobu jest jawna, wersjonowana If-Match i nadal wymaga potwierdzenia zapisu. Brak automatycznego przydziału i brak zapisu przez samo otwarcie widoku.
- Widok ma responsywny układ: na desktopie równoległe perspektywy instruktorów/pojazdów; na telefonie przełącznik perspektywy zgodny z istniejącą dyspozytornią mobilną. Poziomy scroll jest ograniczony do panelu siatki, nie całej strony.
- Puste dni, zasoby bez jazd, brakujące dane oraz błąd ładowania mają odrębne, dostępne semantycznie stany.

## Źródło i wydajność

- Wyłącznie już autoryzowana projekcja `GET /api/v1/calendar/events` dla zakresu tygodnia.
- Bez dodatkowych żądań per zasób/dzień; indeksy i agregaty powstają z jednej pobranej projekcji.
- Bez nowych endpointów, tabel, migracji, uprawnień, grantów, ról ani zmian tenant scope.
- Granice tygodnia i etykiety są liczone w strefie OSK; testy obejmują zmianę DST i różną strefę urządzenia.

## Granice

Brak automatycznego planowania, rekomendacji AI, automatycznego przydziału, rezerwacji, publikacji slotów, anulowania lub zbiorczego zapisu. Brak payroll, SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, automatycznej aktywacji OSK i zmian PKK/PWPW. CRM pozostaje **NIE WYDAWAĆ**; A17 pozostaje **OPEN**; A21 pozostaje **BLOCKED_EXTERNAL_EVIDENCE**.

## Testy akceptacyjne

- Unit: siedmiodniowe grupowanie w strefie OSK, granice DST, podsumowania bez podwójnego liczenia jazdy i stabilne sortowanie.
- Chromium: przełączenie między istniejącą dyspozytornią dnia a tygodniowym warsztatem zachowuje datę/filtry i nie powoduje zapisów.
- Chromium: jazda przypisana do instruktora i pojazdu pojawia się w obu perspektywach tego samego dnia; jazda bez pojazdu pojawia się w kolejce braków, nie w fikcyjnym pasie zasobu.
- Chromium: edycja z widoku tygodniowego używa istniejącego edytora, nie zapisuje przed potwierdzeniem i respektuje If-Match.
- Chromium: 390 px nie powoduje poziomego overflow całej strony; perspektywy można przełączać klawiaturą i dotykiem.
- PostgreSQL/runtime i istniejące testy kalendarza pozostają aktywne.
- Pełne Implementation CI oraz API Contract Gate muszą przejść na identycznym finalnym SHA przed merge.
