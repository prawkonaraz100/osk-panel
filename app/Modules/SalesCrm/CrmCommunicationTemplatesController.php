<?php

namespace App\Modules\SalesCrm;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

final class CrmCommunicationTemplatesController
{
    public function __construct(private readonly CrmCommunicationTemplatesService $templates)
    {
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->templates->list($this->sessionId($request)))
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request): JsonResponse
    {
        $input = Validator::make($request->all(), [
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'channel' => ['required', 'in:email,sms,phone,other'],
            'subject' => ['nullable', 'string', 'max:200'],
            'body' => ['required', 'string', 'min:1', 'max:10000'],
        ])->validate();

        return response()->json(
            $this->templates->save($this->sessionId($request), null, $input, $this->requestId($request)),
            201,
        )->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, string $templateId): JsonResponse
    {
        $input = Validator::make($request->all(), [
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'channel' => ['required', 'in:email,sms,phone,other'],
            'subject' => ['nullable', 'string', 'max:200'],
            'body' => ['required', 'string', 'min:1', 'max:10000'],
            'version' => ['required', 'integer', 'min:1'],
        ])->validate();

        return response()->json(
            $this->templates->save($this->sessionId($request), $templateId, $input, $this->requestId($request)),
        )->header('Cache-Control', 'private, no-store');
    }

    public function preview(Request $request): JsonResponse
    {
        $input = Validator::make($request->all(), [
            'subject' => ['nullable', 'string', 'max:200'],
            'body' => ['required', 'string', 'max:10000'],
            'values' => ['sometimes', 'array'],
            'values.*' => ['nullable', 'string', 'max:500'],
        ])->validate();

        return response()->json($this->templates->preview($this->sessionId($request), $input))
            ->header('Cache-Control', 'private, no-store');
    }

    public function archive(Request $request, string $templateId): JsonResponse
    {
        $input = Validator::make($request->all(), [
            'version' => ['required', 'integer', 'min:1'],
        ])->validate();

        return response()->json(
            $this->templates->archive(
                $this->sessionId($request),
                $templateId,
                (int) $input['version'],
                $this->requestId($request),
            ),
        )->header('Cache-Control', 'private, no-store');
    }

    private function sessionId(Request $request): string
    {
        $id = $request->session()->get('auth_session_id');
        if (! is_string($id) || $id === '') {
            throw new AuthenticationException('Authenticated application session required.');
        }

        return $id;
    }

    private function requestId(Request $request): string
    {
        return (string) $request->attributes->get('request_id');
    }
}
