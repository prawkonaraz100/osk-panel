# CRM — program akceptacji przed wydaniem

**Status: NIE WYDAWAĆ.** Ten dokument jest rejestrem dowodów i blokad, a nie zgodą na wdrożenie. Scalenie kodu, gotowość operacyjna, zgoda właściciela i wybór OSK pozostają odrębnymi decyzjami.

## Zakres CRM

CRM OSK jest procesem obejmującym co najmniej:

1. zapytanie sprzedażowe i jawne przejście lead → kursant;
2. profil kursanta, przypisanie kursu i historię zmian;
3. postępy, wymagania teorii i praktyki oraz etapy realizacji kursu;
4. planowanie i rozliczanie szkolenia, obecności i godzin;
5. egzaminy wewnętrzne T/P, próby, wyniki i dowody;
6. dokumenty formalne, wersjonowanie, skany i historię doręczeń;
7. należności, wpłaty, korekty i raportowanie finansowe;
8. uprawnienia, izolację organizacji, audyt i kontrolę sesji;
9. syntetyczne demo, runbook, odtwarzanie i procedury incydentowe.

## Mapa istniejących dowodów — punkt startowy

| Obszar | Główne dowody repozytorium | Co nadal wymaga odbioru |
|---|---|---|
| Leady, konwersja, zadania, historia | `SalesCrmLeadsApiCoreTest.php`, `sales-crm.spec.js`, PR #354, #356 i #357 (`7f1c2868`) | A13 ma jawny handoff do generatora grafiku; A15/A16 scalone w #356. Odbiory operacyjne, A02 i pozostałe decyzje właścicielskie nadal otwarte |
| Kursanci i kursy | `StudentsCoursesCoreTest.php`, `organization-student-course.spec.js` | Próba całego procesu przez operatora i sprawdzenie uprawnień w docelowych rolach |
| Postępy | `StudentProgressCoreTest.php`, `StudentProgressAuthorityContractTest.php` | Odbiór projekcji dla rzeczywistej konfiguracji konta i kategorii |
| Szkolenie | `TrainingSessionCoreTest.php`, scenariusze kursanta i kalendarza | Spójny odbiór plan → obecność → zakończenie → kredyt godzin |
| Egzaminy wewnętrzne | `InternalExamCoreTest.php`, `commerce-lifecycle.spec.js` | Pełna próba biura i kursanta dla T/P, niezdania, poprawki i trwałej historii |
| Dokumenty | `FormalTrainingDocumentRuntimeTest.php`, `formal-documents.spec.js` | Odbiór procesu przez inną osobę, w tym skan, odzyskanie i rewizje |
| Finanse kursanta | `StudentFinanceCoreTest.php`, `organization-student-course.spec.js` | Odbiór uprawnień, korekt, anulowania i raportów na granicach dat |
| Wydatki i raporty OSK | `OrganizationExpenseSchemaTest.php`, `OrganizationFinancialReportTest.php`, `organization-expenses.spec.js` | Odbiór uzgodnienia źródeł i ról finansowych |
| Uprawnienia i izolacja | `tenant-permissions.spec.js`, testy tenant-scoped w modułach | A02/A03: ręczne nadanie i odebranie uprawnień CRM w rzeczywistej ścieżce administracyjnej |
| Demo i operacje | `DevelopmentSampleDataCoreTest.php`, `GoLiveEvidenceCoreTest.php`, `RestoreDrillHarnessContractTest.php` | Osobna zgoda na syntetyczne demo oraz próba runbooka przez niezależnego operatora |

Wpis testu w tabeli jest punktem odniesienia, nie deklaracją, że cały obszar został odebrany. Zielone CI nie zastępuje testu operacyjnego, przeglądu prywatności ani potwierdzenia konfiguracji konkretnej szkoły.

## Pakiet A17 — czas lokalny OSK (PR #358 scalony)

- Kalendarz pobiera IANA timezone z autoryzowanego `/api/v1/calendar/context` i liczy granice okresów w czasie organizacji.
- Daty i godziny wpisów są konwertowane z czasu cywilnego OSK do UTC; luka i powtórzenie DST są odrzucane.
- Chromium w strefie `Pacific/Auckland` weryfikuje zakres miesiąca i tworzenie jazdy przy dacie urządzenia różnej od daty szkoły.
- PR #358 został scalony do main (c78477077062fda6105db328394267d355fe17b0). Pełne zamknięcie A17 nadal wymaga audytu wszystkich modułów używających dat/czasów, eksportu ICS i zadań CRM; sam merge nie zamyka tej pozycji.

## Pakiet A18 — odporność stanów i izolacja rekordów (PR #359 scalony)

- PR #359 został scalony do main (c778d63c7eb3d2b1716c33364713725aaad88b09).
- Implementation CI `49328119451` i API Contract Gate `49328119929` zakończyły się SUCCESS na SHA `6a8a0044835985d8c70ea1c9f8504756b5df0bae`; Chromium: 90/90.
- Testy obejmują opóźnioną projekcję zgód po zmianie leada, izolację szkicu zadania i decyzji o duplikacie, rozróżnienie 401/403 oraz retry wyłącznie odczytu po potwierdzonym zapisie.
- A18 jest wdrożeniem kodu i regresji, nie zgodą na wydanie. Dalszy audyt wszystkich widoków i odbiór operacyjny pozostają wymagane.

## Pakiet A19–A21 — PR #360 scalony

