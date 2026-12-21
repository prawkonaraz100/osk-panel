<?php

namespace App\Modules\SalesCrm;

use App\Modules\AuditNotification\AtomicAuditOutbox;
use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\ResourcesCore\ResourceDomainException;
use App\Modules\StudentsCourses\StudentCourseScopeAuthorizer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

final class CrmRecordNotesService
{
    public function __construct(
        private readonly TenantAuthorizer $tenant,
        private readonly StudentCourseScopeAuthorizer $courseScope,
        private readonly AtomicAuditOutbox $audit,
    ) {}

    /** @return array{id:string,organization_id:string,user_id:string,status:string,is_owner:bool,version:int,authorization_version:int} */
    public function authorizeMutation(string $sessionId, string $type, string $recordId, string $area): array
    {
        return $this->authorize($sessionId, $type, $recordId, true, $area);
    }

    /** @return array{data:list<array<string,mixed>>} */
    public function notes(string $sessionId, string $type, string $recordId): array
    {
        $actor = $this->authorize($sessionId, $type, $recordId, false, 'crm_notes');
        $rows = DB::table('crm_record_notes')->where('organization_id', $actor['organization_id'])
            ->where('entity_type', $type)->where('record_id', $recordId)->orderBy('created_at')->orderBy('id')->get();

        return ['data' => array_values($rows->map(static fn ($row): array => [
            'id' => (string) $row->id,
            'body' => (string) $row->body,
            'created_at' => CarbonImmutable::parse($row->created_at)->utc()->toIso8601String(),
            'created_by_membership_id' => (string) $row->created_by_membership_id,
            'redacted_at' => $row->redacted_at === null ? null : CarbonImmutable::parse($row->redacted_at)->utc()->toIso8601String(),
            'redacted' => $row->redacted_at !== null,
            'redacted_by_membership_id' => $row->redacted_by_membership_id === null ? null : (string) $row->redacted_by_membership_id,
        ])->all())];
    }

    /** @return array<string,mixed> */
    public function addNote(string $sessionId, string $type, string $recordId, string $body, string $requestId): array
    {
        $actor = $this->authorize($sessionId, $type, $recordId, true, 'crm_notes');
        $id = (string) Str::uuid7();
        $now = CarbonImmutable::now();

        DB::transaction(function () use ($actor, $type, $recordId, $body, $requestId, $id, $now): void {
            DB::table('crm_record_notes')->insert([
                'id' => $id,
                'organization_id' => $actor['organization_id'],
                'entity_type' => $type,
                'record_id' => $recordId,
                'body' => trim($body),
                'created_by_membership_id' => $actor['id'],
                'created_at' => $now,
                'redacted_at' => null,
                'redacted_by_membership_id' => null,
                'redaction_reason' => null,
            ]);
            DB::table('crm_record_note_events')->insert([
                'id' => (string) Str::uuid7(),
                'organization_id' => $actor['organization_id'],
                'note_id' => $id,
                'event_type' => 'created',
                'actor_membership_id' => $actor['id'],
                'request_id' => $requestId,
                'occurred_at' => $now,
            ]);
            $this->audit->recordOrganizationEvent(
                $actor['organization_id'],
                $actor['id'],
                $actor['user_id'],
                'crm.note.created',
                'crm_record_note',
                $id,
                $requestId,
                ['state' => 'absent'],
                ['state' => 'active', 'fields' => ['entity_type', 'record_id']],
            );
        });

        return [
            'id' => $id,
            'body' => trim($body),
            'created_at' => $now->utc()->toIso8601String(),
            'created_by_membership_id' => $actor['id'],
            'redacted' => false,
        ];
    }

    /** @return array<string,mixed> */
    public function redactNote(string $sessionId, string $type, string $recordId, string $noteId, string $reason, string $requestId): array
    {
        $actor = $this->authorize($sessionId, $type, $recordId, true, 'crm_notes');
        $now = CarbonImmutable::now();

        return DB::transaction(function () use ($actor, $type, $recordId, $noteId, $reason, $requestId, $now): array {
            $note = DB::table('crm_record_notes')->where('organization_id', $actor['organization_id'])
                ->where('entity_type', $type)->where('record_id', $recordId)->where('id', $noteId)->lockForUpdate()->first();
            if ($note === null) {
                throw ResourceDomainException::notFound();
            }
            if ($note->redacted_at !== null) {
                throw ResourceDomainException::conflict('Note is already redacted.');
            }
            DB::table('crm_record_notes')->where('id', $noteId)->update([
                'body' => '[Treść zanonimizowana]',
                'redacted_at' => $now,
                'redacted_by_membership_id' => $actor['id'],
                'redaction_reason' => trim($reason),
            ]);
            DB::table('crm_record_note_events')->insert([
                'id' => (string) Str::uuid7(),
                'organization_id' => $actor['organization_id'],
                'note_id' => $noteId,
                'event_type' => 'redacted',
                'actor_membership_id' => $actor['id'],
                'request_id' => $requestId,
                'occurred_at' => $now,
            ]);
            $this->audit->recordOrganizationEvent(
                $actor['organization_id'],
                $actor['id'],
                $actor['user_id'],
                'crm.note.redacted',
                'crm_record_note',
                $noteId,
                $requestId,
                ['state' => 'active', 'fields' => ['body']],
                ['state' => 'redacted', 'fields' => ['body', 'redacted_at', 'redacted_by_membership_id']],
            );

            return [
                'id' => $noteId,
                'redacted_at' => $now->utc()->toIso8601String(),
                'redacted' => true,
            ];
        });
    }

