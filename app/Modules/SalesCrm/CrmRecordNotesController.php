<?php

namespace App\Modules\SalesCrm;

use App\Modules\ResourcesCore\ResourceIdempotency;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class CrmRecordNotesController
{
    public function __construct(
        private readonly CrmRecordNotesService $records,
        private readonly ResourceIdempotency $idempotency,
    ) {}

    public function notes(Request $request, string $entityType, string $recordId): JsonResponse
    {
        return response()->json($this->records->notes($this->sessionId($request), $entityType, $recordId))
            ->header('Cache-Control', 'private, no-store');
    }

    public function addNote(Request $request, string $entityType, string $recordId): JsonResponse
    {
        $input = Validator::make($request->all(), [
            'body' => ['required', 'string', 'min:1', 'max:5000', 'not_regex:/^\\s*$/u'],
        ])->validate();
        $sessionId = $this->sessionId($request);
        $actor = $this->records->authorizeMutation($sessionId, $entityType, $recordId, 'crm_notes');
        $result = $this->idempotency->execute(
            $actor['organization_id'],
            'crm_notes.create',
            $this->idempotencyKey($request),
            ['entity_type' => $entityType, 'record_id' => $recordId, 'body' => $input['body']],
            function () use ($sessionId, $entityType, $recordId, $input, $request): array {
                $body = $this->records->addNote($sessionId, $entityType, $recordId, $input['body'], $this->requestId($request));

                return ['status' => 201, 'resource_type' => 'crm_record_note', 'resource_id' => (string) $body['id'], 'body' => $body];
            },
        );

        return response()->json($result['body'], $result['status'])->header('Cache-Control', 'private, no-store');
    }

    public function redactNote(Request $request, string $entityType, string $recordId, string $noteId): JsonResponse
    {
        $input = Validator::make($request->all(), [
            'reason' => ['required', 'string', 'min:3', 'max:200', 'not_regex:/^\\s*$/u'],
        ])->validate();
        $sessionId = $this->sessionId($request);
        $actor = $this->records->authorizeMutation($sessionId, $entityType, $recordId, 'crm_notes');
        $result = $this->idempotency->execute(
            $actor['organization_id'],
            'crm_notes.redact',
            $this->idempotencyKey($request),
            ['entity_type' => $entityType, 'record_id' => $recordId, 'note_id' => $noteId, 'reason' => $input['reason']],
            function () use ($sessionId, $entityType, $recordId, $noteId, $input, $request): array {
                $body = $this->records->redactNote($sessionId, $entityType, $recordId, $noteId, $input['reason'], $this->requestId($request));

                return ['status' => 200, 'resource_type' => 'crm_record_note', 'resource_id' => $noteId, 'body' => $body];
            },
        );

        return response()->json($result['body'], $result['status'])->header('Cache-Control', 'private, no-store');
    }

    public function attachments(Request $request, string $entityType, string $recordId): JsonResponse
    {
        return response()->json($this->records->attachments($this->sessionId($request), $entityType, $recordId))
            ->header('Cache-Control', 'private, no-store');
    }

    public function download(Request $request, string $entityType, string $recordId, string $attachmentId): StreamedResponse
    {
        $file = $this->records->download($this->sessionId($request), $entityType, $recordId, $attachmentId);

        return response()->streamDownload(
            static function () use ($file): void {
                echo $file['bytes'];
            },
            $file['filename'],
            ['Content-Type' => $file['mime'], 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'],
        );
    }

    public function deleteAttachment(Request $request, string $entityType, string $recordId, string $attachmentId): JsonResponse
    {
        $sessionId = $this->sessionId($request);
        $actor = $this->records->authorizeMutation($sessionId, $entityType, $recordId, 'crm_attachments');
        $result = $this->idempotency->execute(
            $actor['organization_id'],
            'crm_attachments.delete',
            $this->idempotencyKey($request),
            ['entity_type' => $entityType, 'record_id' => $recordId, 'attachment_id' => $attachmentId],
            function () use ($sessionId, $entityType, $recordId, $attachmentId, $request): array {
                $body = $this->records->deleteAttachment($sessionId, $entityType, $recordId, $attachmentId, $this->requestId($request));

                return ['status' => 200, 'resource_type' => 'crm_record_attachment', 'resource_id' => $attachmentId, 'body' => $body];
            },
        );

        return response()->json($result['body'], $result['status'])->header('Cache-Control', 'private, no-store');
    }

    private function sessionId(Request $request): string
    {
        $id = $request->session()->get('auth_session_id');
        if (! is_string($id) || $id === '') {
            throw new AuthenticationException('Authenticated application session required.');
        }

        return $id;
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
}
