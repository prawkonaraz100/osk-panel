<?php

namespace App\Modules\OwnerCockpit;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class OwnerCockpitController
{
    public function __construct(private readonly OwnerCockpitService $cockpit) {}

    public function show(Request $request): JsonResponse
    {
        $input = $request->validate([
            'from' => ['sometimes', 'required_with:to', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
            'domain' => ['sometimes', 'in:sales,finance,capacity,training_outcomes,receivables,formal_document_freshness,course_costs'],
        ]);
        if (isset($input['from'], $input['to'])
            && (new \DateTimeImmutable($input['to']))->diff(new \DateTimeImmutable($input['from']))->days > 365) {
            throw ValidationException::withMessages(['to' => ['The selected period cannot exceed 366 calendar days.']]);
        }

        $sessionId = $request->session()->get('auth_session_id');
        if (! is_string($sessionId) || $sessionId === '') {
            throw new AuthenticationException('Authenticated application session required.');
        }

        return response()->json($this->cockpit->report($sessionId, $input['from'] ?? null, $input['to'] ?? null, $input['domain'] ?? null))
            ->header('Cache-Control', 'private, no-store');
    }
}
