<?php

namespace App\Modules\SalesCrm;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

final class SalesOfficeSegmentBulkActionController
{
    public function __construct(private readonly SalesOfficeSegmentBulkActionService $actions) {}

    public function preview(Request $request, string $segmentId): JsonResponse
    {
        $input = Validator::make($request->all(), [
            'action' => ['required', 'in:create_follow_up_task,assign_lead_owner,assign_student_owner,assign_student_record_owner,transition_lead_status,transition_course_stage,cancel_course,restore_course,interrupt_course,resume_course'],
            'subject_type' => ['required', 'in:lead,student'],
            'title' => ['required_if:action,create_follow_up_task', 'string', 'min:1', 'max:160'],
            'due_at' => ['required_if:action,create_follow_up_task', 'date'],
            'priority' => ['sometimes', 'integer', 'between:1,3'],
            'assigned_membership_id' => ['required_if:action,assign_lead_owner,assign_student_owner,assign_student_record_owner', 'nullable', 'uuid'],
            'target_status' => ['required_if:action,transition_lead_status', 'in:contacted,qualified,offer_sent,lost,withdrawn,new'],
            'reason_code' => ['sometimes', 'nullable', 'string', 'max:64'],
            'target_stage' => ['required_if:action,transition_course_stage', 'in:unassigned,theory,practice,documentation,word_exam,supplementary_training,training_completed'],
            'reason' => ['required_if:action,cancel_course,interrupt_course,resume_course', 'nullable', 'string', 'max:500'],
            'selection_page' => ['sometimes', 'integer', 'min:1'],
            'selection_mode' => ['sometimes', 'string', 'in:current_page,selected,all_segment'],
            'selection_per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'selection_ids' => ['required_if:selection_mode,selected', 'array', 'min:1', 'max:50', 'list'],
            'selection_ids.*' => ['required', 'uuid', 'distinct'],
        ])->validate();
        $subject = $input['subject_type'];
        unset($input['subject_type']);

        $selectionIds = isset($input['selection_ids']) && is_array($input['selection_ids'])
            ? array_values(array_map(static fn (mixed $id): string => (string) $id, $input['selection_ids']))
            : null;

        return response()->json($this->actions->preview($this->sessionId($request), $segmentId, $input['action'], ['subject_type' => $subject, ...$input], (string) $request->attributes->get('request_id'), (int) ($input['selection_page'] ?? 1), (int) ($input['selection_per_page'] ?? 50), $selectionIds))
            ->header('Cache-Control', 'private, no-store');
    }

    public function execute(Request $request, string $segmentId): JsonResponse
    {
        $idempotencyKey = $request->header('Idempotency-Key');
        Validator::make(['idempotency_key' => $idempotencyKey], ['idempotency_key' => ['required', 'uuid']])->validate();
        $input = Validator::make($request->all(), [
            'preview_token' => ['required', 'string', 'max:20000'],
            'confirm_count' => ['required', 'integer', 'min:1'],
            'title' => ['sometimes', 'string', 'min:1', 'max:160'],
            'due_at' => ['sometimes', 'date'],
            'priority' => ['sometimes', 'integer', 'between:1,3'],
            'assigned_membership_id' => ['sometimes', 'nullable', 'uuid'],
            'target_status' => ['sometimes', 'string', 'in:contacted,qualified,offer_sent,lost,withdrawn,new'],
            'reason_code' => ['sometimes', 'nullable', 'string', 'max:64'],
            'target_stage' => ['sometimes', 'string', 'in:unassigned,theory,practice,documentation,word_exam,supplementary_training,training_completed'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ])->validate();

        return response()->json($this->actions->execute($this->sessionId($request), $segmentId, $input['preview_token'], (int) $input['confirm_count'], $input, (string) $idempotencyKey, (string) $request->attributes->get('request_id')))
            ->header('Cache-Control', 'private, no-store');
    }

    public function pause(Request $request, string $batchId): JsonResponse
    {
        return response()->json($this->actions->pauseForActor($this->sessionId($request), $batchId))
            ->header('Cache-Control', 'private, no-store');
    }

    public function resume(Request $request, string $batchId): JsonResponse
    {
        return response()->json($this->actions->resumeForActor($this->sessionId($request), $batchId, (string) $request->attributes->get('request_id')))
            ->header('Cache-Control', 'private, no-store');
    }

    public function report(Request $request, string $batchId): JsonResponse
    {
        return response()->json($this->actions->reportForActor($this->sessionId($request), $batchId))
            ->header('Cache-Control', 'private, no-store');
    }

    private function sessionId(Request $request): string
    {
        $sessionId = $request->session()->get('auth_session_id');
        if (! is_string($sessionId) || $sessionId === '') {
            throw new AuthenticationException('Authenticated application session required.');
        }

        return $sessionId;
    }
}
