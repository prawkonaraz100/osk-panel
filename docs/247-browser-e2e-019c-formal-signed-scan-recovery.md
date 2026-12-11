# BROWSER-E2E-019C — signed scan handoff, revision binding and retry recovery

Status: candidate on `test/formal-documents-signed-scan-recovery`.

## Purpose

Prove the complete paper signed-scan flow through the existing student formal-documents UI and upload transport. The signed scan is a historical attachment to one exact immutable formal-document revision; it never replaces or mutates the canonical generated PDF.

## End-to-end acceptance

Using a synthetic OSK, owner, student and course in the isolated Chromium runtime:

1. Generate and download paper training-card R1 through the existing UI. Retain the canonical PDF bytes and content hash.
2. Confirm print and verify the revision-scoped `printed` event.
3. Select a PDF signed scan through the visible file input. Use a real generated PDF fixture, not a mocked successful upload.
4. Verify the browser computes SHA-256 and the presign request binds all required facts:
   - purpose `formal_training_signed_scan`;
   - MIME `application/pdf`, filename and exact byte size;
   - parent type `formal_training_document`;
   - parent id equal to the exact R1 document id.
5. Verify the browser PUTs the file to the exact presigned URL and calls upload completion with the same SHA-256. Assert the resulting asset is `ready`, has the expected purpose/MIME/size and uses the upload id returned by presign.
6. Inject a single transient failure only into the final `signed_scan_attached` command, after the asset is safely completed. Prove no attachment event is recorded on that failed attempt and the UI offers the retry-only action with explicit instruction not to upload again.
7. Retry the attachment. Assert the retry sends the same ready asset id and exact R1 document id; it must not repeat presign, object PUT or upload completion.
8. Verify the append-only history for R1 contains both `printed` and `signed_scan_attached`, with the exact asset id. No other revision is targeted.
9. Fetch the canonical R1 PDF again and compare bytes exactly with the original download and the original content hash.
10. Continue the existing source-drift flow: record/complete a practical lesson, detect stale R1, approve R2, and prove historical R1 and its delivery history remain immutable and independently accessible after reload.

## Invariants

- The signed scan is stored as a private ready asset and attached only through the existing delivery-event command.
- Parent binding is the exact formal-document revision id, not merely the course or student.
- Retry after a completed upload performs attachment only; it never creates another upload reservation or re-uploads the object.
- A failed attachment creates no false delivery-history event.
- The canonical PDF asset, document id, revision, content hash and bytes remain unchanged after scan attachment and after R2 is generated.
- R1 events remain attached to R1; R2 receives its own generated/approved history.
- No client-provided evidence or PDF replacement is accepted.

## Boundaries

Test-only change over existing accepted runtime. No production/demo changes, schema migrations, new API operations, new permissions, feature activation, PKK/PWPW calls, CI gate changes, or weakening/removal of assertions. All fixtures use synthetic tenant data and the isolated CI object-storage runtime.

## Required CI

Backend Quality, PostgreSQL Runtime, Chromium E2E, Frontend Quality, Secret Scan and Contracts/Traceability must all PASS on the exact PR head before merge.
