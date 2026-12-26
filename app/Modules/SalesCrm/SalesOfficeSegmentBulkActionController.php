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
            'action' => ['required', 'in:create_follow_up_task'],
            'subject_type' => ['required', 'in:lead,student'],
            'title' => ['required', 'string', 'min:1', 'max:160'],
            'due_at' => ['required', 'date'],
            'priority' => ['sometimes', 'integer', 'between:1,3'],
            'assigned_membership_id' => ['sometimes', 'nullable', 'uuid'],
            'selection_page' => ['sometimes', 'integer', 'min:1'],
            'selection_per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ])->validate();
        $subject = $input['subject_type'];
        unset($input['subject_type']);

        return response()->json($this->actions->preview($this->sessionId($request), $segmentId, $input['action'], ['subject_type' => $subject, ...$input], (string) $request->attributes->get('request_id'), (int) ($input['selection_page'] ?? 1), (int) ($input['selection_per_page'] ?? 50)))
            ->header('Cache-Control', 'private, no-store');
    }

    public function execute(Request $request, string $segmentId): JsonResponse
    {
        $idempotencyKey = $request->header('Idempotency-Key');
        Validator::make(['idempotency_key' => $idempotencyKey], ['idempotency_key' => ['required', 'uuid']])->validate();
        $input = Validator::make($request->all(), [
            'preview_token' => ['required', 'string', 'max:20000'],
            'confirm_count' => ['required', 'integer', 'min:1', 'max:50'],
            'title' => ['required', 'string', 'min:1', 'max:160'],
            'due_at' => ['required', 'date'],
            'priority' => ['sometimes', 'integer', 'between:1,3'],
            'assigned_membership_id' => ['sometimes', 'nullable', 'uuid'],
        ])->validate();

        return response()->json($this->actions->execute($this->sessionId($request), $segmentId, $input['preview_token'], (int) $input['confirm_count'], $input, (string) $idempotencyKey, (string) $request->attributes->get('request_id')))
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