    /** @return array{data:list<array<string,mixed>>} */
    public function attachments(string $sessionId, string $type, string $recordId): array
    {
        $actor = $this->authorize($sessionId, $type, $recordId, false, 'crm_attachments');
        $rows = DB::table('crm_record_attachments as a')->join('file_assets as f', function ($join): void {
            $join->on('f.id', '=', 'a.file_asset_id')->on('f.organization_id', '=', 'a.organization_id');
        })->where('a.organization_id', $actor['organization_id'])->where('a.entity_type', $type)->where('a.record_id', $recordId)
            ->whereNull('a.deleted_at')->whereNull('f.deleted_at')->where('f.status', 'ready')->orderBy('a.created_at')
            ->get(['a.id', 'a.created_at', 'a.created_by_membership_id', 'f.original_filename', 'f.mime_type_detected', 'f.size_bytes']);

        return ['data' => array_values($rows->map(static fn ($row): array => [
            'id' => (string) $row->id,
            'filename' => (string) $row->original_filename,
            'media_type' => (string) $row->mime_type_detected,
            'size_bytes' => (int) $row->size_bytes,
            'created_at' => CarbonImmutable::parse($row->created_at)->utc()->toIso8601String(),
            'created_by_membership_id' => (string) $row->created_by_membership_id,
        ])->all())];
    }

    /** @return array{bytes:string,mime:string,filename:string} */
    public function download(string $sessionId, string $type, string $recordId, string $attachmentId): array
    {
        $actor = $this->authorize($sessionId, $type, $recordId, false, 'crm_attachments');
        $row = DB::table('crm_record_attachments as a')->join('file_assets as f', function ($join): void {
            $join->on('f.id', '=', 'a.file_asset_id')->on('f.organization_id', '=', 'a.organization_id');
        })->where('a.organization_id', $actor['organization_id'])->where('a.entity_type', $type)->where('a.record_id', $recordId)
            ->where('a.id', $attachmentId)->whereNull('a.deleted_at')->whereNull('f.deleted_at')->where('f.status', 'ready')->first();
        if ($row === null) {
            throw ResourceDomainException::notFound();
        }
        try {
            $bytes = Storage::disk((string) $row->storage_disk)->get((string) $row->storage_key);
        } catch (Throwable) {
            throw ResourceDomainException::conflict('Attachment is temporarily unavailable.');
        }
        if (! is_string($bytes) || strlen($bytes) !== (int) $row->size_bytes || ! hash_equals((string) $row->sha256, hash('sha256', $bytes))) {
            throw ResourceDomainException::conflict('Attachment integrity verification failed.');
        }

        return [
            'bytes' => $bytes,
            'mime' => (string) $row->mime_type_detected,
            'filename' => $this->safeFilename((string) $row->original_filename),
        ];
    }