- PR #360 scalony do main: merge commit `0dcedaef999dced4c83082e23bbd67081163ac9e`; Implementation CI `49339754451` i API Contract Gate `49339754513` SUCCESS na finalnym SHA `797af8397bd87f813d93efbc7b99c09fd076a69b`.
- **A19 — dostępność i układ:** automatyczne testy klawiatury sprawdzają widoczny fokus, landmarki, odzyskiwanie po błędzie, długie nazwiska i reflow 320/640/768/1280 CSS px. Ręczny przegląd czytnika ekranu, pełnego kontrastu i wszystkich ścieżek nadal wymagany.
- **A20 — spójność:** kanoniczna ścieżka leadów `/sprzedaz`; test wejścia bezpośredniego i reload. `note` odroczone do decyzji B3. Test PostgreSQL obejmuje raport po archiwizacji i granicę terminu w Europe/Warsaw na DST.
- **A21 — gotowość operacyjna:** runbook zawiera kartę dowodową operatora i obserwatora, procedurę izolacji, odtworzenia i odwrotu. `BLOCKED_EXTERNAL_EVIDENCE`: niezależna próba człowieka i restore drill nie zostały wykonane.

## Pakiet A22 — transakcyjna integralność cyklu leada (PR #361 scalony)

- PR #361 scalony do main (`b7e08961fbe218eac9065b4b5380e117ea04e24b`). Testy PostgreSQL wymuszają oddzielną awarię `audit_logs` i `outbox_messages` podczas przejścia etapu, utworzenia zadania oraz archiwizacji.
- Dowód: rollback obejmuje lead, wersję, status archiwizacji, zadania, lifecycle events, audit logs, domain events i outbox. Nie pozostawia częściowego zapisu.
- Brak nowych endpointów, uprawnień, grantów, tabel, wiadomości, dostawców ani skutków zewnętrznych. A12: PR #362 dodaje test konwersji i rollback nowego kursanta/klucza idempotencji przy awarii audytu/outbox. PR #363 w realizacji dodaje redakcję kontaktów w audit/outbox, widoczność utworzenia i edycji oraz stronicowanie starszej historii.

\n## Decyzje bezkosztowe B1–B9 — domyślna polityka nadzorcy (14.12.2026)\n\n- B1: aktywacja CRM wyłącznie jawna per OSK przez właściciela/admina; imienne granty, audyt i default-deny, bez auto-grantów.\n- B2: retencja bez domyślnego okresu; jawna archiwizacja/anonimizacja z holdami, bez automatycznego kasowania.\n- B3: notatki swobodne wyłączone do czasu ustalenia widoczności i retencji.\n- B4: dopasowanie tylko po zgodnym kontakcie w tej samej OSK; bez automatycznego scalania i bez tworzenia kursu.\n- B5: tylko syntetyczne fixture CI; bez demo i wdrożeń.\n- B6/B7: formularz publiczny i import wyłączone.\n- B8: wyłącznie ręczne, wewnętrzne zadania; bez automatycznych przypomnień.\n- B9: e-mail, SMS i push wyłączone; bez płatnych dostawców. Koszt wymaga osobnej decyzji.\n\nUstawienia te nie aktywują CRM ani nie zmieniają dostępu żadnej szkoły. Brak kosztowej decyzji do podjęcia w tym pakiecie.\n\n## Blokady, których ten pakiet nie rozstrzyga

| Blokada | Stan |
|---|---|
| A15 archiwizacja i retencja leadów | Zaimplementowane i scalone w PR #356 (`a7346f15`): polityka per OSK bez okresu domyślnego, jawny podgląd, holdy, brak otwartych zadań i anonimizacja bez kasowania dowodów. Odbiór operacyjny pozostaje otwarty. |
| A16 zgody marketingowe | Zaimplementowane i scalone w PR #356 (`a7346f15`): jawne zgody per cel/kanał/wersję, append-only wycofanie i default-deny. Brak wysyłki wiadomości. Odbiór operacyjny pozostaje otwarty. |
| B1 nadawanie i cofanie uprawnień CRM | Wymaga jawnej decyzji; default deny pozostaje. |
| B2 retencja, anonimizacja, zgody i wstrzymanie usuwania | Decyzja nadzorcy 14.12.2026: realizować A15/A16 z konfigurowalną retencją per OSK bez wartości domyślnej, audytowaną anonimizacją, ochroną dokumentów formalnych i default-deny marketing. Wdrożenie i walidacja w PR #356. |
| B3 notatki | Wymaga decyzji o zakresie, widoczności i retencji. |
| B4 konwersja i dopasowania bez zgodnego kontaktu | Nie scalać automatycznie. |
| B5 demo | Brak zgody na zasilenie demo; testy wyłącznie na danych syntetycznych. |

## Twarde granice

- Brak produkcji i wdrożeń demo w ramach PR.
- Brak SMS, e-mail, push, kampanii, dostawców i kosztów zewnętrznych.
- Brak automatycznej aktywacji CRM dla OSK lub automatycznego grantowania uprawnień.
- Nowe uprawnienia pozostają default-deny.
- PKK/PWPW pozostaje zamrożone.
- Brak AI, automatycznego scoringu, nagrań i automatycznego łączenia kursantów.
- Testy i fixture używają wyłącznie syntetycznych danych.

## Warunki wydania — wszystkie wymagane

1. Zamknięte wszystkie kryteria A01–A21 albo formalnie zatwierdzone i udokumentowane wyłączenia.
2. Rozstrzygnięte decyzje B1–B9 przez uprawnione osoby.
3. Pełne Implementation CI oraz API Contract Gate na dokładnym finalnym SHA.
4. Przegląd bezpieczeństwa, prywatności, tenant isolation i uprawnień.
5. Udokumentowana próba operatora, odtworzenie i procedura odwrotu.
6. Osobna zgoda właściciela na wydanie i jawny wybór OSK.
7. Osobna zgoda na demo, jeśli kiedykolwiek ma zostać uruchomione.

**Żaden pojedynczy merge, zielony workflow ani wpis IMPLEMENTED nie zmienia statusu NIE WYDAWAĆ.**
