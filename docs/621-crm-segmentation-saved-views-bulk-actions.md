# CRM — segmentacja leadów i kursantów oraz zapisane widoki zespołowe

Status: kontrakt implementacyjny; PR #600. CRM pozostaje **NIE WYDAWAĆ**. A17 pozostaje **OPEN**, A21 pozostaje `BLOCKED_EXTERNAL_EVIDENCE`.

## Audyt bazowego main

- `SalesCrmSegmentsService` / `SalesCrmSegmentsPanel.vue` / A29 (#567) już dostarczają prywatne dynamiczne segmenty leadów, migawki do 50 leadów, podgląd kwalifikowalności i audytowane akcje atomowe. Nie tworzyć drugiego mechanizmu segmentów leadów.
- Obecne kryteria A29 obejmują status, opiekuna, źródło, zaległy follow-up, daty utworzenia, kategorię i kanał kontaktu. Nie obejmują jeszcze powiązanych kursantów, kursów/zapisów, sald finansowych ani projekcji postępu i terminów.
- `PrivateViews.vue` i `PrivateViewController` już zapisują do 32 prywatnych widoków w `organization_settings.preferences` z revision/optimistic concurrency i audytem. Widoki są przypisane do aktywnego członkostwa; brak współdzielenia zespołowego.
- Rejestr leadów ma już filtry i masowe przypisanie opiekuna, planowanie follow-up oraz przejścia statusu z częściowymi wynikami per rekord. A29 bulk actions są natomiast atomowe (całość albo nic). A32 bulk task completion również jest atomowe. Rozszerzenie nie może dublować istniejących ścieżek ani zmieniać ich semantyki bez jawnego kontraktu.
- Student list ma własne prywatne widoki oraz filtry etapów/kategorii. Student attention queue, StudentProgress, StudentFinance i kursy już dostarczają dane źródłowe. Należy używać istniejących tenant-scoped projekcji i permission scopes, nie budować kopii danych.

## Cel i zakres

Dostarczyć jeden spójny warsztat segmentacji biura dla leadów i kursantów, wykorzystujący istniejące rekordy i projekcje. Użytkownik może budować segmenty na podstawie:
- statusu/etapu leada lub stanu sprawy kursanta;
- kursu, zapisu i kategorii prawa jazdy;
- zaległości finansowej wyliczanej wyłącznie z istniejącego ledgeru;
- braku postępu / nieobecności / przerwanych wymagań z istniejącej projekcji postępu;
- terminów: follow-up, kolejna jazda, wymagany dokument lub egzamin — tylko jeśli istnieje autorytatywne źródło i jednoznaczna semantyka daty.

Kryteria są typowane, whitelistowane i walidowane po stronie serwera. Brak danych, brak scope lub brak uprawnienia nie może być interpretowany jako „brak zaległości” ani jako dopasowanie. Segmenty kursantów nie mogą ujawniać danych finansowych, egzaminacyjnych ani kursowych bez odpowiednich grantów i zakresów.

## Zapisane widoki

- Zachować obecne prywatne widoki `leads`, `students`, `queue` i `progress` bez regresji kompatybilności.
- Dodać widoki zespołowe odrębne od prywatnych. Własność jest przypisana do członkostwa OSK; widoczność zespołowa wymaga osobnego jawnego grantu. Zarządzanie widokami zespołu wymaga osobnego grantu. Brak grantów oznacza odmowę; nie dodawać grantów do ról, szablonów ani członkostw.
- Rewizja, walidacja filtrów i ponowna autoryzacja muszą być wykonywane po stronie serwera. Zapis/zmiana/archiwizacja widoku audytowane. Zmiana uprawnień unieważnia kontekst dostępu.

## Operacje masowe

Dopuszczone akcje in-app:
1. przypisanie opiekuna;
2. utworzenie zadania follow-up;
3. zmiana statusu/etapu tylko przez istniejącą dozwoloną komendę domenową.

Każda operacja wymaga jawnego zaznaczenia rekordów, podglądu dokładnego zakresu, liczby kwalifikowalnych i zablokowanych, jawnego potwierdzenia, kluczy idempotencji i audytu per rekord. Jawny tryb `all_segment` enumeruje cały aktualny wynik w deterministycznych partiach serwerowych po 50 i zwraca jeden zbiorczy podgląd/raport; liczniki agregatu mają typ bigint, bez cichego limitu 50/250. Błędy częściowe są raportowane per rekord; każdy rekord i jego audyt zapisują się w jednej niezależnej transakcji. Partia zatrzymuje się po najwyżej 50 rekordach, zapisuje trwały `next_offset` i status `paused`, a jawne wznowienie rewaliduje granty i pomija już zapisane wyniki. Przerwanie procesu między rekordami nie cofa wcześniejszych wyników; ponowienie z tym samym kluczem idempotencji kontynuuje brakujące rekordy. Endpoint `pause` ustawia `stop_requested_at`; aktywny rekord kończy się atomowo, a proces zatrzymuje się przed następnym. Endpoint `resume` jawnie kontynuuje checkpoint. UI musi rozróżniać sukces, konflikt, odmowę i nieznany wynik. Nie wykonuje się operacji na rekordach spoza jawnej selekcji ani na danych nieaktualnych.

Dla kursantów akcje muszą używać istniejących student/course services i scope authorizers; nie wolno wyprowadzać uprawnień z samego dostępu do segmentu. Akcje leadów zachowują obecne granty domenowe.

## Bezpieczeństwo i zakazy

- Każde zapytanie i każda komenda tenant-scoped; aktywne członkostwo i scope studentów/kursów/finansów/postępu weryfikowane ponownie na serwerze.
- Nowe uprawnienia zapisanych widoków zespołowych i segmentacji kursantów są default-deny i nie są automatycznie grantowane.
- Nie tworzyć automatyzacji kontaktu, harmonogramów, powiadomień ani integracji.
- Brak SMS/e-mail/push, paid providers, płatności online, auto-grantów, auto-aktywacji OSK, produkcji i demo.
- Brak masowego usuwania, archiwizacji, anonimizacji, konwersji lub operacji finansowych.

## Kontrakt, testy i odbiór

- OpenAPI i database/security authority aktualizowane przed implementacją.
- Feature/policy tests: default-deny, brak auto-grantów, tenant isolation, scope intersection, ukrywanie pól bez uprawnień, stale revision/version, idempotency, audyt i partial failure.
- Chromium E2E: rzeczywisty CRM panel, zapis prywatnego i zespołowego widoku, odmowa bez grantu, segment leadów i kursantów, filtry z danych źródłowych, dokładny podgląd/zakres, potwierdzenie, mieszany sukces/błąd i brak ponowienia.
- Pełne Implementation CI i API Contract Gate muszą być SUCCESS na identycznym finalnym SHA przed Ready/merge. Czerwień naprawiać u źródła; bez skipów, osłabiania asercji, timeout-only fixes ani rerun-maskowania.
- Traceability: `specs/traceability/implementation/SalesCrmSegmentationViews.yml`.


## Stan implementacji (2026-12-26)

- Lead segments remain backed by the existing tenant-scoped `sales_crm_segments` resource.
- Student office segment definitions are now persisted in the versioned `organization_settings.preferences.office_segments.student` document. Each definition is private to its creating membership, has an optimistic version, supports create/list/update/archive, and emits the existing organization-settings audit event.
- Student segment evaluation reuses `SalesOfficeSegmentService::list`, including the existing intersection of student/course/finance/progress/calendar scopes. Lifecycle status (`active`, `completed`, `interrupted`, `cancelled`) is evaluated from authoritative lifecycle timestamps; training stage is independently evaluated from `course_enrollments.training_stage`. Terminal courses remain available to status segments. A saved definition cannot bypass a source permission.
- The CRM workspace now exposes `OfficeStudentSegmentsPanel.vue` behind the explicit `crm_office_segments.view_students` grant; management controls require `crm_office_segments.manage_students`. Team-view controls now distinguish `crm_saved_views.view_team` from `crm_saved_views.manage_team`: readers can apply shared views but cannot see create/update/delete controls.
- Feature tests cover persistence, optimistic concurrency, archive, audit, owner isolation and default-deny.

Implementation update: lead owner assignment and allowed lead-status transitions now use the existing SalesLeadService domain commands, including per-record version preconditions, explicit action grants and durable per-record result/audit rows. Follow-up task creation remains available for leads and students. Authorized student course-stage transitions now reuse CourseEnrollmentService::changeStage with the previewed course version and per-record outcome/audit. Course-enrollment owner assignment remains on the separate nullable `course_enrollments.owner_membership_id` relation and never changes `lead_instructor_id`; it continues to use `CourseEnrollmentService::update` with the previewed course version, an active same-organization membership and a domain audit. Independently, student-record ownership is stored on `students.owner_membership_id` and is changed through `StudentService::assignOwner` with the student version precondition and its own explicit `students.owner.assign` grant. The student-level bulk action deduplicates unique Student IDs, includes students with zero or multiple course enrollments, and does not overwrite course-level owner or instructor assignments. Feature coverage verifies independent owner assignment and preservation of the lead instructor. The active-member owner picker and student-owner preview, execution and resume additionally require an explicit organization-scoped `staff.view` grant alongside `courses.edit` and `crm_office_segment_actions.execute_students`; none of these grants is auto-provisioned. Chromium now verifies the live DOM after a student segment is selected: the owner-assignment section and owner picker remain absent when any one of `courses.edit`, `staff.view` or `crm_office_segment_actions.execute_students` is explicitly denied, while the student segment panel itself remains visible. The browser fixtures revoke the selected grant and its organization scope rather than relying on an owner role's inherited defaults. Student segment lifecycle-status filters query the authoritative completion/interruption/cancellation timestamps separately from training-stage filters; the UI exposes the matching vocabularies, and the feature test verifies active/practice and cancelled-course selection independently. The execution path locks the organization and preview while creating the durable batch and serializes same-key execution. Each domain command runs inside a savepoint nested in an independent per-record transaction; a failed command rolls back its own effects while its failure/conflict/denial result and matching audit commit atomically. The batch persists bigint aggregate counters, a `next_offset` checkpoint, `running`/`paused`/`completed` state and `stop_requested_at`; each request processes at most 50 records, and explicit resume revalidates current action and source-scope grants, including finance/progress/calendar filters, before skipping already committed outcomes. A same-key parallel-worker feature test asserts one batch and exactly one effect per record; the 251-record feature test proves there is no 50/250 total-record cap and covers server chunking, one durable aggregate report, partial results, interruption recovery and explicit resume. A separate 251-course student-owner feature test exercises the student projection's all-segment enumeration, confirms the first 50-record chunk and resumes the same aggregate report through all 251 courses while proving every instructor assignment remains unchanged. Additional feature tests cover per-record mixed outcomes, default-deny, tenant isolation, independent student ownership, stage transitions, and subject-specific report/pause/resume permissions. The shared CRM office workspace renders lead and student segment panels together. The lead panel exposes an explicit whole-segment mode for owner assignment, status transitions and follow-up tasks, with a durable report and pause/resume controls; selected-record mode remains capped at 50. Chromium verifies the whole-segment follow-up preview/confirmation/report flow as well as mixed owner-assignment outcomes. Chromium verifies team-view read/manage separation and the student mixed-outcome owner assignment without changing instructor assignments. The bulk-action audit stores only a bounded `reason_recorded` flag in redacted metadata; the full per-record failure reason remains in the durable bulk result, not in audit metadata. Traceability records these acceptance paths. The PR remains Draft pending complete verification; do not mark Ready or merge. The shared bulk panel now also exposes student course lifecycle status actions: `cancel_course` requires a non-empty reason and the explicit `courses.cancel` grant; `restore_course` requires `courses.restore`. Both call the existing versioned `CourseEnrollmentService::cancel/restore` commands, preserve lifecycle history and domain audit, and produce independent per-course success/conflict results. Preview, execution and resume recheck the relevant action grant; a grant revoked after preview blocks execution before a batch is written. `completed` remains reached through the existing `training_completed` stage transition. `interrupted` is also an authorized lifecycle status: `interrupt_course` and `resume_course` call the existing versioned `CourseEnrollmentService` domain commands, require non-empty reasons and separate `courses.interrupt` / `courses.resume` grants, append lifecycle history and audit, and are rechecked at preview, execution and batch resume. Chromium covers a real mixed cancellation outcome (one success, one already-cancelled conflict); Feature coverage covers cancel, restore, audit and grant revocation.

## Wspólny panel operacji biura i odzyskiwanie przerwanych partii

- Operacje zbiorcze leadów i kursantów są dostępne w jednym komponencie `OfficeBulkActionsPanel.vue`. Użytkownik wybiera typ segmentu, segment, zakres (zaznaczone leady, pierwsze 50 rekordów albo `all_segment`) i akcję; oba typy rekordów przechodzą przez ten sam przepływ podglądu, jawnego potwierdzenia, wykonania i trwałego raportu. Zaznaczone identyfikatory leadów są przekazywane z listy segmentu do wspólnego panelu i ponownie walidowane po stronie serwera.
- Uprawnienia pozostają odrębne dla obu typów. Panel leadów wymaga jawnego widoku segmentów i leadów oraz odpowiedniego grantu akcji. Przypisanie właściciela kursanta wymaga łącznie `courses.edit`, `staff.view` i `crm_office_segment_actions.execute_students`; zmiana etapu wymaga `courses.stage.change` oraz `execute_students`. Brak któregokolwiek grantu usuwa odpowiednią opcję i sekcję z DOM.
- Panel odświeża listę segmentów po zapisaniu lub zmianie definicji w panelach zarządzania segmentami. Dotychczasowe widoki zarządzania filtrami pozostają rozdzielone, ale akcje masowe są wspólne.
- Test kursantów obejmujących 251 kursów symuluje przerwanie procesu po zatwierdzeniu pierwszej partii 50 rekordów: stan trwały pozostaje `running`, a wznowienie odzyskuje kolejne partie bez ponownego wykonania już zatwierdzonych efektów. Osobne testy pokrywają jawne pauzowanie oraz równoległą idempotencję.


## Course interruption and Student-record ownership completion

The office bulk-action contract now exposes course interruption and resumption as separate versioned domain commands. Both require non-empty reasons and distinct organization grants (`courses.interrupt`, `courses.resume`); the commands append lifecycle history and audit events, and bulk execution rechecks the action grant before processing each resumable batch.

Student ownership is persisted on `students.owner_membership_id`, separately from the retained course-enrollment owner field. The Stage-5 migration is registered as `2026_12_27_000008_add_student_owner_membership`. The office bulk action `assign_student_record_owner` targets unique Student IDs, including students with no enrollment and students with multiple enrollments, and requires `students.owner.assign` plus `staff.view`. The unfiltered office student segment projection includes one row per Student and presents the Student-level owner.


## Course resume lifecycle trigger correction

The Chromium trace for the mixed student lifecycle flow exposed a database-level catalog mismatch: the versioned `CourseEnrollmentService::resume` command appended the explicit `resumed` event, while the append-only PostgreSQL trigger rejected that event type. The bulk endpoint correctly committed two per-record failures with SQLSTATE 23514; HTTP 200 represented the durable aggregate report, not successful domain mutations.

The lifecycle event catalog now includes `resumed`, and the same database guard requires a non-empty reason for that event. A controlled Stage-5 expansion migration replaces only the reviewed append-only lifecycle-history trigger, preserving its append-only, actor, version-step and reason invariants. Feature coverage proves that the explicit resume command commits its history event and that a direct `resumed` event without a reason is rejected. This is distinct from the cancellation restore command: `restore` still cannot reopen an interrupted course.


## Append-only history fixture reset

The deterministic test reset now uses PostgreSQL `TRUNCATE` for `course_enrollment_lifecycle_events` and `training_hour_ledger_entries`, both append-only evidence tables. It no longer issues row-level `DELETE` against those tables. This is confined to the isolated synthetic test database; production triggers remain installed and unchanged.


## Database lifecycle audit allowlist correction

The repeated student-owner bulk failures were not caused by the PHP payload validator alone. The PostgreSQL `events_audit_log_payload_policy` trigger still omitted `owner_membership_id` from the `resources.lifecycle.v1` allowlist, so the database rejected the owner audit event with SQLSTATE 23514 and the per-record savepoint correctly rolled back the owner update. The controlled Stage-5 migration `2026_12_27_000010_extend_lifecycle_audit_owner_reference` replaces only that reviewed trigger definition, adding the tenant-scoped membership reference while retaining the closed allowlist and all sensitive-key checks. Feature coverage exercises the real PostgreSQL trigger path; arbitrary payload keys remain rejected.
