<?php

namespace App\Modules\SalesCrm;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

final class SalesStudentAttentionQueueController
{
    public function __construct(private readonly SalesStudentAttentionQueueService $queue) {}

    public function index(Request $request): JsonResponse
    {
        $input = Validator::make($request->query(), [
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'kind' => ['sometimes', 'string', 'in:all,no_progress,documents,needs_schedule,unfinished_sessions'],
        ])->validate();

        return response()->json($this->queue->list(
            $this->sessionId($request),
            (int) ($input['page'] ?? 1),
            (int) ($input['per_page'] ?? 20),
            (string) ($input['kind'] ?? 'all'),
        ))->header('Cache-Control', 'private, no-store');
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
