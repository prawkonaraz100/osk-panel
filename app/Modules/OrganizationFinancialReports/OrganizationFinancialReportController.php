<?php

namespace App\Modules\OrganizationFinancialReports;

use DateTimeImmutable;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class OrganizationFinancialReportController
{
    public function __construct(private readonly OrganizationFinancialReportService $reports) {}

    public function showCourseExpenses(Request $request, string $courseEnrollmentId): JsonResponse
    {
        $input = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        if ((new \\DateTimeImmutable($input['to']))->diff(new \\DateTimeImmutable($input['from']))->days > 730) {
            throw ValidationException::withMessages(['to' => ['Report period cannot exceed 731 calendar days.']]);
        }
        $sessionId = $request->session()->get('auth_session_id');
        if (! is_string($sessionId) || $sessionId === '') {
            throw new AuthenticationException('Authenticated application session required.');
        }

        return response()->json($this->reports->courseExpenses($sessionId, $courseEnrollmentId, $input['from'], $input['to']))
            ->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request): JsonResponse
    {
        $input = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        if ((new \DateTimeImmutable($input['to']))->diff(new \DateTimeImmutable($input['from']))->days > 730) {
            throw ValidationException::withMessages(['to' => ['Report period cannot exceed 731 calendar days.']]);
        }

        $sessionId = $request->session()->get('auth_session_id');
        if (! is_string($sessionId) || $sessionId === '') {
            throw new AuthenticationException('Authenticated application session required.');
        }

        return response()->json($this->reports->report($sessionId, $input['from'], $input['to']))
            ->header('Cache-Control', 'private, no-store');
    }
}
