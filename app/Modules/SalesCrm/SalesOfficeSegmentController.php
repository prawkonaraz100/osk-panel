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
        $sessionId = $this->sessionId($request);
        $input = Validator::make($request->query(), [
            'subject_type' => ['required', 'in:lead,student'],
            'filters' => ['sometimes', 'array'],
            'saved_segment_id' => ['sometimes', 'uuid'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ])->validate();

        $filters = $input['filters'] ?? [];
        if (isset($input['saved_segment_id'])) {
            if ($input['subject_type'] !== 'student' || $filters !== []) {
                abort(422, 'Saved student segment cannot be combined with inline filters.');
            }
            $filters = $this->segments->savedStudentSegmentFilters($sessionId, $input['saved_segment_id']);
        }
        $filters = $this->segments->validateFilters($input['subject_type'], $filters);
        $page = (int) ($input['page'] ?? 1);
        $perPage = (int) ($input['per_page'] ?? 50);

        return response()->json($this->segments->list($sessionId, $input['subject_type'], $filters, $page, $perPage))
            ->header('Cache-Control', 'private, no-store');
    }

    public function savedStudents(Request $request): JsonResponse
    {
        $this->sessionId($request);
        Validator::make($request->query(), ['subject_type' => ['required', 'in:student']])->validate();

        return response()->json($this->segments->savedStudentSegments($this->sessionId($request)))
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request): JsonResponse
    {
        $sessionId = $this->sessionId($request);
        $this->segments->authorizeSavedStudentSegmentManagement($sessionId);
        $input = Validator::make($request->all(), [
            'subject_type' => ['required', 'in:student'],
            'name' => ['required', 'string', 'min:1', 'max:80'],
            'filters' => ['required', 'array'],
        ])->validate();

        $created = $this->segments->createSavedStudentSegment(
            $sessionId,
            $input['name'],
            $input['filters'],
            (string) $request->attributes->get('request_id'),
        );

        return response()->json($created, 201)->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, string $segmentId): JsonResponse
    {
        $sessionId = $this->sessionId($request);
        $this->segments->authorizeSavedStudentSegmentManagement($sessionId);
        // Hide archived and other members' definitions before validating the
        // submitted version or payload; those resources are not addressable
        // through this membership's private segment namespace.
        $this->segments->savedStudentSegmentFilters($sessionId, $segmentId);
        $input = Validator::make($request->all(), [
            'name' => ['required', 'string', 'min:1', 'max:80'],
            'filters' => ['required', 'array'],
        ])->validate();
        $version = $this->expectedVersion($request);

        return response()->json($this->segments->updateSavedStudentSegment(
            $sessionId,
            $segmentId,
            $version,
            $input['name'],
            $input['filters'],
            (string) $request->attributes->get('request_id'),
        ))->header('Cache-Control', 'private, no-store');
    }

    public function archive(Request $request, string $segmentId): JsonResponse
    {
        return response()->json($this->segments->archiveSavedStudentSegment(
            $this->sessionId($request),
            $segmentId,
            $this->expectedVersion($request),
            (string) $request->attributes->get('request_id'),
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

    private function expectedVersion(Request $request): int
    {
        if (! preg_match('/^"v([1-9][0-9]*)"$/', (string) $request->header('If-Match'), $matches)) {
            abort(428, 'A current segment version is required.');
        }

        return (int) $matches[1];
    }
}
