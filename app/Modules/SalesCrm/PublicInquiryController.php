<?php

namespace App\Modules\SalesCrm;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class PublicInquiryController
{
    public function __construct(private readonly PublicInquiryService $inquiries) {}

    public function submit(Request $request): JsonResponse
    {
        $publicToken = trim((string) $request->header('X-Public-Inquiry-Token'));
        if (! preg_match('/^[A-Za-z0-9]{48}$/', $publicToken)) {
            throw ValidationException::withMessages(['X-Public-Inquiry-Token' => ['Wymagany jest prawidłowy token formularza.']]);
        }

        $validator = Validator::make($request->all(), [
            'first_name' => ['required', 'string', 'min:1', 'max:80', 'not_regex:/^\\s*$/u'],
            'last_name' => ['required', 'string', 'min:1', 'max:80', 'not_regex:/^\\s*$/u'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'email' => ['sometimes', 'nullable', 'email', 'max:254'],
            'message' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'consent' => ['required', 'accepted'],
        ]);
        $validator->after(function ($validator) use ($request): void {
            if (trim((string) $request->input('phone', '')) === '' && trim((string) $request->input('email', '')) === '') {
                $validator->errors()->add('phone', 'Podaj numer telefonu lub adres e-mail.');
            }
        });
        $input = $validator->validate();
        $key = trim((string) $request->header('Idempotency-Key'));
        if (strlen($key) < 16 || strlen($key) > 128) {
            throw ValidationException::withMessages(['Idempotency-Key' => ['Wymagany jest klucz idempotencji o długości 16–128 znaków.']]);
        }
        $result = $this->inquiries->submit($publicToken, $input, $key, $this->requestId($request));

        return response()->json(['data' => $result], 202)
            ->header('Cache-Control', 'no-store')
            ->header('X-Request-Id', $this->requestId($request));
    }

    public function settings(Request $request): JsonResponse
    {
        return response()->json($this->inquiries->settings($this->sessionId($request)))->header('Cache-Control', 'private, no-store');
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $input = Validator::make($request->all(), [
            'enabled' => ['required', 'boolean'],
            'rotate_token' => ['sometimes', 'boolean'],
        ])->validate();

        return response()->json($this->inquiries->updateSettings(
            $this->sessionId($request), (bool) $input['enabled'], (bool) ($input['rotate_token'] ?? false),
        ))->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $request): JsonResponse
    {
        $input = Validator::make($request->query(), [
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ])->validate();

        return response()->json($this->inquiries->index(
            $this->sessionId($request), (int) ($input['page'] ?? 1), (int) ($input['per_page'] ?? 20),
        ))->header('Cache-Control', 'private, no-store');
    }

    public function approve(Request $request, string $inquiryId): JsonResponse
    {
        return response()->json($this->inquiries->approve(
            $this->sessionId($request), $inquiryId, $this->requestId($request),
        ))->header('Cache-Control', 'private, no-store');
    }

    public function reject(Request $request, string $inquiryId): JsonResponse
    {
        $input = Validator::make($request->all(), [
            'reason' => ['required', 'string', 'min:1', 'max:200', 'not_regex:/^\\s*$/u'],
        ])->validate();

        return response()->json($this->inquiries->reject(
            $this->sessionId($request), $inquiryId, $input['reason'], $this->requestId($request),
        ))->header('Cache-Control', 'private, no-store');
    }

    private function sessionId(Request $request): string
    {
        $sessionId = $request->session()->get('auth_session_id');
        if (! is_string($sessionId) || $sessionId === '') {
            throw new AuthenticationException;
        }

        return $sessionId;
    }

    private function requestId(Request $request): string
    {
        $requestId = $request->attributes->get('request_id');

        return is_string($requestId) && $requestId !== '' ? $requestId : (string) Str::uuid7();
    }
}
