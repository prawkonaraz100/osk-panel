# Organization expenses UI — Stage 5

Date: 2026-12-10

Status: implementation candidate, pending PR validation.

## Product decision

This screen is an OSK administration workspace, not a bookkeeping or invoicing product. It exposes the existing organization-scoped expense ledger from PR #210. The backend remains authoritative for tenant membership, permissions, PLN validation, idempotency, audit and write-once cancellation.

## Implemented candidate scope

- /wydatki workspace, linked from the dashboard finance summary and its own sidebar entry.
- Active expense list with date/category server filters and local description/category search within the current result.
- Visible total and active record count for the currently filtered result.
- Create drawer with category, description, amount and incurred date.
- Amount conversion to integer grosze in the browser; no float or client-supplied currency.
- Reasoned cancellation through the existing idempotent API. The cancelled row disappears from the active list; backend audit/history remains authoritative.
- Explicit access-denied messaging. UI visibility is not an authorization boundary.

## Category vocabulary

Paliwo, Serwis pojazdów, Wynagrodzenia, Leasing, Ubezpieczenia, Czynsz i media, Marketing, Pozostałe.

## Deliberate boundaries

This increment does not implement editing or hard deletion, attachments/receipts, supplier/invoice/VAT data, exports, a cancelled-record history view, formal accounting statements or profit-and-loss calculations. Student receivables/payments and platform purchase history remain separate financial contexts. Reports comparing income and expenses are a later increment and must define their accounting semantics before presentation as profit/loss.

## Validation

- Browser golden path creates a synthetic expense, verifies integer minor-unit request and PLN response, filters by category, then cancels with a reason.
- Existing PostgreSQL integration tests from OrganizationExpenseSchemaTest continue to enforce tenant isolation, separate view/manage permissions, audit and immutable cancellation.
- No migration, production deployment, demo update or PKK/PWPW call is part of this UI increment.


## A22.4 — bezpośrednie przypisanie do kursu

- Formularz pobiera aktywne kursy z endpointu `GET /organization-expenses/course-options`; operator wybiera kurs z listy albo jawnie pozostawia koszt wspólny bez przypisania.
- `course_enrollment_id` jest nullable. Brak wartości oznacza koszt wspólny; system nie alokuje go do kursów.
- Lista kursów i przypisanie są ograniczone do aktywnej organizacji oraz wymagają osobnych uprawnień `organization_expenses.view` i `courses.view`.
- Przypisanie jest zapisywane jako niezmienny atrybut wydatku i objęte zdarzeniem audytowym utworzenia. Korekta wpisu odbywa się przez audytowane anulowanie, nie przez cichą edycję.

- Test browserowy potwierdza, że koszt wspólny jest domyślną, jawną opcją formularza; brak wybranego kursu zapisuje `course_enrollment_id = null`.
- Raport kursowy pokazuje tylko wydatki bezpośrednio przypisane do wskazanego kursu. Koszty wspólne są prezentowane obok jako odrębna suma OSK i nie są doliczane do kursu.
