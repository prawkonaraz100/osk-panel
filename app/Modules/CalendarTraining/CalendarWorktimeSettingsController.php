<?php

namespace App\Modules\CalendarTraining;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class CalendarWorktimeSettingsController
{
    public function __construct(private readonly CalendarWorktimeSettingsService $settings) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json($this->settings->get($this->sessionId($request)));
    }

    public function update(Request $request): JsonResponse
    {
        $input = Validator::make($request->all(), ['enabled' => ['required', 'boolean']])->validate();
        $tag = trim((string) $request->header('If-Match'));
        if (! preg_match('/^"v([0-9]+)"$/', $tag, $matches)) {
            throw ValidationException::withMessages(['If-Match' => ['A current organization settings ETag is required.']]);
        }
        $requestId = $request->attributes->get('request_id');

        return response()->json($this->settings->update(
            $this->sessionId($request), (bool) $input['enabled'], (int) $matches[1],
            is_string($requestId) && Str::isUuid($requestId) ? $requestId : (string) Str::uuid7(),
        ));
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
