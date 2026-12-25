<?php

namespace App\Modules\SalesCrm;

use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\ResourcesCore\ResourceIdempotency;
use App\Modules\StudentsCourses\StudentCourseScopeAuthorizer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class SalesLeadController
{
    public function __construct(
        private readonly TenantAuthorizer $tenantAuthorizer,
        private readonly ResourceIdempotency $idempotency,
        private readonly SalesLeadService $leads,
    ) {}

    public function report(Request $request, SalesReportService $report): JsonResponse
    {
        return response()->json($report->summary($this->sessionId($request)))->header('Cache-Control', 'no-store');
    }

    public function members(Request $request): JsonResponse
    {
        $sessionId = $this->sessionId($request);
        $actor = $this->tenantAuthorizer->activeMembershipForSession($sessionId);
        $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $actor['organization_id'], 'sales_leads.view');
        try {
            $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $actor['organization_id'], 'sales_leads.assign');
        } catch (AuthorizationException) {
            $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $actor['organization_id'], 'sales_lead_tasks.manage');
        }

        $members = DB::table('organization_memberships as m')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.organization_id', $actor['organization_id'])
            ->where('m.status', 'active')
            ->orderBy('m.id')
            ->get(['m.id', 'u.first_name', 'u.last_name'])
            ->map(static fn ($row): array => ['id' => (string) $row->id, 'label' => trim($row->first_name.' '.$row->last_name)]);

        return response()->json(['data' => $members]);
    }

    public function index(Request $request): JsonResponse
    {
        if ($request->has('contact_queue')) {
            Validator::make($request->query(), [
                'contact_queue' => ['required', 'string', 'in:all,today,overdue,upcoming,day,unplanned,needs_schedule'],
                'queue_scope' => ['sometimes', 'string', 'in:team,mine,unassigned'],
                'queue_date' => ['required_if:contact_queue,day', 'date_format:Y-m-d', 'prohibited_unless:contact_queue,day,upcoming'],
                'assigned_membership_id' => ['sometimes', 'uuid', 'prohibited_if:queue_scope,mine,unassigned'],
            ])->validate();

            $sessionId = $this->sessionId($request);
            if ($request->query('contact_queue') === 'needs_schedule') {
                return response()->json($this->leads->firstLessonQueue(
                    $sessionId,
                    (string) $request->query('queue_scope', 'team'),
                    $this->nullableQuery($request, 'assigned_membership_id'),
                    max(1, (int) $request->query('page', 1)),
                    min(100, max(1, (int) $request->query('per_page', 25))),
                ))->header('Cache-Control', 'private, no-store');
            }

            return response()->json($this->leads->contactQueue(
                $sessionId,
                (string) $request->query('contact_queue'),
                (string) $request->query('queue_scope', 'team'),
                $this->nullableQuery($request, 'queue_date'),
                $this->nullableQuery($request, 'assigned_membership_id'),
                max(1, (int) $request->query('page', 1)),
                min(100, max(1, (int) $request->query('per_page', 25))),
            ))->header('Cache-Control', 'private, no-store');
        }

        $statuses = $request->query('status', []);
        if (is_string($statuses)) {
            $statuses = [$statuses];
        }
        Validator::make(['status' => $statuses], [
            'status' => ['array', 'max:7'],
            'status.*' => ['string', 'distinct', 'in:new,contacted,qualified,offer_sent,enrolled,lost,withdrawn'],
        ])->validate();

        $assigned = $request->query('assigned_membership_id');
        Validator::make(['source_code' => $request->query('source_code')], [
            'source_code' => ['sometimes', 'nullable', 'string', 'max:40'],
        ])->validate();
        Validator::make(['requested_category_id' => $request->query('requested_category_id')], [
            'requested_category_id' => ['sometimes', 'nullable', 'uuid'],
        ])->validate();
        Validator::make(['preferred_contact_channel' => $request->query('preferred_contact_channel')], [
            'preferred_contact_channel' => ['sometimes', 'nullable', 'string', 'in:phone,email,sms'],
        ])->validate();
        $requestedCategoryId = $this->nullableQuery($request, 'requested_category_id');
        $preferredContactChannel = $this->nullableQuery($request, 'preferred_contact_channel');
        $overdue = $request->query('overdue');
        if ($overdue !== null && ! in_array($overdue, [true, false, 0, 1, '0', '1', 'true', 'false'], true)) {
            throw ValidationException::withMessages(['overdue' => ['Overdue must be a boolean.']]);
        }

        $dateFilters = [
            'created_from' => $this->nullableQuery($request, 'created_from'),
            'created_to' => $this->nullableQuery($request, 'created_to'),
        ];
        $dateValidator = Validator::make($dateFilters, [
            'created_from' => ['nullable', 'date_format:Y-m-d'],
            'created_to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $dateValidator->after(function ($validator) use ($dateFilters): void {
            $from = $dateFilters['created_from'];
            $to = $dateFilters['created_to'];
            if (is_string($from) && is_string($to)
                && preg_match('/\\A\\d{4}-\\d{2}-\\d{2}\\z/', $from) === 1
                && preg_match('/\\A\\d{4}-\\d{2}-\\d{2}\\z/', $to) === 1
                && $to < $from) {
                $validator->errors()->add('created_to', 'The end date must be on or after the start date.');
            }
        });
        $dateFilters = $dateValidator->validate();

        return response()->json($this->leads->list(
            $this->sessionId($request),
            max(1, (int) $request->query('page', 1)),
            min(100, max(1, (int) $request->query('per_page', 25))),
            $this->nullableQuery($request, 'q'),
            array_values($statuses),
            is_string($assigned) && Str::isUuid($assigned) ? $assigned : null,
            $overdue === null ? null : filter_var($overdue, FILTER_VALIDATE_BOOL),
            $this->nullableQuery($request, 'sort'),
            (string) $request->query('direction', 'desc'),
            $this->nullableQuery($request, 'source_code'),
            $dateFilters['created_from'],
            $dateFilters['created_to'],
            $requestedCategoryId,
            $preferredContactChannel,
        ));
    }

    public function store(Request $request): JsonResponse
    {
        $input = $this->validated($request, $this->rules(true));
        $sessionId = $this->sessionId($request);
        $organizationId = $this->tenantAuthorizer->activeMembershipForSession($sessionId)['organization_id'];
        $input = $this->normalizeOrganizationDateTimes($input, $organizationId, ['next_follow_up_at']);
        // A completed request skips the service callback, so authorize replays here too.
        $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.view');
        $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.create');
        if (($input['assigned_membership_id'] ?? null) !== null) {
            $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.assign');
        }
        $result = $this->idempotency->execute(
            $organizationId,
            'sales_leads.create',
            $this->idempotencyKey($request),
            $input,
            function () use ($sessionId, $input, $request): array {
                $body = $this->leads->create($sessionId, $input, $this->requestId($request));

                return ['status' => 201, 'resource_type' => 'sales_lead', 'resource_id' => (string) $body['id'], 'body' => $body];
            },
        );

        return response()->json($result['body'], $result['status'])
            ->header('ETag', $this->leads->etag($result['body']));
    }

    public function show(Request $request, string $leadId): JsonResponse
    {
        $activityPage = max(1, (int) $request->query('activity_page', 1));
        $activityPerPage = min(100, max(1, (int) $request->query('activity_per_page', 100)));
        $body = $this->leads->get($this->sessionId($request), $leadId, $activityPage, $activityPerPage);

        return response()->json($body)->header('ETag', $this->leads->etag($body));
    }

    public function update(Request $request, string $leadId): JsonResponse
    {
        $sessionId = $this->sessionId($request);
        $organizationId = $this->tenantAuthorizer->activeMembershipForSession($sessionId)['organization_id'];
        $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.view');
        $input = $this->validated($request, array_diff_key($this->rules(false), ['assigned_membership_id' => true]));
        $input = $this->normalizeOrganizationDateTimes($input, $organizationId, ['next_follow_up_at']);
        $body = $this->leads->update(
            $sessionId,
            $leadId,
            $input,
            $this->requestId($request),
            $request->header('If-Match'),
        );

        return response()->json($body)->header('ETag', $this->leads->etag($body));
    }

    public function transition(Request $request, string $leadId): JsonResponse
    {
        $input = $this->validated($request, [
            'target_status' => ['required', 'in:contacted,qualified,offer_sent,lost,withdrawn,new'],
            'reason_code' => ['sometimes', 'nullable', 'string', 'max:40'],
        ]);
        $sessionId = $this->sessionId($request);
        $organizationId = $this->tenantAuthorizer->activeMembershipForSession($sessionId)['organization_id'];
        $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.view');
        $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.transition');
        $result = $this->idempotency->execute(
            $organizationId,
            'sales_leads.transition',
            $this->idempotencyKey($request),
            ['lead_id' => $leadId, ...$input],
            function () use ($sessionId, $leadId, $input, $request): array {
                $body = $this->leads->transition(
                    $sessionId,
                    $leadId,
                    $input['target_status'],
                    $input['reason_code'] ?? null,
                    $this->requestId($request),
                    $request->header('If-Match'),
                );

                return ['status' => 200, 'resource_type' => 'sales_lead', 'resource_id' => $leadId, 'body' => $body];
            },
        );

        return response()->json($result['body'])->header('ETag', $this->leads->etag($result['body']));
    }

    public function convert(Request $request, string $leadId): JsonResponse
    {
        $input = $this->validated($request, [
            'mode' => ['required', 'in:create_student,attach_existing_student'],
            'student_id' => ['required_if:mode,attach_existing_student', 'prohibited_if:mode,create_student', 'uuid'],
            'confirm_duplicate' => ['sometimes', 'boolean'],
            'confirmed_category_id' => ['sometimes', 'nullable', 'uuid'],
            'create_course' => ['prohibited'],
            'course' => ['prohibited'],
        ]);
        $sessionId = $this->sessionId($request);
        $organizationId = $this->tenantAuthorizer->activeMembershipForSession($sessionId)['organization_id'];
        $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.convert');
        $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.view');
        if ($input['mode'] === 'create_student') {
            $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $organizationId, 'students.create');
        } else {
            $scope = app(StudentCourseScopeAuthorizer::class);
            $scope->requireStudentTarget($sessionId, 'students.view', $input['student_id']);
            $scope->requireStudentTarget($sessionId, 'students.edit', $input['student_id']);
        }
        $result = $this->idempotency->execute(
            $organizationId,
            'sales_leads.convert',
            $this->idempotencyKey($request),
            ['lead_id' => $leadId, 'if_match' => $request->header('If-Match'), ...$input],
            function () use ($sessionId, $leadId, $input, $request): array {
                $body = $this->leads->convert($sessionId, $leadId, $input['mode'], $input['student_id'] ?? null, (bool) ($input['confirm_duplicate'] ?? false), $this->requestId($request), $request->header('If-Match'), $input['confirmed_category_id'] ?? null);

                return ['status' => 200, 'resource_type' => 'sales_lead', 'resource_id' => $leadId, 'body' => $body];
            },
        );

        return response()->json($result['body'])->header('ETag', $this->leads->etag($result['body']));
    }

    public function duplicateCandidates(Request $request, string $leadId): JsonResponse
    {
        return response()->json(['data' => $this->leads->duplicateCandidates($this->sessionId($request), $leadId)]);
    }

    public function assign(Request $request, string $leadId): JsonResponse
    {
        $input = $this->validated($request, ['assigned_membership_id' => ['required', 'uuid']]);
        $sessionId = $this->sessionId($request);
        $organizationId = $this->tenantAuthorizer->activeMembershipForSession($sessionId)['organization_id'];
        $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.view');
        $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_leads.assign');
        $result = $this->idempotency->execute(
            $organizationId,
            'sales_leads.assign',
            $this->idempotencyKey($request),
            ['lead_id' => $leadId, ...$input],
            function () use ($sessionId, $leadId, $input, $request): array {
                $body = $this->leads->assign($sessionId, $leadId, $input['assigned_membership_id'], $this->requestId($request), $request->header('If-Match'));

                return ['status' => 200, 'resource_type' => 'sales_lead', 'resource_id' => $leadId, 'body' => $body];
            },
        );

        return response()->json($result['body'])->header('ETag', $this->leads->etag($result['body']));
    }

    public function contacts(Request $request, string $leadId): JsonResponse
    {
        $input = $this->validated($request, ['page' => ['sometimes', 'integer', 'min:1', 'max:1000000']]);

        return response()->json($this->leads->contacts($this->sessionId($request), $leadId, (int) ($input['page'] ?? 1)))
            ->header('Cache-Control', 'private, no-store');
    }

    public function recordContact(Request $request, string $leadId): JsonResponse
    {
        $instant = 'regex:/T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D';
        $input = $this->validated($request, [
            'occurred_at' => ['required', 'string', 'date', $instant, 'before_or_equal:now'],
            'channel' => ['required', 'string', 'in:phone,email,sms,office,other'],
            'direction' => ['required', 'string', 'in:inbound,outbound'],
            'outcome' => ['required', 'string', 'in:reached,no_answer,message_left,declined,attempted'],
            'follow_up_at' => ['nullable', 'string', 'date', $instant, 'after:occurred_at'],
            'schedule' => ['required', 'boolean'],
            'corrects_id' => ['nullable', 'uuid', 'required_with:correction_reason'],
            'correction_reason' => ['nullable', 'string', 'required_with:corrects_id', 'in:time,classification,follow_up,multiple'],
        ]);
        $session = $this->sessionId($request);
        $actor = $this->tenantAuthorizer->activeMembershipForSession($session);
        foreach (['sales_leads.view', 'sales_leads.edit'] as $permission) {
            $this->tenantAuthorizer->requireOrganizationPermission($session, $actor['organization_id'], $permission);
        }
        $tag = $request->header('If-Match');
        $result = $this->idempotency->execute(
            $actor['organization_id'],
            'sales_leads.record_contact',
            $this->idempotencyKey($request),
            ['lead_id' => $leadId, 'actor' => $actor['id'], 'version' => $tag, ...$input],
            function () use ($session, $actor, $leadId, $input, $request, $tag): array {
                $body = $this->leads->recordContact($session, $actor['id'], $leadId, $input, $this->requestId($request), $tag);

                return ['status' => 200, 'resource_type' => 'sales_lead', 'resource_id' => $leadId, 'body' => $body];
            },
        );

        return response()->json($result['body'])->header('ETag', $this->leads->etag($result['body']));
    }

    public function officeTasksIndex(Request $request): JsonResponse
    {
        $input = $this->validated($request, [
            'period' => ['sometimes', 'in:overdue,today,upcoming,all'],
            'scope' => ['sometimes', 'in:team,mine,unassigned'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);
        $data = $this->leads->officeTasks(
            $this->sessionId($request), $input['period'] ?? 'all', $input['scope'] ?? 'team',
            (int) ($input['page'] ?? 1), (int) ($input['per_page'] ?? 20),
        );

        return response()->json($data)->header('Cache-Control', 'no-store');
    }

    public function officeTasksStore(Request $request): JsonResponse
    {
        $input = $this->validated($request, [
            'sales_lead_id' => ['nullable', 'uuid', 'required_without:student_id'],
            'student_id' => ['nullable', 'uuid', 'required_without:sales_lead_id'],
            'title' => ['required', 'string', 'min:1', 'max:160'],
            'due_at' => ['required', 'date'],
            'priority' => ['sometimes', 'integer', 'between:1,3'],
            'assigned_membership_id' => ['nullable', 'uuid'],
        ]);
        $sessionId = $this->sessionId($request);
        $organizationId = $this->tenantAuthorizer->activeMembershipForSession($sessionId)['organization_id'];
        $input = $this->normalizeOrganizationDateTimes($input, $organizationId, ['due_at']);
        $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_lead_tasks.view');
        $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_lead_tasks.manage');
        $result = $this->idempotency->execute(
            $organizationId, 'sales_lead_tasks.create', $this->idempotencyKey($request), $input,
            function () use ($sessionId, $input, $request): array {
                $body = $this->leads->createOfficeTask($sessionId, $input, $this->requestId($request));

                return ['status' => 201, 'resource_type' => 'sales_lead_task', 'resource_id' => (string) $body['id'], 'body' => $body];
            },
        );

        return response()->json($result['body'], $result['status'])->header('ETag', $this->leads->etag($result['body']));
    }

    public function officeTaskAction(Request $request, string $taskId): JsonResponse
    {
        $input = $this->validated($request, [
            'action' => ['required', 'in:complete,snooze,cancel'],
            'expected_version' => ['required', 'integer', 'min:1'],
            'due_at' => ['required_if:action,snooze', 'nullable', 'date'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:240'],
        ]);
        $sessionId = $this->sessionId($request);
        $organizationId = $this->tenantAuthorizer->activeMembershipForSession($sessionId)['organization_id'];
        if (($input['action'] ?? null) === 'snooze') {
            $input = $this->normalizeOrganizationDateTimes($input, $organizationId, ['due_at']);
        }
        $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_lead_tasks.view');
        $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_lead_tasks.manage');
        $result = $this->idempotency->execute(
            $organizationId, 'sales_lead_tasks.'.$input['action'], $this->idempotencyKey($request),
            ['task_id' => $taskId, ...$input],
            function () use ($sessionId, $taskId, $input, $request): array {
                $body = $this->leads->mutateOfficeTask($sessionId, $taskId, $input, $this->requestId($request));

                return ['status' => 200, 'resource_type' => 'sales_lead_task', 'resource_id' => $taskId, 'body' => $body];
            },
        );

        return response()->json($result['body'])->header('ETag', $this->leads->etag($result['body']));
    }

    public function officeTaskHistory(Request $request, string $taskId): JsonResponse
    {
        return response()->json(['data' => $this->leads->officeTaskHistory($this->sessionId($request), $taskId)]);
    }

    public function tasksIndex(Request $request, string $leadId): JsonResponse
    {
        return response()->json(['data' => $this->leads->listTasks($this->sessionId($request), $leadId)]);
    }

    public function tasksStore(Request $request, string $leadId): JsonResponse
    {
        $isTaskStatusCommand = $request->has('action');
        $input = $this->validated($request, $isTaskStatusCommand ? [
            'action' => ['required', 'in:complete,cancel'],
            'task_id' => ['required', 'uuid'],
            'expected_version' => ['required', 'integer', 'min:1'],
        ] : [
            'title' => ['required', 'string', 'min:1', 'max:160'],
            'due_at' => ['required', 'date'],
            'assigned_membership_id' => ['required', 'uuid'],
            'priority' => ['sometimes', 'integer', 'between:1,3'],
        ]);
        $sessionId = $this->sessionId($request);
        $organizationId = $this->tenantAuthorizer->activeMembershipForSession($sessionId)['organization_id'];
        if (! $isTaskStatusCommand) {
            $input = $this->normalizeOrganizationDateTimes($input, $organizationId, ['due_at']);
        }
        $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_lead_tasks.view');
        $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_lead_tasks.manage');
        $result = $this->idempotency->execute(
            $organizationId,
            $isTaskStatusCommand ? 'sales_lead_tasks.'.$input['action'] : 'sales_lead_tasks.create',
            $this->idempotencyKey($request),
            ['lead_id' => $leadId, ...$input],
            function () use ($sessionId, $leadId, $input, $request, $isTaskStatusCommand): array {
                if ($isTaskStatusCommand) {
                    $status = $input['action'] === 'complete' ? 'completed' : 'cancelled';
                    $taskId = $input['task_id'];
                    $body = $this->leads->changeTaskStatus(
                        $sessionId,
                        $leadId,
                        $taskId,
                        $status,
                        $this->requestId($request),
                        '"v'.(int) $input['expected_version'].'"',
                    );

                    return ['status' => 200, 'resource_type' => 'sales_lead_task', 'resource_id' => $taskId, 'body' => $body];
                }
                $body = $this->leads->createTask($sessionId, $leadId, $input, $this->requestId($request));

                return ['status' => 201, 'resource_type' => 'sales_lead_task', 'resource_id' => (string) $body['id'], 'body' => $body];
            },
        );

        return response()->json($result['body'], $result['status'])->header('ETag', $this->leads->etag($result['body']));
    }

    public function bulkCompleteTasks(Request $request): JsonResponse
    {
        /** @var array{tasks:list<array{id:string,expected_version:int}>} $input */
        $input = $this->validated($request, [
            'tasks' => ['required', 'array', 'min:2', 'max:20'],
            'tasks.*' => ['required', 'array:id,expected_version'],
            'tasks.*.id' => ['required', 'uuid', 'distinct'],
            'tasks.*.expected_version' => ['required', 'integer', 'min:1'],
        ]);
        $sessionId = $this->sessionId($request);
        $organizationId = $this->tenantAuthorizer->activeMembershipForSession($sessionId)['organization_id'];
        $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_lead_tasks.view');
        $this->tenantAuthorizer->requireOrganizationPermission($sessionId, $organizationId, 'sales_lead_tasks.manage');

        $selection = $input['tasks'];
        usort($selection, static fn (array $left, array $right): int => strcmp($left['id'], $right['id']));
        $result = $this->idempotency->execute(
            $organizationId,
            'sales_lead_tasks.bulk_complete',
            $this->idempotencyKey($request),
            ['tasks' => $selection],
            function () use ($sessionId, $selection, $request): array {
                $body = $this->leads->bulkCompleteTasks($sessionId, $selection, $this->requestId($request));

                return [
                    'status' => 200,
                    'resource_type' => 'sales_lead_tasks_batch',
                    'resource_id' => hash('sha256', implode(',', array_column($selection, 'id'))),
                    'body' => $body,
                ];
            },
        );

        return response()->json($result['body'], $result['status'])->header('Cache-Control', 'no-store');
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    private function normalizeOrganizationDateTimes(array $input, string $organizationId, array $fields): array
    {
        $timezone = (string) DB::table('organizations')->where('id', $organizationId)->value('timezone');
        foreach ($fields as $field) {
            if (array_key_exists($field, $input) && (is_string($input[$field]) || $input[$field] === null)) {
                $input[$field] = OrganizationLocalDateTime::toUtc($input[$field], $timezone);
            }
        }

        return $input;
    }

    /** @return array<string,array<int,string>> */
    private function rules(bool $create): array
    {
        $required = $create ? 'required' : 'sometimes';

        return [
            'first_name' => [$required, 'string', 'min:1', 'max:100'],
            'last_name' => [$required, 'string', 'min:1', 'max:100'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'email' => ['sometimes', 'nullable', 'email', 'max:254'],
            'preferred_contact_channel' => ['sometimes', 'nullable', 'in:phone,email,sms'],
            'requested_category_id' => ['sometimes', 'nullable', 'uuid'],
            'preferred_location_id' => ['sometimes', 'nullable', 'uuid'],
            'source_code' => ['sometimes', 'nullable', 'string', 'max:40'],
            'assigned_membership_id' => ['sometimes', 'nullable', 'uuid'],
            'next_follow_up_at' => ['sometimes', 'nullable', 'date'],
        ];
    }

    /**
     * @param  array<string, array<int, string>>  $rules
     * @return array<string, mixed>
     */
    private function validated(Request $request, array $rules): array
    {
        return Validator::make($request->all(), $rules)->validate();
    }

    private function sessionId(Request $request): string
    {
        $sessionId = $request->session()->get('auth_session_id');
        if (! is_string($sessionId) || $sessionId === '') {
            throw new AuthenticationException('Authenticated application session required.');
        }

        return $sessionId;
    }

    private function idempotencyKey(Request $request): string
    {
        $key = trim((string) $request->header('Idempotency-Key'));
        if ($key === '' || ! Str::isUuid($key)) {
            throw ValidationException::withMessages(['Idempotency-Key' => ['A UUID Idempotency-Key header is required.']]);
        }

        return $key;
    }

    private function requestId(Request $request): string
    {
        return (string) $request->attributes->get('request_id');
    }

    private function nullableQuery(Request $request, string $key): ?string
    {
        $value = $request->query($key);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
