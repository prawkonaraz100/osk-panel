# 620. Zadania biura i follow-up „Na dziś”

Status: IMPLEMENTATION_IN_PROGRESS — CI VALIDATION PENDING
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

## Implementacja w PR #599

- Rozszerzono kontrolowany schemat `sales_lead_tasks` o opcjonalne `student_id`, priorytet 1–3, stan `snoozed` i nullable assignee; dodano `sales_lead_task_history` z triggerem blokującym UPDATE/DELETE.
- Zadania mogą być powiązane z leadem, kursantem lub oboma rekordami tylko wtedy, gdy lead ma `converted_student_id` wskazujący dokładnie tego kursanta. Klucze obce pozostają tenant-scoped.
- Dodano `GET/POST /api/v1/sales/office-tasks`, `POST /{taskId}/actions` i `GET /{taskId}/history`. Mutacje używają `expected_version`; snooze przesuwa termin wyłącznie w przyszłość, a complete/cancel pozostają odrębnymi zdarzeniami.
- Centralny panel CRM pokazuje zadania leadów i kursantów w zakresach overdue/today/upcoming/all oraz team/mine/unassigned, z priorytetem, terminem i wykonawcą. Zadania kursantów są filtrowane zgodnie z `students.view`; brak tego uprawnienia nie ukrywa zadań leadów.
- Istniejący formularz zadania leada obsługuje priorytet; historia nowych i istniejących mutacji lead-task jest zapisywana w append-only historii.
- Nie dodano żadnych grantów, kanałów komunikacji, automatycznych wysyłek ani integracji płatnych dostawców.

## Walidacja

- Feature: `test_office_tasks_support_priority_snooze_complete_and_append_only_history_with_version_checks`.
- Chromium: `office daily task workspace supports priority, snooze, history and completion in Chromium`.
- CI dla końcowego SHA: oczekuje na uruchomienie po zakończeniu zmian; PR pozostaje Draft do pełnego SUCCESS obu bramek.