    /** @return array{id:string,deleted_at:string} */
    public function deleteAttachment(string $sessionId, string $type, string $recordId, string $attachmentId, string $requestId): array
    {
        $actor = $this->authorize($sessionId, $type, $recordId, true, 'crm_attachments');
        $row = DB::transaction(function () use ($actor, $type, $recordId, $attachmentId): ?object {
            $locked = DB::table('crm_record_attachments as a')->join('file_assets as f', function ($join): void {
                $join->on('f.id', '=', 'a.file_asset_id')->on('f.organization_id', '=', 'a.organization_id');
            })->where('a.organization_id', $actor['organization_id'])->where('a.entity_type', $type)->where('a.record_id', $recordId)
                ->where('a.id', $attachmentId)->whereNull('a.deleted_at')->lockForUpdate()
                ->first(['a.id', 'a.file_asset_id', 'f.storage_disk', 'f.storage_key', 'f.status']);
            if ($locked === null) {
                return null;
            }
            DB::table('file_assets')->where('organization_id', $actor['organization_id'])->where('id', $locked->file_asset_id)
                ->whereNull('deleted_at')->update(['status' => 'deleting']);

            return $locked;
        });
        if ($row === null) {
            throw ResourceDomainException::notFound();
        }
        try {
            $disk = Storage::disk((string) $row->storage_disk);
            if ($disk->exists((string) $row->storage_key) && $disk->delete((string) $row->storage_key) !== true) {
                throw ResourceDomainException::conflict('Attachment object could not be removed; deletion can be retried.');
            }
        } catch (Throwable) {
            throw ResourceDomainException::conflict('Attachment object could not be removed; deletion can be retried.');
        }
        $now = CarbonImmutable::now();
        DB::transaction(function () use ($actor, $attachmentId, $row, $requestId, $now): void {
            $updated = DB::table('crm_record_attachments')->where('organization_id', $actor['organization_id'])->where('id', $attachmentId)
                ->whereNull('deleted_at')->update(['deleted_at' => $now, 'deleted_by_membership_id' => $actor['id']]);
            if ($updated !== 1) {
                throw ResourceDomainException::conflict('Attachment deletion state changed; retry after reload.');
            }
            DB::table('file_assets')->where('organization_id', $actor['organization_id'])->where('id', $row->file_asset_id)
                ->update(['deleted_at' => $now, 'status' => 'deleted']);
            DB::table('crm_record_attachment_events')->insert([
                'id' => (string) Str::uuid7(),
                'organization_id' => $actor['organization_id'],
                'attachment_id' => $attachmentId,
                'event_type' => 'deleted',
                'actor_membership_id' => $actor['id'],
                'request_id' => $requestId,
                'occurred_at' => $now,
            ]);
            $this->audit->recordOrganizationEvent(
                $actor['organization_id'],
                $actor['id'],
                $actor['user_id'],
                'crm.attachment.deleted',
                'crm_record_attachment',
                $attachmentId,
                $requestId,
                ['state' => 'ready'],
                ['state' => 'deleted'],
            );
        });

        return ['id' => $attachmentId, 'deleted_at' => $now->utc()->toIso8601String()];
    }

    /** @return array{id:string,organization_id:string,user_id:string,status:string,is_owner:bool,version:int,authorization_version:int} */
    private function authorize(string $sessionId, string $type, string $recordId, bool $manage, string $area): array
    {
        $membership = $this->tenant->activeMembershipForSession($sessionId);
        $permission = $area.'.'.($manage ? 'manage' : 'view');
        if ($type === 'sales_lead') {
            if (! DB::table('organization_feature_access')->where('organization_id', $membership['organization_id'])
                ->where('feature_code', 'sales_crm')->where('enabled', true)->exists()) {
                throw ResourceDomainException::notFound();
            }
            $this->tenant->requireOrganizationPermission($sessionId, $membership['organization_id'], $permission);
            $this->tenant->requireOrganizationPermission($sessionId, $membership['organization_id'], 'sales_leads.'.($manage ? 'edit' : 'view'));
            $query = DB::table('sales_leads')->where('organization_id', $membership['organization_id'])->where('id', $recordId);
            if ($manage) {
                $query->whereNull('archived_at')->whereNull('anonymized_at');
            }
            if (! $query->exists()) {
                throw ResourceDomainException::notFound();
            }

            return $membership;
        }
        if ($type === 'student') {
            $this->courseScope->requireStudentTarget($sessionId, $permission, $recordId);
            $this->courseScope->requireStudentTarget($sessionId, 'students.'.($manage ? 'edit' : 'view'), $recordId);
            if ($manage && DB::table('students')->where('organization_id', $membership['organization_id'])->where('id', $recordId)->whereNotNull('archived_at')->exists()) {
                throw ResourceDomainException::conflict('Archived student records are read-only.');
            }

            return $membership;
        }
        if ($type === 'course_enrollment') {
            $this->courseScope->requireCourseTarget($sessionId, $permission, $recordId);
            $this->courseScope->requireCourseTarget($sessionId, 'courses.'.($manage ? 'edit' : 'view'), $recordId);
            if ($manage && DB::table('course_enrollments')->where('organization_id', $membership['organization_id'])->where('id', $recordId)->whereNotNull('cancelled_at')->exists()) {
                throw ResourceDomainException::conflict('Cancelled course records are read-only.');
            }

            return $membership;
        }
        throw ResourceDomainException::notFound();
    }

    private function safeFilename(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[^a-zA-Z0-9._ -]/u', '_', $name) ?? 'attachment';

        return trim($name, '. ') ?: 'attachment';
    }
}
