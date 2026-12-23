# 563. Kalendarz — zbiorcze przydzielanie zasobów z dziennej dyspozytorni

## Luka potwierdzona na bazie main `cf1178b86f7510be8fc4a901454f2aff443bd01d`

Dzienna dyspozytornia pokazywała jazdy bez instruktora lub pojazdu i pozwalała otworzyć pojedynczy edytor. Zbiorcze przydzielanie z per-jazdowym podglądem konfliktów było dostępne w osobnym widoku „Do przydzielenia” oraz z tygodniowej dyspozytorni, ale nie bezpośrednio w operacyjnym kontekście wybranego dnia. Operator musiał opuszczać dzień lub przechodzić do tygodnia, aby rozwiązać grupę brakujących zasobów.

## Kompletny przepływ

- Operator jawnie otwiera „Zbiorczo przydziel zasoby” w sekcji „Wymaga przydziału” dziennej dyspozytorni.
- Istniejący `UnassignedLessonsQueue` otrzymuje wyłącznie jazdy bieżącego dnia OSK; nie obejmuje innych dni z załadowanego tygodnia/miesiąca.
- Operator wybiera 2–20 zaplanowanych jazd, niezależnie dobiera instruktora i pojazd dla każdej pozycji i widzi podgląd dostępności.
- Konflikt roszczenia zasobu, nieobecność instruktora, blokada dokumentów, błąd lub nieaktualny podgląd blokuje cały pakiet.
- Dopiero jawne potwierdzenie uruchamia istniejące atomowe `bulk-assign`; backend ponownie sprawdza wersje, roszczenia i konflikty.
- Zmiana dnia lub widoku zamyka workbench; otwarcie, wybór i podgląd nie zapisują przydziałów.

## Integralność i granice

Ponownie wykorzystujemy istniejący endpoint preflight i istniejące polecenie bulk-assign. Bez nowych endpointów, migracji, uprawnień, grantów, ról, trwałej persystencji ani automatycznego przydziału. Zachowane są tenant/resource scope, wersjonowanie, Idempotency-Key, transakcyjna atomowość, walidacja dokumentów i audyt. Bez SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, aktywacji funkcji dla OSK i zmian PKK/PWPW.

CRM pozostaje **NIE WYDAWAĆ**; A17 **OPEN**; A21 **BLOCKED_EXTERNAL_EVIDENCE**; default-deny bez zmian.

## Testy akceptacyjne

- Chromium: dwie jazdy bez pojazdu w wybranym dniu; operator dobiera pojazd, obie pozycje przechodzą preflight, jawnie potwierdza i zapisuje dokładnie dwa przydziały jednym idempotentnym żądaniem atomowym.
- Trzecia nieprzydzielona jazda z kolejnego dnia nie jest widoczna w workbench i pozostaje bez zmian.
- Test weryfikuje przyrost wersji tylko dwóch wybranych jazd i brak wywołań providerów zewnętrznych.
- Istniejące testy konfliktów, blokad dokumentów, tenant scope, atomowości, idempotencji, daily/weekly dispatch i bulk assignment pozostają aktywne.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed squash-merge.
