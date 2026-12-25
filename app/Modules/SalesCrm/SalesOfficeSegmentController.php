<?php

namespace App\Modules\SalesCrm;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

final class SalesOfficeSegmentController
{
    public function __construct(private readonly SalesOfficeSegmentService $segments) {}

    public function index(Request $request): JsonResponse
    {
        $sessionId = $request->session()->get('auth_session_id');
        if (! is_string($sessionId) || $sessionId === '') {
            throw new AuthenticationException('Authenticated application session required.');
        }
        $input = Validator::make($request->query(), [
            'subject_type' => ['required', 'in:lead,student'],
            'filters' => ['sometimes', 'array'],
        ])->validate();

        $filters = $this->segments->validateFilters($input['subject_type'], $input['filters'] ?? []);

        return response()->json($this->segments->list($sessionId, $input['subject_type'], $filters))
            ->header('Cache-Control', 'private, no-store');
    }
}
