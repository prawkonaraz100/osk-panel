<?php

namespace App\Modules\SalesCrm;

use App\Modules\AuditNotification\AtomicAuditOutbox;
use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\ResourcesCore\ResourceDomainException;
use App\Modules\StudentsCourses\CourseEnrollmentService;
use App\Modules\StudentsCourses\StudentService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class SalesOfficeSegmentBulkActionService
{
    public function __construct(
        private readonly TenantAuthorizer $tenant,
        private readonly SalesOfficeSegmentService $officeSegments,
        private readonly SalesCrmLeadSegmentProjection $leadSegments,
        private readonly SalesLeadService $leads,
        private readonly CourseEnrollmentService $courses,
        private readonly StudentService $students,
        private readonly AtomicAuditOutbox $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>|null  $selectionIds
     * @return array<string, mixed>
     */
    public function preview(string $sessionId, string $segmentId, string $action, array $payload, string $requestId, int $selectionPage = 1, int $selectionPerPage = 50, ?array $selectionIds = null): array
    {
        $membership = $this->tenant->activeMembershipForSession($sessionId);
        $organizationId = $membership['organization_id'];
        if (! in_array($action, ['create_follow_up_task', 'assign_lead_owner', 'assign_student_owner', 'transition_lead_status', 'transition_course_stage', 'cancel_course', 'restore_course', 'interrupt_course', 'resume_course', 'assign_student_record_owner'], true)) {
            throw ValidationException::withMessages(['action' => ['Ta operacja nie jest dostępna w panelu segmentów.']]);
        }
        if ($action === 'create_follow_up_task') {
            $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'sales_lead_tasks.manage');
        } elseif ($action === 'assign_lead_owner') {
            $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.assign');
        } elseif ($action === 'transition_lead_status') {
            $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.transition');
        } elseif ($action === 'assign_student_owner') {
            $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'courses.edit');
            $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'staff.view');
        } elseif ($action === 'assign_student_record_owner') {
            $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'students.owner.assign');
            $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'staff.view');
        } elseif ($action === 'transition_course_stage') {
            $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'courses.stage.change');
        } elseif ($action === 'cancel_course') {
            $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'courses.cancel');
        } elseif ($action === 'restore_course') {
            $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'courses.restore');
        } elseif ($action === 'interrupt_course') {
            $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'courses.interrupt');
        } elseif ($action === 'resume_course') {
            $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'courses.resume');
        }
        $subjectType = $payload['subject_type'] ?? null;
        $selectionMode = (string) ($payload['selection_mode'] ?? 'current_page');
        $allSegment = $selectionMode === 'all_segment';
        if ($subjectType === 'student' && ($selectionMode === 'selected' || $selectionIds !== null)) {
            throw ValidationException::withMessages(['selection_mode' => ['Ręczna selekcja rekordów jest dostępna wyłącznie dla segmentów leadów.']]);
        }
        if ($allSegment && ($selectionIds !== null || $selectionPage !== 1)) {
            throw ValidationException::withMessages(['selection_mode' => ['Tryb całego segmentu nie łączy się z ręczną selekcją ani numerem strony.']]);
        }
        if (! in_array($subjectType, ['lead', 'student'], true)
            || ($subjectType === 'student' && ! in_array($action, ['create_follow_up_task', 'assign_student_owner', 'assign_student_record_owner', 'transition_course_stage', 'cancel_course', 'restore_course', 'interrupt_course', 'resume_course'], true))
            || ($subjectType === 'lead' && ! in_array($action, ['create_follow_up_task', 'assign_lead_owner', 'transition_lead_status'], true))) {
            throw ValidationException::withMessages(['subject_type' => ['Ta akcja wymaga obsługiwanego typu segmentu.']]);
        }
        /** @var list<array<string,mixed>> $context */
        $context = [];
        if ($subjectType === 'lead') {
            $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.view');
            $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'sales_segments.view');
            $this->requireLeadBulkExecutionGrant($sessionId, $organizationId);
            if ($selectionIds !== null) {
                $requestedIds = array_values(array_unique(array_map('strval', $selectionIds)));
                if ($requestedIds === [] || count($requestedIds) > 50 || count($requestedIds) !== count($selectionIds)) {
                    throw ValidationException::withMessages(['selection_ids' => ['Wybór musi zawierać od 1 do 50 unikalnych leadów.']]);
                }
                $firstPage = $this->leadSegments->leads($sessionId, $segmentId, 1, 50);
                $requested = array_fill_keys($requestedIds, true);
                $found = [];
                for ($pageNumber = 1; $pageNumber <= (int) $firstPage['meta']['last_page']; $pageNumber++) {
                    $candidatePage = $pageNumber === 1 ? $firstPage : $this->leadSegments->leads($sessionId, $segmentId, $pageNumber, 50);
                    foreach ($candidatePage['data'] as $candidate) {
                        $candidateId = (string) ($candidate['id'] ?? '');
                        if (isset($requested[$candidateId])) {
                            $found[$candidateId] = $candidate;
                        }
                    }
                }
                if (count($found) !== count($requestedIds)) {
                    throw ValidationException::withMessages(['selection_ids' => ['Co najmniej jeden wskazany lead nie należy już do bieżącego segmentu. Odśwież wybór.']]);
                }
                $members = array_map(static fn (string $id): array => $found[$id], $requestedIds);
                $selectionMeta = ['page' => 1, 'per_page' => count($members), 'total' => count($members), 'last_page' => 1];
            } elseif ($allSegment) {
                $firstPage = $this->leadSegments->leads($sessionId, $segmentId, 1, 50);
                $members = [];
                for ($pageNumber = 1; $pageNumber <= (int) $firstPage['meta']['last_page']; $pageNumber++) {
                    $candidatePage = $pageNumber === 1 ? $firstPage : $this->leadSegments->leads($sessionId, $segmentId, $pageNumber, 50);
                    array_push($members, ...$candidatePage['data']);
                }
                $selectionMeta = ['page' => 1, 'per_page' => 50, 'total' => (int) $firstPage['meta']['total'], 'last_page' => (int) $firstPage['meta']['last_page']];
            } else {
                $page = $this->leadSegments->leads($sessionId, $segmentId, $selectionPage, $selectionPerPage);
                $members = $page['data'];
                $selectionMeta = $page['meta'];
            }
            $context = array_map([self::class, 'leadPreviewRecord'], $members);
        } else {
            $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'crm_office_segment_actions.execute_students');
            $filters = $this->officeSegments->savedStudentSegmentFilters($sessionId, $segmentId);
            if ($action === 'assign_student_record_owner' && $allSegment) {
                $firstPage = $this->officeSegments->listStudentOwnerCandidates($sessionId, $segmentId, 1, 50);
                $members = [];
                for ($pageNumber = 1; $pageNumber <= (int) $firstPage['meta']['last_page']; $pageNumber++) {
                    $candidatePage = $pageNumber === 1 ? $firstPage : $this->officeSegments->listStudentOwnerCandidates($sessionId, $segmentId, $pageNumber, 50);
                    array_push($members, ...$candidatePage['data']);
                }
                $selectionMeta = ['page' => 1, 'per_page' => 50, 'total' => (int) $firstPage['meta']['total'], 'last_page' => (int) $firstPage['meta']['last_page']];
                $context = $members;
            } elseif ($action === 'assign_student_record_owner') {
                $page = $this->officeSegments->listStudentOwnerCandidates($sessionId, $segmentId, $selectionPage, $selectionPerPage);
                $members = $page['data'];
                $selectionMeta = $page['meta'];
                $context = $members;
            } elseif ($allSegment) {
                $firstPage = $this->officeSegments->list($sessionId, 'student', $filters, 1, 50);
                $members = [];
                for ($pageNumber = 1; $pageNumber <= (int) $firstPage['meta']['last_page']; $pageNumber++) {
                    $candidatePage = $pageNumber === 1 ? $firstPage : $this->officeSegments->list($sessionId, 'student', $filters, $pageNumber, 50);
                    array_push($members, ...$candidatePage['data']);
                }
                $selectionMeta = ['page' => 1, 'per_page' => 50, 'total' => (int) $firstPage['meta']['total'], 'last_page' => (int) $firstPage['meta']['last_page']];
            } else {
                $page = $this->officeSegments->list($sessionId, 'student', $filters, $selectionPage, $selectionPerPage);
                $members = $page['data'];
                $selectionMeta = $page['meta'];
            }
            if ($action !== 'assign_student_record_owner') {
                $context = array_map(static fn (array $row): array => ['id' => $row['id'], 'course_id' => $row['course_id'], 'label' => $row['label'], 'stage' => $row['stage'], 'lead_instructor_id' => $row['lead_instructor_id'], 'owner_membership_id' => $row['owner_membership_id'], 'version' => $row['version']], $members);
            }
        }
        /** @var list<array<string, mixed>> $context */
        $excludedWithoutCourseCount = 0;
        $courseActions = ['transition_course_stage', 'assign_student_owner', 'cancel_course', 'restore_course', 'interrupt_course', 'resume_course'];
        if ($subjectType === 'student' && in_array($action, $courseActions, true)) {
            $beforeCourseFiltering = count($context);
            $context = array_values(array_filter(
                $context,
                static fn (array $record): bool => is_string($record['course_id'] ?? null) && $record['course_id'] !== '',
            ));
            $excludedWithoutCourseCount = $beforeCourseFiltering - count($context);
            if ($allSegment) {
                $selectionMeta = [
                    'page' => 1,
                    'per_page' => 50,
                    'total' => count($context),
                    'last_page' => max(1, (int) ceil(count($context) / 50)),
                ];
            }
        }
        if (in_array($action, $courseActions, true) && collect($context)->contains(
            static fn (array $record): bool => (int) ($record['version'] ?? 0) < 1,
        )) {
            throw ValidationException::withMessages(['segment' => ['Masowa akcja kursu wymaga aktualnej wersji każdego istniejącego zapisu.']]);
        }
        if ($selectionPage < 1 || $selectionPerPage < 1 || $selectionPerPage > 50) {
            throw ValidationException::withMessages(['selection_page' => ['Wybierz prawidłową, jawną partię segmentu (1–50 rekordów).']]);
        }
        if ($context === [] || (! $allSegment && count($context) > $selectionPerPage)) {
            throw ValidationException::withMessages(['segment' => ['Wybrana partia segmentu jest pusta lub przekracza jawny rozmiar strony.']]);
        }
        /** @var array<string, mixed> $actionPayload */
        $actionPayload = match ($action) {
            'create_follow_up_task' => [
                'title' => trim((string) ($payload['title'] ?? '')),
                'due_at' => CarbonImmutable::parse((string) ($payload['due_at'] ?? ''))->utc()->toIso8601String(),
                'priority' => (int) ($payload['priority'] ?? 2),
                'assigned_membership_id' => $payload['assigned_membership_id'] ?? null,
            ],
            'assign_lead_owner' => [
                'assigned_membership_id' => (string) ($payload['assigned_membership_id'] ?? ''),
            ],
            'assign_student_owner' => [
                'assigned_membership_id' => (string) ($payload['assigned_membership_id'] ?? ''),
            ],
            'assign_student_record_owner' => ['assigned_membership_id' => (string) ($payload['assigned_membership_id'] ?? '')],
            'transition_lead_status' => [
                'target_status' => (string) ($payload['target_status'] ?? ''),
                'reason_code' => $payload['reason_code'] ?? null,
            ],
            'transition_course_stage' => [
                'target_stage' => (string) ($payload['target_stage'] ?? ''),
                'reason' => $payload['reason'] ?? null,
            ],
            'cancel_course' => ['reason' => trim((string) ($payload['reason'] ?? ''))],
            'interrupt_course' => ['reason' => trim((string) ($payload['reason'] ?? ''))],
            'resume_course' => ['reason' => trim((string) ($payload['reason'] ?? ''))],
            'restore_course' => [],
        };
        if ($action === 'create_follow_up_task' && ($actionPayload['title'] === '' || mb_strlen((string) $actionPayload['title']) > 160)) {
            throw ValidationException::withMessages(['title' => ['Tytuł zadania jest wymagany (maks. 160 znaków).']]);
        }
        if (in_array($action, ['assign_student_owner', 'assign_student_record_owner'], true) && $actionPayload['assigned_membership_id'] === '') {
            throw ValidationException::withMessages(['assigned_membership_id' => ['Wybierz właściciela kursanta.']]);
        }
        if ($action === 'assign_lead_owner' && $actionPayload['assigned_membership_id'] === '') {
            throw ValidationException::withMessages(['assigned_membership_id' => ['Wybierz opiekuna.']]);
        }
        if (in_array($action, ['assign_student_owner', 'assign_student_record_owner'], true) && ! DB::table('organization_memberships')
            ->where('organization_id', $organizationId)
            ->where('id', $actionPayload['assigned_membership_id'])
            ->where('status', 'active')
            ->exists()) {
            throw ValidationException::withMessages(['assigned_membership_id' => ['Wybierz aktywnego członka tego OSK.']]);
        }
        if ($action === 'transition_lead_status' && ! in_array($actionPayload['target_status'], ['contacted', 'qualified', 'offer_sent', 'lost', 'withdrawn', 'new'], true)) {
            throw ValidationException::withMessages(['target_status' => ['Wybierz dozwolony status docelowy.']]);
        }
        if ($action === 'transition_course_stage' && ! in_array($actionPayload['target_stage'], ['unassigned', 'theory', 'practice', 'documentation', 'word_exam', 'supplementary_training', 'training_completed'], true)) {
            throw ValidationException::withMessages(['target_stage' => ['Wybierz dozwolony etap szkolenia.']]);
        }
        if (in_array($action, ['cancel_course', 'interrupt_course', 'resume_course'], true) && $actionPayload['reason'] === '') {
            throw ValidationException::withMessages(['reason' => ['Podaj wymagany powód zmiany statusu kursu.']]);
        }
        $recordIds = array_map(static fn (array $row): string => (string) (in_array($action, ['transition_course_stage', 'assign_student_owner', 'cancel_course', 'restore_course', 'interrupt_course', 'resume_course'], true) ? $row['course_id'] : $row['id']), $context);
        $previewId = (string) Str::uuid7();
        $expiresAt = now()->addMinutes(10);
        DB::table('sales_office_bulk_action_previews')->insert([
            'id' => $previewId, 'organization_id' => $organizationId, 'actor_membership_id' => $membership['id'],
            'subject_type' => $subjectType, 'segment_id' => $segmentId, 'action' => $action,
            'record_ids' => json_encode($recordIds, JSON_THROW_ON_ERROR),
            'record_context' => json_encode($context, JSON_THROW_ON_ERROR),
            'action_payload' => json_encode($actionPayload, JSON_THROW_ON_ERROR),
            'selection_hash' => hash('sha256', json_encode([$subjectType, $segmentId, $action, $recordIds, $actionPayload], JSON_THROW_ON_ERROR)),
            'expires_at' => $expiresAt, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return [
            'preview_token' => Crypt::encryptString(json_encode(['id' => $previewId, 'organization_id' => $organizationId, 'actor_membership_id' => $membership['id']], JSON_THROW_ON_ERROR)),
            'subject_type' => $subjectType, 'action' => $action, 'count' => count($context),
            'excluded_count' => $excludedWithoutCourseCount,
            'selection' => ['page' => $selectionMeta['page'], 'per_page' => $selectionMeta['per_page'], 'total' => $selectionMeta['total'], 'last_page' => $selectionMeta['last_page']],
            'records' => $context, 'effect' => $actionPayload,
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }

    /**
     * @param  array<string,mixed>  $row
     * @return array{id:string,label:string,status:mixed,version:mixed}
     */
    public static function leadPreviewRecord(array $row): array
    {
        $label = trim((string) ($row['label'] ?? ''));
        if ($label === '') {
            throw ValidationException::withMessages(['segment' => ['Rekord segmentu nie ma prawidłowej etykiety prezentacyjnej. Odśwież segment i spróbuj ponownie.']]);
        }

        if (! isset($row['id']) || ! is_string($row['id']) || $row['id'] === '') {
            throw ValidationException::withMessages(['segment' => ['Rekord segmentu nie ma prawidłowego identyfikatora. Odśwież segment i spróbuj ponownie.']]);
        }

        return ['id' => $row['id'], 'label' => $label, 'status' => $row['status'] ?? null, 'assigned_membership_id' => $row['assigned_membership_id'] ?? null, 'version' => $row['version'] ?? null];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function execute(string $sessionId, string $segmentId, string $token, int $confirmCount, array $payload, string $idempotencyKey, string $requestId): array
    {
        $prepared = DB::transaction(function () use ($sessionId, $segmentId, $token, $confirmCount, $payload, $idempotencyKey): array {

            $claims = json_decode(Crypt::decryptString($token), true, 512, JSON_THROW_ON_ERROR);
            $membership = $this->tenant->activeMembershipForSession($sessionId);
            DB::table('organizations')->where('id', $membership['organization_id'])->lockForUpdate()->firstOrFail();
            if (($claims['organization_id'] ?? null) !== $membership['organization_id']
                || ($claims['actor_membership_id'] ?? null) !== $membership['id']) {
                throw new AuthorizationException('Podgląd należy do innego członka lub organizacji.');
            }
            $preview = DB::table('sales_office_bulk_action_previews')->where('organization_id', $membership['organization_id'])
                ->where('id', $claims['id'])->lockForUpdate()->first();
            if ($preview === null || (string) $preview->segment_id !== $segmentId || CarbonImmutable::parse($preview->expires_at)->isPast()) {
                abort(409, 'Podgląd wygasł lub nie istnieje.');
            }
            $ids = json_decode((string) $preview->record_ids, true, 512, JSON_THROW_ON_ERROR);
            $expectedPayload = json_decode((string) $preview->action_payload, true, 512, JSON_THROW_ON_ERROR);
            if ($preview->action === 'create_follow_up_task' && (! isset($payload['title'], $payload['due_at']))) {
                throw ValidationException::withMessages(['action' => ['Tytuł i termin zadania są wymagane.']]);
            }
            if ($preview->action === 'assign_student_owner' && ! isset($payload['assigned_membership_id'])) {
                throw ValidationException::withMessages(['assigned_membership_id' => ['Wybierz właściciela kursanta.']]);
            }
            if ($preview->action === 'assign_lead_owner' && ! isset($payload['assigned_membership_id'])) {
                throw ValidationException::withMessages(['assigned_membership_id' => ['Wybierz opiekuna.']]);
            }
            if ($preview->action === 'transition_lead_status' && ! isset($payload['target_status'])) {
                throw ValidationException::withMessages(['target_status' => ['Wybierz status docelowy.']]);
            }
            if ($preview->action === 'transition_course_stage' && ! isset($payload['target_stage'])) {
                throw ValidationException::withMessages(['target_stage' => ['Wybierz etap docelowy.']]);
            }
            if (in_array($preview->action, ['cancel_course', 'interrupt_course', 'resume_course'], true) && ! isset($payload['reason'])) {
                throw ValidationException::withMessages(['reason' => ['Podaj wymagany powód zmiany statusu kursu.']]);
            }
            /** @var array<string, mixed> $submittedPayload */
            $submittedPayload = match ((string) $preview->action) {
                'create_follow_up_task' => [
                    'title' => (string) $payload['title'],
                    'due_at' => CarbonImmutable::parse((string) $payload['due_at'])->utc()->toIso8601String(),
                    'priority' => (int) ($payload['priority'] ?? 2),
                    'assigned_membership_id' => $payload['assigned_membership_id'] ?? null,
                ],
                'assign_lead_owner' => ['assigned_membership_id' => (string) ($payload['assigned_membership_id'] ?? '')],
                'assign_student_owner' => ['assigned_membership_id' => (string) ($payload['assigned_membership_id'] ?? '')],
                'assign_student_record_owner' => ['assigned_membership_id' => (string) ($payload['assigned_membership_id'] ?? '')],
                'transition_lead_status' => ['target_status' => (string) ($payload['target_status'] ?? ''), 'reason_code' => $payload['reason_code'] ?? null],
                'transition_course_stage' => ['target_stage' => (string) ($payload['target_stage'] ?? ''), 'reason' => $payload['reason'] ?? null],
                'cancel_course' => ['reason' => trim((string) ($payload['reason'] ?? ''))],
                'interrupt_course' => ['reason' => trim((string) ($payload['reason'] ?? ''))],
                'resume_course' => ['reason' => trim((string) ($payload['reason'] ?? ''))],
                'restore_course' => [],
                default => throw ValidationException::withMessages(['action' => ['Nieobsługiwana akcja.']]),
            };
            if ($expectedPayload !== $submittedPayload) {
                abort(409, 'Dane akcji różnią się od zatwierdzonego podglądu.');
            }
            $requestHash = hash('sha256', json_encode([
                'segment_id' => $segmentId,
                'preview_selection_hash' => (string) $preview->selection_hash,
                'payload' => $submittedPayload,
                'confirm_count' => $confirmCount,
            ], JSON_THROW_ON_ERROR));
            // The database uniqueness boundary is organization + key, not actor + key.
            // Look up that exact boundary before attempting an insert so a key replayed
            // by another membership is a deterministic conflict instead of a unique-key
            // violation (and cannot disclose the original actor's report).
            $existingByKey = DB::table('sales_office_bulk_action_batches')
                ->where('organization_id', $membership['organization_id'])
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($existingByKey !== null) {
                if ((string) $existingByKey->actor_membership_id !== (string) $membership['id']
                    || ! hash_equals((string) $existingByKey->request_hash, $requestHash)) {
                    abort(409, 'Klucz idempotencji został już użyty dla innego wykonawcy, zakresu lub payloadu.');
                }

                $originalPreview = DB::table('sales_office_bulk_action_previews')->where('id', $existingByKey->preview_id)->firstOrFail();

                return ['batch_id' => (string) $existingByKey->id, 'membership' => $membership, 'preview' => $originalPreview, 'submitted_payload' => $submittedPayload];
            }
            if ($confirmCount !== count($ids)) {
                abort(422, 'Potwierdzona liczba nie odpowiada podglądowi.');
            }
            if ($preview->consumed_at !== null) {
                $existingBatch = DB::table('sales_office_bulk_action_batches')
                    ->where('organization_id', $membership['organization_id'])
                    ->where('preview_id', $preview->id)
                    ->where('actor_membership_id', $membership['id'])
                    ->first();
                if ($existingBatch !== null) {
                    return ['batch_id' => (string) $existingBatch->id, 'membership' => $membership, 'preview' => $preview, 'submitted_payload' => $submittedPayload];
                }
                abort(409, 'Podgląd został wykorzystany bez dostępnego raportu.');
            }
            if ($preview->action === 'create_follow_up_task') {
                $this->tenant->requireOrganizationPermission($sessionId, $membership['organization_id'], 'sales_lead_tasks.manage');
            } elseif ($preview->action === 'assign_lead_owner') {
                $this->tenant->requireOrganizationPermission($sessionId, $membership['organization_id'], 'sales_leads.assign');
            } elseif ($preview->action === 'assign_student_owner') {
                $this->tenant->requireOrganizationPermission($sessionId, $membership['organization_id'], 'courses.edit');
                $this->tenant->requireOrganizationPermission($sessionId, $membership['organization_id'], 'staff.view');
            } elseif ($preview->action === 'transition_lead_status') {
                $this->tenant->requireOrganizationPermission($sessionId, $membership['organization_id'], 'sales_leads.transition');
            } elseif ($preview->action === 'transition_course_stage') {
                $this->tenant->requireOrganizationPermission($sessionId, $membership['organization_id'], 'courses.stage.change');
            } elseif ($preview->action === 'cancel_course') {
                $this->tenant->requireOrganizationPermission($sessionId, $membership['organization_id'], 'courses.cancel');
            } elseif ($preview->action === 'restore_course') {
                $this->tenant->requireOrganizationPermission($sessionId, $membership['organization_id'], 'courses.restore');
            } elseif ($preview->action === 'interrupt_course') {
                $this->tenant->requireOrganizationPermission($sessionId, $membership['organization_id'], 'courses.interrupt');
            } elseif ($preview->action === 'resume_course') {
                $this->tenant->requireOrganizationPermission($sessionId, $membership['organization_id'], 'courses.resume');
            }
            if ($preview->subject_type === 'student') {
                $this->tenant->requireOrganizationPermission($sessionId, $membership['organization_id'], 'crm_office_segments.view_students');
                $this->tenant->requireOrganizationPermission($sessionId, $membership['organization_id'], 'crm_office_segment_actions.execute_students');
            } else {
                $this->tenant->requireOrganizationPermission($sessionId, $membership['organization_id'], 'sales_leads.view');
                $this->tenant->requireOrganizationPermission($sessionId, $membership['organization_id'], 'sales_segments.view');
                $this->requireLeadBulkExecutionGrant($sessionId, $membership['organization_id']);
            }
            $batchId = (string) Str::uuid7();
            DB::transaction(function () use ($preview, $batchId, $membership, $ids, $idempotencyKey, $requestHash): void {
                $affected = DB::table('sales_office_bulk_action_previews')->where('id', $preview->id)
                    ->whereNull('consumed_at')->update(['consumed_at' => now(), 'updated_at' => now()]);
                if ($affected !== 1) {
                    abort(409, 'Podgląd został już wykorzystany.');
                }
                DB::table('sales_office_bulk_action_batches')->insert([
                    'id' => $batchId, 'organization_id' => $membership['organization_id'], 'preview_id' => $preview->id,
                    'actor_membership_id' => $membership['id'], 'subject_type' => $preview->subject_type,
                    'segment_id' => $preview->segment_id, 'action' => $preview->action, 'total_count' => count($ids),
                    'success_count' => 0, 'failure_count' => 0, 'status' => 'queued', 'next_offset' => 0, 'idempotency_key' => $idempotencyKey,
                    'request_hash' => $requestHash, 'executed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
            });

            return ['batch_id' => $batchId, 'membership' => $membership, 'preview' => $preview, 'submitted_payload' => $submittedPayload];
        });

        /** @var array{batch_id:string, membership:array<string, mixed>, preview:object{record_context:string, action:string, subject_type:string, segment_id:string}, submitted_payload:array<string, mixed>} $prepared */
        return $this->processBatch(
            $sessionId,
            $prepared['membership'],
            $prepared['preview'],
            $prepared['batch_id'],
            $prepared['submitted_payload'],
            $requestId,
        );
    }

    /**
     * @param  array<string, mixed>  $membership
     * @param  object{record_context:string, action:string, subject_type:string, segment_id:string}  $preview
     * @param  array<string, mixed>  $submittedPayload
     * @return array<string, mixed>
     */
    private function processBatch(string $sessionId, array $membership, object $preview, string $batchId, array $submittedPayload, string $requestId): array
    {
        $this->requireBatchExecutionGrants($sessionId, $membership['organization_id'], $preview);
        /** @var list<array<string, mixed>> $context */
        $context = json_decode((string) $preview->record_context, true, 512, JSON_THROW_ON_ERROR);
        $existingIds = DB::table('sales_office_bulk_action_results')
            ->where('organization_id', $membership['organization_id'])
            ->where('batch_id', $batchId)
            ->pluck('record_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all();
        $existingLookup = array_fill_keys($existingIds, true);
        $pending = array_values(array_filter($context, static function (array $record) use ($preview, $existingLookup): bool {
            $recordId = in_array($preview->action, ['transition_course_stage', 'assign_student_owner', 'cancel_course', 'restore_course', 'interrupt_course', 'resume_course'], true)
                ? (string) $record['course_id']
                : (string) $record['id'];

            return ! isset($existingLookup[$recordId]);
        }));
        $chunk = array_slice($pending, 0, 50);
        DB::table('sales_office_bulk_action_batches')->where('id', $batchId)->whereNull('stop_requested_at')->where('status', '!=', 'completed')->update(['status' => 'running', 'updated_at' => now()]);

        foreach ($chunk as $record) {
            DB::transaction(function () use ($sessionId, $membership, $preview, $batchId, $submittedPayload, $requestId, $record): void {
                $batch = DB::table('sales_office_bulk_action_batches')
                    ->where('organization_id', $membership['organization_id'])
                    ->where('id', $batchId)
                    ->lockForUpdate()
                    ->first();
                if ($batch === null) {
                    abort(404);
                }
                if ($batch->stop_requested_at !== null) {
                    DB::table('sales_office_bulk_action_batches')->where('id', $batchId)->update(['status' => 'paused', 'updated_at' => now()]);

                    return;
                }
                $resultRecordId = (string) (in_array($preview->action, ['transition_course_stage', 'assign_student_owner', 'cancel_course', 'restore_course', 'interrupt_course', 'resume_course'], true) ? $record['course_id'] : $record['id']);
                if (DB::table('sales_office_bulk_action_results')->where('batch_id', $batchId)->where('record_id', $resultRecordId)->exists()) {
                    return;
                }

                try {
                    // Isolate the domain command behind a savepoint. If a command throws
                    // after any intermediate write, its effects roll back while the
                    // outer per-record transaction still commits the durable failure
                    // result and matching audit event.
                    $effect = DB::transaction(function () use ($sessionId, $membership, $preview, $submittedPayload, $requestId, $record): array {
                        if ($preview->action === 'assign_student_record_owner') {
                            $student = $this->students->assignOwner($sessionId, (string) $record['id'], (string) $submittedPayload['assigned_membership_id'], $requestId, '"v'.(int) $record['version'].'"');

                            return ['student_id' => $record['id'], 'owner_membership_id' => $student['owner_membership_id'] ?? $submittedPayload['assigned_membership_id']];
                        }
                        if ($preview->action === 'assign_student_owner') {
                            // The preview is an explicit concurrency boundary: do not silently
                            // refresh a course version after confirmation. A changed record is
                            // a durable per-record conflict, even if the requested owner update
                            // would otherwise be valid against the newer row.
                            $courseSnapshot = DB::table('course_enrollments')
                                ->where('organization_id', $membership['organization_id'])
                                ->where('id', (string) $record['course_id'])
                                ->lockForUpdate()
                                ->first(['version']);
                            if ($courseSnapshot === null || (int) $courseSnapshot->version !== (int) $record['version']) {
                                throw ResourceDomainException::conflict('CourseEnrollment changed after the office preview was prepared.');
                            }
                        }
                        if ($preview->action === 'create_follow_up_task') {
                            $taskInput = [
                                'title' => (string) $submittedPayload['title'],
                                'due_at' => (string) $submittedPayload['due_at'],
                                'priority' => (int) $submittedPayload['priority'],
                                'assigned_membership_id' => is_string($submittedPayload['assigned_membership_id'] ?? null) ? $submittedPayload['assigned_membership_id'] : null,
                            ];
                            $taskInput[$preview->subject_type === 'lead' ? 'sales_lead_id' : 'student_id'] = $record['id'];
                            $task = $this->leads->createOfficeTask($sessionId, $taskInput, $requestId);

                            return ['task_id' => $task['id']];
                        }
                        if ($preview->action === 'assign_lead_owner') {
                            $lead = $this->leads->assign($sessionId, (string) $record['id'], (string) $submittedPayload['assigned_membership_id'], $requestId, '"v'.(int) $record['version'].'"');

                            return ['assigned_membership_id' => $lead['assigned_membership_id'] ?? $submittedPayload['assigned_membership_id']];
                        }
                        if ($preview->action === 'transition_lead_status') {
                            $lead = $this->leads->transition($sessionId, (string) $record['id'], (string) $submittedPayload['target_status'], is_string($submittedPayload['reason_code'] ?? null) ? $submittedPayload['reason_code'] : null, $requestId, '"v'.(int) $record['version'].'"');

                            return ['status' => $lead['status'] ?? $submittedPayload['target_status']];
                        }
                        if ($preview->action === 'transition_course_stage') {
                            $course = $this->courses->changeStage($sessionId, (string) $record['course_id'], (string) $submittedPayload['target_stage'], is_string($submittedPayload['reason'] ?? null) ? $submittedPayload['reason'] : null, $requestId, '"v'.(int) $record['version'].'"');

                            return ['course_id' => $record['course_id'], 'training_stage' => $course['training_stage'] ?? $submittedPayload['target_stage']];
                        }
                        if ($preview->action === 'cancel_course') {
                            $course = $this->courses->cancel($sessionId, (string) $record['course_id'], (string) $submittedPayload['reason'], $requestId, '"v'.(int) $record['version'].'"');

                            return ['course_id' => $record['course_id'], 'status' => $course['status'] ?? 'cancelled'];
                        }
                        if ($preview->action === 'restore_course') {
                            $course = $this->courses->restore($sessionId, (string) $record['course_id'], $requestId, '"v'.(int) $record['version'].'"');

                            return ['course_id' => $record['course_id'], 'status' => $course['status'] ?? 'active'];
                        }
                        if ($preview->action === 'interrupt_course') {
                            $this->courses->interrupt($sessionId, (string) $record['course_id'], (string) $submittedPayload['reason'], $requestId, '"v'.(int) $record['version'].'"');

                            return ['course_id' => $record['course_id'], 'status' => 'interrupted'];
                        }
                        if ($preview->action === 'resume_course') {
                            $this->courses->resume($sessionId, (string) $record['course_id'], (string) $submittedPayload['reason'], $requestId, '"v'.(int) $record['version'].'"');

                            return ['course_id' => $record['course_id'], 'status' => 'active'];
                        }

                        $course = $this->courses->update($sessionId, (string) $record['course_id'], ['owner_membership_id' => (string) $submittedPayload['assigned_membership_id']], $requestId, '"v'.(int) $record['version'].'"');

                        return ['course_id' => $record['course_id'], 'owner_membership_id' => $course['owner_membership_id'] ?? $submittedPayload['assigned_membership_id']];
                    });
                    $status = 'success';
                    $reason = null;
                } catch (Throwable $error) {
                    $status = 'failed';
                    if ($error instanceof AuthorizationException) {
                        $status = 'denied';
                    } elseif (($error instanceof ResourceDomainException && $error->httpStatus === 409)
                        || ($error instanceof HttpExceptionInterface && $error->getStatusCode() === 409)) {
                        $status = 'conflict';
                    }
                    $reason = mb_substr($error->getMessage(), 0, 500);
                    $effect = null;
                }

                DB::table('sales_office_bulk_action_results')->insert([
                    'id' => (string) Str::uuid7(),
                    'organization_id' => $membership['organization_id'],
                    'batch_id' => $batchId,
                    'record_id' => $resultRecordId,
                    'subject_type' => $preview->subject_type,
                    'status' => $status,
                    'reason' => $reason,
                    'effect' => $effect === null ? null : json_encode($effect, JSON_THROW_ON_ERROR),
                    'created_at' => now(),
                ]);
                $this->audit->recordOrganizationEvent(
                    $membership['organization_id'],
                    $membership['id'],
                    $membership['user_id'],
                    match ($status) {
                        'success' => 'sales_office_segment.bulk_action.record_succeeded',
                        'conflict' => 'sales_office_segment.bulk_action.record_conflicted',
                        'denied' => 'sales_office_segment.bulk_action.record_denied',
                        default => 'sales_office_segment.bulk_action.record_failed',
                    },
                    in_array($preview->action, ['transition_course_stage', 'assign_student_owner', 'cancel_course', 'restore_course', 'interrupt_course', 'resume_course'], true) ? 'course_enrollment' : ($preview->subject_type === 'lead' ? 'sales_lead' : 'student'),
                    $resultRecordId,
                    $requestId,
                    ['state' => 'unchanged_before_action'],
                    ['state' => $status, 'fields' => [
                        'batch_id' => $batchId,
                        'segment_id' => (string) $preview->segment_id,
                        'action' => (string) $preview->action,
                        'result_status' => $status,
                        'reason_recorded' => $reason !== null,
                    ], 'archived' => false],
                );

                $processedCount = (int) DB::table('sales_office_bulk_action_results')->where('batch_id', $batchId)->count();
                $remainingCount = max(0, (int) $batch->total_count - $processedCount);
                DB::table('sales_office_bulk_action_batches')->where('id', $batchId)->update([
                    'success_count' => DB::table('sales_office_bulk_action_results')->where('batch_id', $batchId)->where('status', 'success')->count(),
                    'failure_count' => DB::table('sales_office_bulk_action_results')->where('batch_id', $batchId)->where('status', 'failed')->count(),
                    'conflict_count' => DB::table('sales_office_bulk_action_results')->where('batch_id', $batchId)->where('status', 'conflict')->count(),
                    'denied_count' => DB::table('sales_office_bulk_action_results')->where('batch_id', $batchId)->where('status', 'denied')->count(),
                    'next_offset' => $processedCount,
                    'status' => $remainingCount === 0 ? 'completed' : 'running',
                    'completed_at' => $remainingCount === 0 ? now() : null,
                    'stop_requested_at' => $remainingCount === 0 ? null : $batch->stop_requested_at,
                    'updated_at' => now(),
                ]);
            });
        }

        $processedCount = (int) DB::table('sales_office_bulk_action_results')->where('batch_id', $batchId)->count();
        $remainingCount = max(0, count($context) - $processedCount);
        if ($remainingCount === 0) {
            DB::table('sales_office_bulk_action_batches')->where('id', $batchId)->update([
                'status' => 'completed',
                'next_offset' => $processedCount,
                'completed_at' => now(),
                'stop_requested_at' => null,
                'updated_at' => now(),
            ]);
        } else {
            DB::table('sales_office_bulk_action_batches')->where('id', $batchId)->whereNull('stop_requested_at')->update([
                'status' => 'paused',
                'next_offset' => $processedCount,
                'updated_at' => now(),
            ]);
        }

        return $this->report($membership['organization_id'], $batchId);
    }

    /** @param object{action:string, subject_type:string, segment_id:string} $preview */
    private function requireBatchExecutionGrants(string $sessionId, string $organizationId, object $preview): void
    {
        if ($preview->subject_type === 'student') {
            $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'crm_office_segments.view_students');
            $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'crm_office_segment_actions.execute_students');
            $filters = $this->officeSegments->savedStudentSegmentFilters($sessionId, $preview->segment_id);
            // Re-evaluate the exact source permission intersection at execute/resume,
            // including finance, progress and calendar filters when those are present.
            if ($preview->action === 'assign_student_record_owner') {
                $this->officeSegments->listStudentOwnerCandidates($sessionId, $preview->segment_id, 1, 1);
            } else {
                $this->officeSegments->list($sessionId, 'student', $filters, 1, 1);
            }
            if ($preview->action === 'create_follow_up_task') {
                $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'sales_lead_tasks.manage');
            } elseif ($preview->action === 'assign_student_owner') {
                $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'courses.edit');
                $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'staff.view');
            } elseif ($preview->action === 'assign_student_record_owner') {
                $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'students.owner.assign');
                $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'staff.view');
            } elseif ($preview->action === 'transition_course_stage') {
                $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'courses.stage.change');
            } elseif ($preview->action === 'cancel_course') {
                $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'courses.cancel');
            } elseif ($preview->action === 'restore_course') {
                $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'courses.restore');
            } elseif ($preview->action === 'interrupt_course') {
                $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'courses.interrupt');
            } elseif ($preview->action === 'resume_course') {
                $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'courses.resume');
            }

            return;
        }

        $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.view');
        $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'sales_segments.view');
        $this->requireLeadBulkExecutionGrant($sessionId, $organizationId);
        if ($preview->action === 'create_follow_up_task') {
            $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'sales_lead_tasks.manage');
        } elseif ($preview->action === 'assign_lead_owner') {
            $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.assign');
        } elseif ($preview->action === 'transition_lead_status') {
            $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.transition');
        }
    }

    private function requireLeadBulkExecutionGrant(string $sessionId, string $organizationId): void
    {
        try {
            $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'sales_segment_actions.execute');
        } catch (AuthorizationException) {
            $this->tenant->requireOrganizationPermission($sessionId, $organizationId, 'sales_segment_actions.execute_all');
        }
    }

    /** @return array<string, mixed> */
    public function pauseForActor(string $sessionId, string $batchId): array
    {
        $membership = $this->tenant->activeMembershipForSession($sessionId);
        DB::transaction(function () use ($membership, $batchId, $sessionId): void {
            $batch = DB::table('sales_office_bulk_action_batches')
                ->where('organization_id', $membership['organization_id'])
                ->where('id', $batchId)
                ->lockForUpdate()
                ->first();
            if ($batch === null) {
                abort(404);
            }
            $this->requireBatchReportVisibility($sessionId, $membership, $batch);
            if ($batch->status !== 'completed') {
                DB::table('sales_office_bulk_action_batches')->where('id', $batchId)->update([
                    'status' => 'paused',
                    'stop_requested_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        return $this->report($membership['organization_id'], $batchId);
    }

    /** @return array<string, mixed> */
    public function resumeForActor(string $sessionId, string $batchId, string $requestId): array
    {
        $membership = $this->tenant->activeMembershipForSession($sessionId);
        $batch = DB::table('sales_office_bulk_action_batches')
            ->where('organization_id', $membership['organization_id'])
            ->where('id', $batchId)
            ->first();
        if ($batch === null) {
            abort(404);
        }
        $this->requireBatchReportVisibility($sessionId, $membership, $batch);
        if (! in_array((string) $batch->status, ['queued', 'paused', 'running', 'completed'], true)) {
            abort(409, 'Partia jest już wykonywana i nie może zostać wznowiona równolegle.');
        }
        if ($batch->status === 'completed') {
            return $this->report($membership['organization_id'], $batchId);
        }
        $preview = DB::table('sales_office_bulk_action_previews')
            ->where('organization_id', $membership['organization_id'])
            ->where('id', $batch->preview_id)
            ->first();
        if ($preview === null) {
            abort(409, 'Brak podglądu źródłowego dla wznowienia partii.');
        }
        /** @var object{record_context:string, action:string, subject_type:string, segment_id:string, action_payload:string} $preview */
        $this->requireBatchExecutionGrants($sessionId, $membership['organization_id'], $preview);
        $payload = json_decode((string) $preview->action_payload, true, 512, JSON_THROW_ON_ERROR);
        DB::table('sales_office_bulk_action_batches')->where('id', $batchId)->update([
            'status' => 'queued',
            'stop_requested_at' => null,
            'updated_at' => now(),
        ]);

        return $this->processBatch($sessionId, $membership, $preview, $batchId, $payload, $requestId);
    }

    /** @return array<string, mixed> */
    public function reportForActor(string $sessionId, string $batchId): array
    {
        $membership = $this->tenant->activeMembershipForSession($sessionId);
        $batch = DB::table('sales_office_bulk_action_batches')->where('organization_id', $membership['organization_id'])->where('id', $batchId)->first();
        if ($batch === null) {
            abort(404);
        }
        $this->requireBatchReportVisibility($sessionId, $membership, $batch);

        return $this->report($membership['organization_id'], $batchId);
    }

    /**
     * @param  array<string, mixed>  $membership
     */
    private function requireBatchReportVisibility(string $sessionId, array $membership, \stdClass $batch): void
    {
        if ((string) $batch->actor_membership_id !== (string) $membership['id']) {
            // Office managers may inspect another actor's batch only when they
            // also hold the subject-specific visibility grant. Task management
            // alone must never disclose student or lead records across scopes.
            $this->tenant->requireOrganizationPermission($sessionId, $membership['organization_id'], 'sales_lead_tasks.manage');
        }

        if ($batch->subject_type === 'student') {
            $this->tenant->requireOrganizationPermission($sessionId, $membership['organization_id'], 'crm_office_segments.view_students');

            return;
        }

        $this->tenant->requireOrganizationPermission($sessionId, $membership['organization_id'], 'sales_leads.view');
        $this->tenant->requireOrganizationPermission($sessionId, $membership['organization_id'], 'sales_segments.view');
    }

    /** @return array<string, mixed> */
    private function report(string $organizationId, string $batchId): array
    {
        $batch = DB::table('sales_office_bulk_action_batches')->where('organization_id', $organizationId)->where('id', $batchId)->first();
        if ($batch === null) {
            abort(404);
        }
        $rows = DB::table('sales_office_bulk_action_results')->where('organization_id', $organizationId)->where('batch_id', $batchId)->orderBy('created_at')->get();

        return [
            'batch_id' => (string) $batch->id, 'subject_type' => (string) $batch->subject_type,
            'segment_id' => (string) $batch->segment_id, 'action' => (string) $batch->action,
            'total_count' => (int) $batch->total_count, 'success_count' => (int) $batch->success_count,
            'status' => (string) $batch->status, 'processed_count' => (int) $batch->next_offset,
            'remaining_count' => max(0, (int) $batch->total_count - (int) $batch->next_offset),
            'can_resume' => in_array((string) $batch->status, ['paused', 'running'], true) && (int) $batch->next_offset < (int) $batch->total_count,
            'stop_requested' => $batch->stop_requested_at !== null,
            'failure_count' => (int) $batch->failure_count,
            'conflict_count' => (int) ($batch->conflict_count ?? 0),
            'denied_count' => (int) ($batch->denied_count ?? 0),
            'executed_at' => CarbonImmutable::parse($batch->executed_at)->utc()->toIso8601String(),
            'results' => $rows->map(static fn ($row): array => [
                'record_id' => (string) $row->record_id, 'status' => (string) $row->status,
                'reason' => $row->reason, 'effect' => $row->effect === null ? null : json_decode((string) $row->effect, true, 512, JSON_THROW_ON_ERROR),
            ])->all(),
        ];
    }
}
