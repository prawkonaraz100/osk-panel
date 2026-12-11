# BROWSER-E2E-019A — paper training card issue, download and print

Status: candidate on `test/formal-documents-paper-golden-path`.

## Scope

One isolated Chromium scenario exercises the existing operator UI and real API/runtime for the first paper-mode `training_record_card` revision:

1. Register a synthetic owner and organization.
2. Create a synthetic location, instructor, vehicle, student and course using the existing real forms.
3. Open the student profile and confirm the formal-document panel is loaded for the course.
4. Refresh the server preview/list and approve the exact preview through the visible UI.
5. Assert HTTP 201 and verify the resulting immutable R1 is bound to the exact course and PAPER mode.
6. Trigger the real browser PDF download; verify the PDF signature, content type and ETag/content hash metadata.
7. Confirm print in the UI and assert the append-only `printed` delivery event.
8. Reload the profile and verify the print event remains visible in the revision history.

The scenario uses synthetic tenant data and the repository's isolated Browser E2E environment. It does not seed formal document, ledger, event or asset rows and does not mock API requests.

## Boundaries

This is the first paper-card golden path slice. It does not yet cover source-ledger drift and R2 regeneration, byte-for-byte historical R1 retrieval after R2, signed-scan upload, theory journal, electronic presentation or physical printer hardware. Those remain explicit follow-up scenarios, not implied PASS.

No production/demo changes, schema migrations, new permissions, feature activation, PKK/PWPW calls, or changes to CI gates. Existing Browser E2E scenarios remain unchanged.

## Acceptance

- Exact-head Backend Quality, PostgreSQL Runtime, Chromium E2E, Frontend Quality, Secret Scan and Contracts/Traceability all PASS.
- Browser scenario passes using actual UI, API and PDF download.
- Print history remains append-only and durable after reload.
