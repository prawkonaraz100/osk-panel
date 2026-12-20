

## A41–A42 — syntetyczny pakiet i runbook operatora (PR następny)

- A41: PR #498 dodaje powtarzalny builder dwóch izolowanych OSK, role syntetyczne, kursy, saldo, próbę egzaminu i dokument; test PostgreSQL sprawdza izolację, rollback, brak wysyłek i ponowne utworzenie. Dowód znajduje się w `docs/498-crm-a41-synthetic-acceptance-dataset.md`.
- A42 — część repozytoryjna: `docs/499-crm-a42-operator-acceptance-runbook.md` opisuje pełną ścieżkę operatora od leada do finansów, negatywne próby RBAC/tenant, kalendarz i DST, incydenty, odtworzenie oraz rollback kodu i schematu. `docs/runbooks/crm-operations.md` wskazuje rozszerzony runbook i zachowuje kartę A21.
- A42 nie jest zamknięte operacyjnie: niezależny operator i obserwator muszą wykonać próbę, wypełnić kartę i dołączyć dowód odtworzenia. A21 pozostaje `BLOCKED_EXTERNAL_EVIDENCE`; CRM pozostaje **NIE WYDAWAĆ**.
