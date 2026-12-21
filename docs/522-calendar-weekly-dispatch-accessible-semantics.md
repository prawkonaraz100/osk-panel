# 522. Kalendarz — semantyka czytników ekranu tygodniowej dyspozytorni

## Luka w aktualnym main

Dzienna dyspozytornia miała nazwane grupy zasobów i kontekstowe akcje jazd, ale tygodniowa dyspozytornia nie udostępniała równoważnej struktury. Podsumowanie tygodnia nie było atomowym komunikatem, perspektywy instruktorów i pojazdów nie wskazywały kontrolowanych grup, zasoby i dni nie miały nazwanych grup z licznikami, a akcje „Edytuj / przypisz” były powtarzalne bez kontekstu jazdy.

Operator korzystający z czytnika ekranu nie otrzymywał więc tej samej informacji o obciążeniu i brakach przydziałów, którą widział użytkownik wzrokowy.

## Zmiana

- Podsumowanie tygodnia jest nazwanym, atomowym regionem polite.
- Przyciski mobilnej zmiany perspektywy wskazują odpowiednio grupę instruktorów i pojazdów przez `aria-controls`.
- Każda perspektywa jest nazwaną grupą z liczbą zasobów.
- Każdy zasób jest grupą o nazwie zawierającej identyfikację instruktora/pojazdu, liczbę jazd i sumę minut.
- Każdy dzień lokalny OSK jest grupą z etykietą dnia i liczbą jazd kompletnie przydzielonych, bez instruktora i bez pojazdu.
- Każda jazda w kolejce braków jest nazwaną grupą z kontekstem wydarzenia i jawnym opisem brakujących zasobów.
- Akcje edycji/przypisania otrzymują nazwę zawierającą istniejącą nazwę dostępną wydarzenia.

## Integralność

- Wyłącznie istniejąca projekcja `GET /api/v1/calendar/events`.
- Bez nowych endpointów, tabel, migracji, uprawnień, grantów, ról, zapisów, rezerwacji i zmian tenant scope.
- Nie zmieniono semantyki konfliktów, If-Match, audytu, harmonogramu ani operacji quick-create.
- Brak automatycznej aktywacji CRM, produkcji/demo, PKK/PWPW, SMS/e-mail/push, płatności i płatnych dostawców.
- A17 pozostaje OPEN; A21 pozostaje BLOCKED_EXTERNAL_EVIDENCE; CRM pozostaje NIE WYDAWAĆ.

## Testy akceptacyjne

- Chromium: tygodniowy summary jest polite i atomic.
- Chromium: przełączniki perspektywy wskazują właściwe grupy.
- Chromium: grupy instruktorów i pojazdów podają tożsamość zasobu, liczbę jazd i obciążenie.
- Chromium: grupy dni podają wszystkie liczniki przydziałów.
- Chromium: akcja edycji jazdy z kolejki braków ma nazwę zależną od konkretnego wydarzenia.
- Istniejące testy quick-create, edycji If-Match, tenant isolation, default-deny i braku zapisów po samym podglądzie pozostają aktywne.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed merge.

## Granice dowodowe

Automatyczne asercje ARIA nie zastępują niezależnego testu rzeczywistego czytnika ekranu, kontrastu ani operatora. A40 pozostaje otwarte do czasu uzyskania zewnętrznych dowodów manualnych.
