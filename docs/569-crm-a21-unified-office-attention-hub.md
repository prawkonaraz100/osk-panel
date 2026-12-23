# A21 — wspólna kolejka spraw wymagających uwagi w panelu biura

## Luka operacyjna

Panel główny miał trzy osobne obszary pracy: kolejkę sprzedaży CRM, agregaty kursów wymagających uwagi oraz świeżość dokumentów formalnych. Operator musiał sam składać te informacje w jedną kolejność pracy. Pozycja A21 w rejestrze odbioru CRM wskazuje właśnie brak wspólnego pulpitu spraw szkoleniowych, egzaminacyjnych i dokumentacyjnych obok kolejki CRM.

## Zakres zamknięty w tym PR

- Jedna nadrzędna sekcja „Kolejka spraw wymagających uwagi” grupuje istniejącą kolejkę CRM, agregaty postępu/sesji/egzaminów i agregaty świeżości dokumentów.
- Każdy obszar pozostaje osobną projekcją źródłową i zachowuje dotychczasowe odświeżanie, stany ładowania/błędu/niedostępności oraz odnośniki do istniejących modułów.
- Widoczność sekcji nadrzędnej zależy od tego, czy bieżący operator ma dostęp do co najmniej jednego obszaru. Nie ujawnia to obecności ani liczby rekordów z obszarów, do których operator nie ma uprawnień.
- Wspólny układ ma dwie kolumny na szerokim ekranie i jedną na wąskim. Sekcje zachowują własne nagłówki i etykiety.
- Etykieta wyjaśnia, że kategorie kursów mogą się nakładać. Nie sumujemy liczników z różnych domen ani metryk wewnątrz domeny, ponieważ populacje nie są rozłączne.

## Autoryzacja i integralność

- CRM: istniejące `sales_leads.view` i `sales_lead_tasks.view`.
- Kursy/sesje/egzaminy: istniejące `students.view`, `courses.view`, `exams.view`, `training_sessions.view` oraz przecięcie bieżących zakresów widoczności.
- Dokumenty: istniejące `formal_documents.view` i bieżący zakres widoczności kursantów.
- Każda projekcja jest nadal autoryzowana niezależnie przez własny backend. Brak jednego grantu nie rozszerza zakresu innej domeny.
- Błąd lub brak uprawnień w jednym obszarze nie blokuje pozostałych.
- Brak nowych endpointów, tabel, migracji, uprawnień, ról, grantów, auto-grantów i trwałej persystencji.
- Widok jest wyłącznie odczytowy: nie kończy zadań, nie zmienia etapów, nie zapisuje obecności, nie generuje, nie zatwierdza ani nie dostarcza dokumentów.

## Weryfikacja

- `DashboardUiContractTest` potwierdza, że trzy niezależne domeny są zawarte w jednym wspólnym hubie, hub nie zastępuje widoku podsumowania głównego, a komunikat wyklucza sumowanie nakładających się liczników.
- Istniejące `DashboardCoreTest` zachowują dowody default-deny, przecięcia zakresów, odrębnych stanów unavailable i tenant scope projekcji kursów/dokumentów.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed squash-merge.

## Granice wydania

CRM pozostaje **NIE WYDAWAĆ**. A17 pozostaje **OPEN**. A21 pozostaje **BLOCKED_EXTERNAL_EVIDENCE** — ten PR domyka wyłącznie repozytoryjny przepływ wspólnej kolejki, nie zastępuje niezależnej próby operatora/obserwatora ani restore drill. Bez produkcji/demo, aktywacji CRM/OSK, auto-grantów, SMS/e-mail/push, płatnych dostawców/płatności i zmian PKK/PWPW.