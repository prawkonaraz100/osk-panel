# BROWSER-E2E-019B — paper training card source drift and immutable regeneration

Status: candidate on `test/formal-documents-r2-immutable-history`.

## Purpose

Extend the accepted first-paper-revision path from BROWSER-E2E-019A with the next explicitly deferred scenario: change canonical training evidence after R1, regenerate R2, and prove that R1 remains byte-for-byte immutable and its delivery history remains attached to R1.

## One end-to-end scenario

Using a synthetic owner, OSK, student and course in the isolated Chromium runtime:

1. Generate and download the first paper `training_record_card` revision (R1); retain its exact PDF bytes, content hash and evidence hash.
2. Confirm print through the real UI and verify the append-only `printed` event on R1.
3. Create a practical driving lesson through the calendar UI, record present attendance, and complete the lesson through the existing versioned commands.
4. Refresh the formal-document workspace and prove the current evidence hash changed and freshness became `regeneration_required`.
5. Prove stale delivery is disabled while the prior R1 remains available.
6. Approve a new revision through the visible UI using the server preview; assert HTTP 201, revision number 2, a distinct document identity, content hash and evidence hash.
7. Download historical R1 from the previous-revisions UI and compare its bytes exactly with the previously downloaded R1.
8. Prove R1 delivery history is unchanged, R2 has its own generated/approved history, and both revisions/history remain available after reload.

## Invariants

- Source correction occurs through the existing training-session attendance/completion domain flow.
- Approval uses the exact server-generated preview and existing version/requirements/hash contract.
- Prior formal-document rows, PDF assets, content hashes and delivery events are never updated or deleted.
- Reprint/delivery facts remain scoped to the exact immutable revision.
- Freshness reads remain side-effect free.
- Tenant and permission behavior remain those of the already accepted formal-document runtime.

## Boundaries

This is a test/traceability stage over existing runtime capabilities. No production/demo changes, schema migrations, new permissions, feature activation, PKK/PWPW calls, new API operations or CI-gate changes. Existing E2E scenarios are retained; this adds deeper coverage to the formal-document paper golden path.

## Acceptance

- Backend Quality, PostgreSQL Runtime, Chromium E2E, Frontend Quality, Secret Scan and Contracts/Traceability all PASS on the exact PR head.
- The full browser scenario verifies source drift, R2 creation, historical R1 byte equality, revision-scoped history and persistence after reload.
