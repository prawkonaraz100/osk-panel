# 620. Zadania biura i follow-up „Na dziś”

Status: IMPLEMENTATION_IN_PROGRESS
Base: `63d0bb8e49acf4f7733038ca612dd810b5451144`

## Audyt istniejących zdolności

### Istnieje i należy rozszerzyć, nie dublować
- `sales_lead_tasks` — zadania przypisane do leada, z tytułem, terminem, przypisanym członkiem organizacji, statusem open/completed/cancelled i wersjonowaniem.
- API `GET/POST /api/v1/sales/leads/{leadId}/tasks` — lista i tworzenie/zmiana statusu zadania.
- Kolejki `contact_queue=today|overdue|upcoming|unplanned|day`, scope team/mine/unassigned, filtrowanie w strefie IANA organizacji.
- `GET /api/v1/sales/report` i pulpit sprzedaży — agregaty dzisiejszych/przeterminowanych/nadchodzących zadań i leadów.
- Uprawnienia `sales_lead_tasks.view` i `sales_lead_tasks.manage`, jawnie sprawdzane po stronie API.

### Braki zakresu tego PR
- Zadanie nie ma priorytetu.
- Brak odłożenia/snooze jako odrębnej, odwracalnej operacji ze śladem historii; cancel nie jest równoważny odłożeniu.
- Brak kompletnej osi zdarzeń/lifecycle zadania dostępnej dla operatora.
- Model i endpointy są lead-centric; brak bezpiecznego powiązania zadania bezpośrednio z kursantem/kursantką oraz widoku pracy po osobie.
- Brak jednej, dedykowanej roboczej listy „Na dziś” obejmującej zadania leadów i kursantów z bucketami overdue/today/upcoming oraz priorytetem.
- Brak pełnego przepływu Chromium E2E dla utworzenia/przypisania, snooze, complete, historii i odświeżenia centralnego pulpitu.

## Kontrakt docelowy
- Rozszerzyć istniejący model zadań zamiast tworzyć konkurencyjną tabelę.
- Zadanie ma tenant scope, tytuł, termin w UTC normalizowany ze strefy organizacji, priorytet, przypisanie do aktywnego membership, opcjonalne powiązanie z leadem i/lub studentem oraz optimistic version.
- Walidować, że lead/student i membership należą do tej samej organizacji; zachować możliwość powiązania z leadem po konwersji do kursanta bez tworzenia duplikatu.
- Lifecycle: open -> completed albo snoozed; snooze ustawia nowy termin i zachowuje poprzedni termin/aktora/czas/powód w historii. Reopen tylko jeśli jawnie dozwolony i audytowany. Cancel pozostaje oddzielnym stanem historycznym.
- Historia jest append-only i dostępna przez API/UI; zdarzenia zapisywane atomowo z mutacją.
- Lista biura: overdue, today, upcoming; scope mine/team/unassigned; stabilne sortowanie priority DESC, due_at ASC, id ASC; granice dnia według timezone organizacji.
- Każdy read i mutation wymaga właściwego uprawnienia; default-deny, brak auto-grantów i brak nowych grantów w migracji/seed.
- Wyłącznie in-app. Żadnego SMS/e-mail/push, harmonogramu wysyłek ani płatnego dostawcy.

## Traceability
- Evidence: `docs/96-reverse-engineering-preservation-contract.md`, `specs/reverse-engineering-manifest.yml`, `docs/74-main-dashboard.md`, `specs/screens/main-dashboard.yml`.
- Existing domain/API: `SalesLeadController`, `SalesLeadService`, `sales_lead_tasks`, `sales_lead_tasks.view/manage`.
- Existing UI: `SalesCrmWorkspace.vue`, `SalesContactQueue.vue`, owner/main dashboard projections.
- Acceptance tests: `SalesCrmLeadsApiCoreTest.php`, `sales-crm.spec.js`, new feature and Chromium scenarios in this PR.
- Deferred: automated delivery/reminders and any external communication are explicitly out of scope.
