<?php

namespace Tests\Feature;

use App\Modules\SalesCrm\CrmRecordNotesService;
use App\Modules\SalesCrm\SalesLeadPrivacyService;
use App\Modules\SalesCrm\SalesLeadService;
use App\Modules\UploadsAssets\UploadAssetController;
use Aws\Exception\AwsException;
use Aws\S3\S3Client;
use Database\Seeders\FormalTrainingDocumentTemplateSeeder;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;
use Tests\TestCase;
use Throwable;

final class UploadAssetRuntimeTest extends TestCase
{
    private string $bucket;

    private S3Client $s3;

    protected function setUp(): void
    {
        parent::setUp();

        FoundationSchema::reset();

        $this->bucket = 'osk-panel-upload-runtime-test';
        config([
            'uploads.disk' => 's3',
            'uploads.ttl_minutes' => 15,
            'filesystems.disks.s3.bucket' => $this->bucket,
        ]);
        Storage::forgetDisk('s3');

        $this->s3 = $this->s3Client();
        try {
            $this->s3->createBucket(['Bucket' => $this->bucket]);
        } catch (AwsException $exception) {
            if (! in_array($exception->getAwsErrorCode(), ['BucketAlreadyOwnedByYou', 'BucketAlreadyExists'], true)) {
                throw $exception;
            }
        }
        $this->clearBucket();
    }

    protected function tearDown(): void
    {
        try {
            $this->clearBucket();
            $this->s3->deleteBucket(['Bucket' => $this->bucket]);
        } catch (Throwable) {
            // Container teardown is authoritative; cleanup must not hide test assertions.
        }

        parent::tearDown();
    }

    public function test_uploads_namespace_exposes_only_purpose_bound_write_endpoints(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(static fn ($route): bool => str_starts_with($route->uri(), 'api/v1/uploads'))
            ->map(static fn ($route): array => [
                'uri' => $route->uri(),
                'methods' => $route->methods(),
                'action' => $route->getActionName(),
            ])
            ->sortBy('uri')
            ->values()
            ->all();

        $this->assertSame([
            [
                'uri' => 'api/v1/uploads/presign',
                'methods' => ['POST'],
                'action' => UploadAssetController::class.'@presign',
            ],
            [
                'uri' => 'api/v1/uploads/{uploadId}/complete',
                'methods' => ['POST'],
                'action' => UploadAssetController::class.'@complete',
            ],
        ], $routes);
    }

    public function test_staff_photo_upload_is_purpose_bound_hash_verified_and_immutable_after_completion(): void
    {
        $actor = FoundationSchema::actor();
        $bytes = $this->pngBytes();
        $hash = hash('sha256', $bytes);

        $presign = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->postJson('/api/v1/uploads/presign', [
                'purpose' => 'staff_photo',
                'filename' => '../portrait.png',
                'declared_mime' => 'image/png',
                'size_bytes' => strlen($bytes),
                'sha256' => $hash,
                'parent_type' => 'organization',
                'parent_id' => $actor['organization_id'],
            ])
            ->assertCreated();

        $uploadId = (string) $presign->json('upload_id');
        $this->assertNotSame('', (string) $presign->json('upload_url'));

        $pending = DB::table('file_assets')->where('id', $uploadId)->firstOrFail();
        $reservationKey = (string) $pending->storage_key;
        $this->assertSame('pending', $pending->status);
        $this->assertSame('portrait.png', $pending->original_filename);
        $this->assertStringStartsWith('upload-reservations/', $reservationKey);

        Storage::disk('s3')->put($reservationKey, $bytes);

        $key = (string) Str::uuid7();
        $completed = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $key)
            ->postJson("/api/v1/uploads/{$uploadId}/complete", ['sha256' => $hash])
            ->assertOk();

        $this->assertSame($uploadId, $completed->json('id'));
        $this->assertSame('staff_photo', $completed->json('purpose'));
        $this->assertSame('image/png', $completed->json('media_type'));
        $this->assertSame('ready', $completed->json('status'));

        $ready = DB::table('file_assets')->where('id', $uploadId)->firstOrFail();
        $finalKey = (string) $ready->storage_key;
        $this->assertStringStartsWith('assets/', $finalKey);
        $this->assertNotSame($reservationKey, $finalKey);
        $this->assertSame($hash, $ready->sha256);
        $this->assertSame('image/png', $ready->mime_type_detected);
        $this->assertFalse(Storage::disk('s3')->exists($reservationKey));
        $this->assertSame($hash, hash('sha256', (string) Storage::disk('s3')->get($finalKey)));

        Storage::disk('s3')->put($reservationKey, 'late overwrite attempt');
        $this->assertSame($hash, hash('sha256', (string) Storage::disk('s3')->get($finalKey)));

        $replayed = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', $key)
            ->postJson("/api/v1/uploads/{$uploadId}/complete", ['sha256' => $hash])
            ->assertOk();

        $this->assertEquals($completed->json(), $replayed->json());

        // Exercise the service-level ready replay with a new idempotency key;
        // the HTTP idempotency cache must not be the only immutability boundary.
        $replayedWithNewKey = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson("/api/v1/uploads/{$uploadId}/complete", [
                'sha256' => hash('sha256', 'different replay payload'),
            ])
            ->assertOk();

        $this->assertEquals($completed->json(), $replayedWithNewKey->json());
        $this->assertSame($hash, hash('sha256', (string) Storage::disk('s3')->get($finalKey)));
        $this->assertSame(1, DB::table('file_assets')->where('id', $uploadId)->count());
    }

    public function test_upload_lifecycle_transitions_write_atomic_redacted_audit_and_outbox_records(): void
    {
        $actor = FoundationSchema::actor();
        $bytes = $this->pngBytes();
        $reservation = $this->reserveStaffPhoto($actor, 'audited-upload.png', $bytes);

        $this->assertUploadLifecycleAudit('uploads.reservation.created', $reservation['upload_id'], 'organization_membership', 'absent', 'pending');

        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/uploads/'.$reservation['upload_id'].'/complete', ['sha256' => $reservation['hash']])
            ->assertOk();

        $this->assertUploadLifecycleAudit('uploads.asset.ready', $reservation['upload_id'], 'organization_membership', 'pending', 'ready');

        $invalid = $this->reserveStaffPhoto($actor, 'audited-invalid-upload.png', $this->pdfBytes());
        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/uploads/'.$invalid['upload_id'].'/complete', ['sha256' => $invalid['hash']])
            ->assertStatus(422);

        $this->assertUploadLifecycleAudit('uploads.asset.rejected', $invalid['upload_id'], 'organization_membership', 'pending', 'rejected');

        $expired = $this->reserveStaffPhoto($actor, 'audited-expired-upload.png', $bytes);
        DB::table('file_assets')->where('id', $expired['upload_id'])->update([
            'created_at' => now()->subMinutes(16),
        ]);

        $this->assertSame(0, Artisan::call('uploads:reservations:expire', ['--limit' => 100]));
        $this->assertUploadLifecycleAudit('uploads.reservation.expired', $expired['upload_id'], 'system', 'pending', 'rejected');
    }

    private function assertUploadLifecycleAudit(
        string $action,
        string $uploadId,
        string $actorKind,
        string $beforeState,
        string $afterState,
    ): void {
        $audit = DB::table('audit_logs')
            ->where('action', $action)
            ->where('entity_type', 'file_asset')
            ->where('entity_id', $uploadId)
            ->firstOrFail();

        $this->assertSame($actorKind, $audit->actor_kind);
        $this->assertNotSame('', (string) $audit->request_id);

        $before = json_decode((string) $audit->before_redacted_json, true, 512, JSON_THROW_ON_ERROR);
        $after = json_decode((string) $audit->after_redacted_json, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($beforeState, $before['state']);
        $this->assertSame($afterState, $after['state']);

        $event = DB::table('domain_events')
            ->where('required_audit_log_id', $audit->id)
            ->where('event_type', $action)
            ->firstOrFail();
        $outbox = DB::table('outbox_messages')
            ->where('domain_event_id', $event->id)
            ->where('event_type', $action)
            ->firstOrFail();

        $this->assertSame($audit->request_id, $event->request_id);
        $this->assertSame($audit->request_id, $outbox->request_id);
        $this->assertSame('pending', $outbox->publication_state);

        $payload = json_decode((string) $outbox->payload, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($action, $payload['event_type']);
        $this->assertArrayNotHasKey('storage_key', $after);
        $this->assertArrayNotHasKey('sha256', $after);
        $this->assertArrayNotHasKey('filename', $after);
    }

    public function test_invalid_content_is_rejected_and_never_becomes_ready(): void
    {
        $actor = FoundationSchema::actor();
        $bytes = $this->pdfBytes();
        $hash = hash('sha256', $bytes);

        $presign = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->postJson('/api/v1/uploads/presign', [
                'purpose' => 'staff_photo',
                'filename' => 'portrait.png',
                'declared_mime' => 'image/png',
                'size_bytes' => strlen($bytes),
                'sha256' => $hash,
                'parent_type' => 'organization',
                'parent_id' => $actor['organization_id'],
            ])
            ->assertCreated();

        $uploadId = (string) $presign->json('upload_id');
        $reservationKey = (string) DB::table('file_assets')->where('id', $uploadId)->value('storage_key');
        Storage::disk('s3')->put($reservationKey, $bytes);

        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson("/api/v1/uploads/{$uploadId}/complete", ['sha256' => $hash])
            ->assertStatus(422);

        $asset = DB::table('file_assets')->where('id', $uploadId)->firstOrFail();
        $this->assertSame('rejected', $asset->status);
        $this->assertNotSame('ready', $asset->status);
        $this->assertFalse(Storage::disk('s3')->exists($reservationKey));

        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->postJson('/api/v1/uploads/presign', [
                'purpose' => 'formal_training_document',
                'filename' => 'forbidden.pdf',
                'declared_mime' => 'application/pdf',
                'size_bytes' => strlen($bytes),
                'sha256' => $hash,
                'parent_type' => 'organization',
                'parent_id' => $actor['organization_id'],
            ])
            ->assertStatus(422);
    }

    public function test_formal_signed_scan_upload_respects_assigned_student_scope_and_attaches_to_paper_document(): void
    {
        $actor = FoundationSchema::actor(false);
        app(FormalTrainingDocumentTemplateSeeder::class)->run();

        $assignedInstructor = $this->staffProfile($actor['organization_id'], 'Assigned', 'Instructor');
        DB::table('staff_membership_links')->insert([
            'id' => (string) Str::uuid7(),
            'organization_id' => $actor['organization_id'],
            'staff_profile_id' => $assignedInstructor,
            'organization_membership_id' => $actor['membership_id'],
            'linked_at' => now(),
            'linked_by_user_id' => $actor['user_id'],
        ]);
        FoundationSchema::grant($actor['membership_id'], 'formal_documents.deliver', ['assigned_students']);

        $assignedDocument = $this->paperFormalDocument($actor, $assignedInstructor);
        $otherInstructor = $this->staffProfile($actor['organization_id'], 'Other', 'Instructor');
        $unassignedDocument = $this->paperFormalDocument($actor, $otherInstructor);

        $bytes = $this->pdfBytes();
        $hash = hash('sha256', $bytes);

        $presign = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->postJson('/api/v1/uploads/presign', [
                'purpose' => 'formal_training_signed_scan',
                'filename' => 'signed-training-record.pdf',
                'declared_mime' => 'application/pdf',
                'size_bytes' => strlen($bytes),
                'sha256' => $hash,
                'parent_type' => 'formal_training_document',
                'parent_id' => $assignedDocument,
            ])
            ->assertCreated();

        $uploadId = (string) $presign->json('upload_id');
        $reservationKey = (string) DB::table('file_assets')->where('id', $uploadId)->value('storage_key');
        Storage::disk('s3')->put($reservationKey, $bytes);

        $ready = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson("/api/v1/uploads/{$uploadId}/complete", ['sha256' => $hash])
            ->assertOk();

        $this->assertSame('formal_training_signed_scan', $ready->json('purpose'));
        $this->assertSame('ready', $ready->json('status'));

        $attached = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson("/api/v1/formal-training-documents/{$assignedDocument}/delivery-events", [
                'event_type' => 'signed_scan_attached',
                'optional_asset_id' => $uploadId,
            ])
            ->assertCreated();

        $this->assertSame('signed_scan_attached', $attached->json('event_type'));
        $this->assertSame($uploadId, $attached->json('optional_asset_id'));

        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->postJson('/api/v1/uploads/presign', [
                'purpose' => 'formal_training_signed_scan',
                'filename' => 'unassigned.pdf',
                'declared_mime' => 'application/pdf',
                'size_bytes' => strlen($bytes),
                'sha256' => $hash,
                'parent_type' => 'formal_training_document',
                'parent_id' => $unassignedDocument,
            ])
            ->assertNotFound();
    }

    public function test_revoked_auth_session_cannot_complete_a_reserved_library_upload(): void
    {
        $actor = FoundationSchema::actor();
        $bytes = $this->pngBytes();
        $hash = hash('sha256', $bytes);

        $presign = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->postJson('/api/v1/uploads/presign', [
                'purpose' => 'staff_photo',
                'filename' => 'portrait.png',
                'declared_mime' => 'image/png',
                'size_bytes' => strlen($bytes),
                'sha256' => $hash,
                'parent_type' => 'organization',
                'parent_id' => $actor['organization_id'],
            ])
            ->assertCreated();

        $uploadId = (string) $presign->json('upload_id');
        $reservationKey = (string) DB::table('file_assets')->where('id', $uploadId)->value('storage_key');
        Storage::disk('s3')->put($reservationKey, $bytes);

        DB::table('auth_sessions')->where('id', $actor['session_id'])->update([
            'revoked_at' => now(),
            'revoke_reason' => 'security_test',
        ]);

        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson("/api/v1/uploads/{$uploadId}/complete", ['sha256' => $hash])
            ->assertUnauthorized();

        $asset = DB::table('file_assets')->where('id', $uploadId)->firstOrFail();
        $this->assertSame('pending', $asset->status);
        $this->assertSame($reservationKey, $asset->storage_key);
        $this->assertNull($asset->ready_at);
        $this->assertTrue(Storage::disk('s3')->exists($reservationKey));
        $this->assertFalse(Storage::disk('s3')->exists(str_replace('upload-reservations/', 'assets/', $reservationKey)));
    }

    public function test_upload_reservation_cannot_be_completed_from_another_organization(): void
    {
        $owner = FoundationSchema::actor();
        $other = FoundationSchema::actor();
        $bytes = $this->pngBytes();
        $hash = hash('sha256', $bytes);

        $presign = $this->withSession(['auth_session_id' => $owner['session_id']])
            ->postJson('/api/v1/uploads/presign', [
                'purpose' => 'staff_photo',
                'filename' => 'tenant-bound.png',
                'declared_mime' => 'image/png',
                'size_bytes' => strlen($bytes),
                'sha256' => $hash,
                'parent_type' => 'organization',
                'parent_id' => $owner['organization_id'],
            ])
            ->assertCreated();

        $uploadId = (string) $presign->json('upload_id');
        $reservationKey = (string) DB::table('file_assets')->where('id', $uploadId)->value('storage_key');
        Storage::disk('s3')->put($reservationKey, $bytes);

        $this->withSession(['auth_session_id' => $other['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson("/api/v1/uploads/{$uploadId}/complete", ['sha256' => $hash])
            ->assertNotFound();

        $asset = DB::table('file_assets')->where('id', $uploadId)->firstOrFail();
        $this->assertSame($owner['organization_id'], $asset->organization_id);
        $this->assertSame('pending', $asset->status);
        $this->assertNull($asset->ready_at);
        $this->assertTrue(Storage::disk('s3')->exists($reservationKey));
        $this->assertFalse(Storage::disk('s3')->exists(str_replace('upload-reservations/', 'assets/', $reservationKey)));
    }

    public function test_expired_upload_reservation_is_rejected_and_its_temporary_object_is_removed(): void
    {
        $actor = FoundationSchema::actor();
        $bytes = $this->pngBytes();
        $hash = hash('sha256', $bytes);

        $presign = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->postJson('/api/v1/uploads/presign', [
                'purpose' => 'staff_photo',
                'filename' => 'expired.png',
                'declared_mime' => 'image/png',
                'size_bytes' => strlen($bytes),
                'sha256' => $hash,
                'parent_type' => 'organization',
                'parent_id' => $actor['organization_id'],
            ])
            ->assertCreated();

        $uploadId = (string) $presign->json('upload_id');
        $reservationKey = (string) DB::table('file_assets')->where('id', $uploadId)->value('storage_key');
        Storage::disk('s3')->put($reservationKey, $bytes);
        DB::table('file_assets')->where('id', $uploadId)->update([
            'created_at' => now()->subMinutes(16),
        ]);

        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson("/api/v1/uploads/{$uploadId}/complete", ['sha256' => $hash])
            ->assertStatus(409);

        $asset = DB::table('file_assets')->where('id', $uploadId)->firstOrFail();
        $this->assertSame('rejected', $asset->status);
        $this->assertNull($asset->ready_at);
        $this->assertFalse(Storage::disk('s3')->exists($reservationKey));
        $this->assertFalse(Storage::disk('s3')->exists(str_replace('upload-reservations/', 'assets/', $reservationKey)));
    }

    public function test_upload_completion_revalidates_archived_parent_resource_scope(): void
    {
        $actor = FoundationSchema::actor();
        $staffId = $this->staffProfile($actor['organization_id'], 'Upload', 'Target');
        $bytes = $this->pngBytes();
        $hash = hash('sha256', $bytes);

        $presign = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->postJson('/api/v1/uploads/presign', [
                'purpose' => 'staff_photo',
                'filename' => 'staff.png',
                'declared_mime' => 'image/png',
                'size_bytes' => strlen($bytes),
                'sha256' => $hash,
                'parent_type' => 'staff_profile',
                'parent_id' => $staffId,
            ])
            ->assertCreated();

        $uploadId = (string) $presign->json('upload_id');
        $reservationKey = (string) DB::table('file_assets')->where('id', $uploadId)->value('storage_key');
        Storage::disk('s3')->put($reservationKey, $bytes);
        DB::table('staff_profiles')->where('id', $staffId)->update(['archived_at' => now()]);

        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson("/api/v1/uploads/{$uploadId}/complete", ['sha256' => $hash])
            ->assertNotFound();

        $asset = DB::table('file_assets')->where('id', $uploadId)->firstOrFail();
        $this->assertSame('pending', $asset->status);
        $this->assertNull($asset->ready_at);
        $this->assertTrue(Storage::disk('s3')->exists($reservationKey));
        $this->assertFalse(Storage::disk('s3')->exists(str_replace('upload-reservations/', 'assets/', $reservationKey)));
    }

    public function test_revoked_parent_permission_cannot_complete_a_reserved_upload(): void
    {
        $actor = FoundationSchema::actor();
        $staffId = $this->staffProfile($actor['organization_id'], 'Revoked', 'Upload');
        FoundationSchema::grant($actor['membership_id'], 'staff.edit', ['organization']);
        $bytes = $this->pngBytes();
        $hash = hash('sha256', $bytes);

        $presign = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->postJson('/api/v1/uploads/presign', [
                'purpose' => 'staff_photo',
                'filename' => 'revoked-parent.png',
                'declared_mime' => 'image/png',
                'size_bytes' => strlen($bytes),
                'sha256' => $hash,
                'parent_type' => 'staff_profile',
                'parent_id' => $staffId,
            ])
            ->assertCreated();

        $uploadId = (string) $presign->json('upload_id');
        $reservationKey = (string) DB::table('file_assets')->where('id', $uploadId)->value('storage_key');
        Storage::disk('s3')->put($reservationKey, $bytes);

        DB::table('membership_permissions')
            ->where('membership_id', $actor['membership_id'])
            ->where('permission_code', 'staff.edit')
            ->update(['granted' => false]);

        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson("/api/v1/uploads/{$uploadId}/complete", ['sha256' => $hash])
            ->assertForbidden();

        $asset = DB::table('file_assets')->where('id', $uploadId)->firstOrFail();
        $this->assertSame('pending', $asset->status);
        $this->assertSame($reservationKey, $asset->storage_key);
        $this->assertNull($asset->ready_at);
        $this->assertTrue(Storage::disk('s3')->exists($reservationKey));
        $this->assertFalse(Storage::disk('s3')->exists(str_replace('upload-reservations/', 'assets/', $reservationKey)));
    }

    public function test_missing_reservation_object_can_be_retried_without_promoting_an_unverified_asset(): void
    {
        $actor = FoundationSchema::actor();
        $bytes = $this->pngBytes();
        $hash = hash('sha256', $bytes);

        $presign = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->postJson('/api/v1/uploads/presign', [
                'purpose' => 'staff_photo',
                'filename' => 'retryable.png',
                'declared_mime' => 'image/png',
                'size_bytes' => strlen($bytes),
                'sha256' => $hash,
                'parent_type' => 'organization',
                'parent_id' => $actor['organization_id'],
            ])
            ->assertCreated();

        $uploadId = (string) $presign->json('upload_id');
        $reservationKey = (string) DB::table('file_assets')->where('id', $uploadId)->value('storage_key');
        Storage::disk('s3')->delete($reservationKey);

        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson("/api/v1/uploads/{$uploadId}/complete", ['sha256' => $hash])
            ->assertStatus(409);

        $pending = DB::table('file_assets')->where('id', $uploadId)->firstOrFail();
        $this->assertSame('pending', $pending->status);
        $this->assertNull($pending->ready_at);
        $this->assertFalse(Storage::disk('s3')->exists(str_replace('upload-reservations/', 'assets/', $reservationKey)));

        Storage::disk('s3')->put($reservationKey, $bytes);
        $retried = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson("/api/v1/uploads/{$uploadId}/complete", ['sha256' => $hash])
            ->assertOk();

        $this->assertSame('ready', $retried->json('status'));
        $ready = DB::table('file_assets')->where('id', $uploadId)->firstOrFail();
        $this->assertSame('ready', $ready->status);
        $this->assertSame($hash, $ready->sha256);
        $this->assertFalse(Storage::disk('s3')->exists($reservationKey));
        $this->assertSame($hash, hash('sha256', (string) Storage::disk('s3')->get((string) $ready->storage_key)));
    }

    public function test_database_failure_after_materialization_rolls_back_ready_state_and_removes_final_object(): void
    {
        $actor = FoundationSchema::actor();
        $bytes = $this->pngBytes();
        $hash = hash('sha256', $bytes);

        $presign = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->postJson('/api/v1/uploads/presign', [
                'purpose' => 'staff_photo',
                'filename' => 'rollback.png',
                'declared_mime' => 'image/png',
                'size_bytes' => strlen($bytes),
                'sha256' => $hash,
                'parent_type' => 'organization',
                'parent_id' => $actor['organization_id'],
            ])
            ->assertCreated();

        $uploadId = (string) $presign->json('upload_id');
        $reservationKey = (string) DB::table('file_assets')->where('id', $uploadId)->value('storage_key');
        $finalKey = str_replace('upload-reservations/', 'assets/', $reservationKey);
        Storage::disk('s3')->put($reservationKey, $bytes);

        DB::unprepared('DROP TRIGGER IF EXISTS test_fail_upload_ready_transition ON file_assets');
        DB::unprepared('DROP FUNCTION IF EXISTS test_fail_upload_ready_transition()');
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION test_fail_upload_ready_transition() RETURNS trigger AS $$
            BEGIN
                IF NEW.status = 'ready' THEN
                    RAISE EXCEPTION 'injected upload ready-state persistence failure';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER test_fail_upload_ready_transition
            BEFORE UPDATE OF status ON file_assets
            FOR EACH ROW EXECUTE FUNCTION test_fail_upload_ready_transition()
            SQL);

        try {
            $response = $this->withSession(['auth_session_id' => $actor['session_id']])
                ->withHeader('Idempotency-Key', (string) Str::uuid7())
                ->postJson("/api/v1/uploads/{$uploadId}/complete", ['sha256' => $hash]);

            $response->assertServerError();
        } finally {
            DB::unprepared('DROP TRIGGER IF EXISTS test_fail_upload_ready_transition ON file_assets');
            DB::unprepared('DROP FUNCTION IF EXISTS test_fail_upload_ready_transition()');
        }

        $asset = DB::table('file_assets')->where('id', $uploadId)->firstOrFail();
        $this->assertSame('pending', $asset->status);
        $this->assertNull($asset->ready_at);
        $this->assertSame($reservationKey, $asset->storage_key);
        $this->assertTrue(Storage::disk('s3')->exists($reservationKey));
        $this->assertFalse(Storage::disk('s3')->exists($finalKey));
    }

    public function test_storage_availability_failure_keeps_upload_pending_and_retryable(): void
    {
        $actor = FoundationSchema::actor();
        $reservation = $this->reserveStaffPhoto($actor, 'availability-failure.png', $this->pngBytes());
        $disk = \Mockery::mock(Filesystem::class);
        $disk->shouldReceive('exists')->once()->with($reservation['reservation_key'])
            ->andThrow(new \RuntimeException('synthetic storage availability failure'));
        Storage::shouldReceive('disk')->once()->with('s3')->andReturn($disk);

        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/uploads/'.$reservation['upload_id'].'/complete', ['sha256' => $reservation['hash']])
            ->assertStatus(409);

        $asset = DB::table('file_assets')->where('id', $reservation['upload_id'])->firstOrFail();
        $this->assertSame('pending', $asset->status);
        $this->assertSame($reservation['reservation_key'], $asset->storage_key);
        $this->assertNull($asset->ready_at);
        $this->assertTrue($this->s3->doesObjectExist($this->bucket, $reservation['reservation_key']));
        $this->assertFalse($this->s3->doesObjectExist($this->bucket, $reservation['final_key']));
    }

    public function test_storage_read_failure_keeps_upload_pending_and_retryable(): void
    {
        $actor = FoundationSchema::actor();
        $reservation = $this->reserveStaffPhoto($actor, 'read-failure.png', $this->pngBytes());
        $disk = \Mockery::mock(Filesystem::class);
        $disk->shouldReceive('exists')->once()->with($reservation['reservation_key'])->andReturn(true);
        $disk->shouldReceive('get')->once()->with($reservation['reservation_key'])
            ->andThrow(new \RuntimeException('synthetic storage read failure'));
        Storage::shouldReceive('disk')->twice()->with('s3')->andReturn($disk);

        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/uploads/'.$reservation['upload_id'].'/complete', ['sha256' => $reservation['hash']])
            ->assertStatus(409);

        $asset = DB::table('file_assets')->where('id', $reservation['upload_id'])->firstOrFail();
        $this->assertSame('pending', $asset->status);
        $this->assertSame($reservation['reservation_key'], $asset->storage_key);
        $this->assertNull($asset->ready_at);
        $this->assertTrue($this->s3->doesObjectExist($this->bucket, $reservation['reservation_key']));
        $this->assertFalse($this->s3->doesObjectExist($this->bucket, $reservation['final_key']));
    }

    public function test_materialization_write_failure_removes_partial_final_object_and_preserves_reservation(): void
    {
        $actor = FoundationSchema::actor();
        $bytes = $this->pngBytes();
        $reservation = $this->reserveStaffPhoto($actor, 'write-failure.png', $bytes);
        $disk = \Mockery::mock(Filesystem::class);
        $disk->shouldReceive('exists')->once()->with($reservation['reservation_key'])->andReturn(true);
        $disk->shouldReceive('get')->once()->with($reservation['reservation_key'])->andReturn($bytes);
        $disk->shouldReceive('put')->once()->with($reservation['final_key'], $bytes)
            ->andReturnUsing(function (string $key, string $content): never {
                $this->s3->putObject(['Bucket' => $this->bucket, 'Key' => $key, 'Body' => $content]);
                throw new \RuntimeException('synthetic materialization write failure');
            });
        $disk->shouldReceive('delete')->once()->with($reservation['final_key'])
            ->andReturnUsing(function (string $key): bool {
                $this->s3->deleteObject(['Bucket' => $this->bucket, 'Key' => $key]);

                return true;
            });
        Storage::shouldReceive('disk')->times(4)->with('s3')->andReturn($disk);

        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/uploads/'.$reservation['upload_id'].'/complete', ['sha256' => $reservation['hash']])
            ->assertStatus(409);

        $asset = DB::table('file_assets')->where('id', $reservation['upload_id'])->firstOrFail();
        $this->assertSame('pending', $asset->status);
        $this->assertSame($reservation['reservation_key'], $asset->storage_key);
        $this->assertNull($asset->ready_at);
        $this->assertTrue($this->s3->doesObjectExist($this->bucket, $reservation['reservation_key']));
        $this->assertFalse($this->s3->doesObjectExist($this->bucket, $reservation['final_key']));
    }

    public function test_materialization_verification_read_failure_removes_final_object_and_preserves_reservation(): void
    {
        $actor = FoundationSchema::actor();
        $bytes = $this->pngBytes();
        $reservation = $this->reserveStaffPhoto($actor, 'verification-failure.png', $bytes);
        $disk = \Mockery::mock(Filesystem::class);
        $disk->shouldReceive('exists')->once()->with($reservation['reservation_key'])->andReturn(true);
        $disk->shouldReceive('get')->once()->with($reservation['reservation_key'])->andReturn($bytes);
        $disk->shouldReceive('put')->once()->with($reservation['final_key'], $bytes)
            ->andReturnUsing(function (string $key, string $content): bool {
                $this->s3->putObject(['Bucket' => $this->bucket, 'Key' => $key, 'Body' => $content]);

                return true;
            });
        $disk->shouldReceive('get')->once()->with($reservation['final_key'])
            ->andThrow(new \RuntimeException('synthetic materialization verification read failure'));
        $disk->shouldReceive('delete')->once()->with($reservation['final_key'])
            ->andReturnUsing(function (string $key): bool {
                $this->s3->deleteObject(['Bucket' => $this->bucket, 'Key' => $key]);

                return true;
            });
        Storage::shouldReceive('disk')->times(5)->with('s3')->andReturn($disk);

        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/uploads/'.$reservation['upload_id'].'/complete', ['sha256' => $reservation['hash']])
            ->assertStatus(409);

        $asset = DB::table('file_assets')->where('id', $reservation['upload_id'])->firstOrFail();
        $this->assertSame('pending', $asset->status);
        $this->assertSame($reservation['reservation_key'], $asset->storage_key);
        $this->assertNull($asset->ready_at);
        $this->assertTrue($this->s3->doesObjectExist($this->bucket, $reservation['reservation_key']));
        $this->assertFalse($this->s3->doesObjectExist($this->bucket, $reservation['final_key']));
    }

    public function test_expired_upload_reservation_sweeper_rejects_stale_pending_rows_and_preserves_fresh_and_ready_assets(): void
    {
        $actor = FoundationSchema::actor();
        $expired = $this->reserveStaffPhoto($actor, 'expired-sweeper.png', $this->pngBytes());
        $fresh = $this->reserveStaffPhoto($actor, 'fresh-sweeper.png', $this->pngBytes());
        $ready = $this->reserveStaffPhoto($actor, 'ready-sweeper.png', $this->pngBytes());

        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/uploads/'.$ready['upload_id'].'/complete', ['sha256' => $ready['hash']])
            ->assertOk();

        DB::table('file_assets')->where('id', $expired['upload_id'])->update([
            'created_at' => now()->subMinutes(16),
        ]);
        DB::table('file_assets')->where('id', $ready['upload_id'])->update([
            'created_at' => now()->subMinutes(16),
        ]);

        $exit = Artisan::call('uploads:reservations:expire', ['--limit' => 100]);
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('UPLOAD_RESERVATIONS_CANDIDATES=1', $output);
        $this->assertStringContainsString('UPLOAD_RESERVATIONS_EXPIRED=1', $output);
        $this->assertStringContainsString('UPLOAD_RESERVATIONS_FAILED=0', $output);

        $this->assertSame('rejected', DB::table('file_assets')->where('id', $expired['upload_id'])->value('status'));
        $this->assertSame('pending', DB::table('file_assets')->where('id', $fresh['upload_id'])->value('status'));
        $this->assertSame('ready', DB::table('file_assets')->where('id', $ready['upload_id'])->value('status'));
        $this->assertFalse(Storage::disk('s3')->exists($expired['reservation_key']));
        $this->assertTrue(Storage::disk('s3')->exists($fresh['reservation_key']));
        $readyKey = (string) DB::table('file_assets')->where('id', $ready['upload_id'])->value('storage_key');
        $this->assertTrue(Storage::disk('s3')->exists($readyKey));
    }

    public function test_expired_upload_reservation_cleanup_failure_keeps_pending_row_retryable(): void
    {
        $actor = FoundationSchema::actor();
        $reservation = $this->reserveStaffPhoto($actor, 'retry-sweeper.png', $this->pngBytes());
        DB::table('file_assets')->where('id', $reservation['upload_id'])->update([
            'created_at' => now()->subMinutes(16),
        ]);

        $attempts = 0;
        $disk = \Mockery::mock(Filesystem::class);
        $disk->shouldReceive('delete')
            ->twice()
            ->with($reservation['reservation_key'])
            ->andReturnUsing(function (string $key) use (&$attempts): bool {
                $attempts++;
                if ($attempts === 1) {
                    return false;
                }

                $this->s3->deleteObject(['Bucket' => $this->bucket, 'Key' => $key]);

                return true;
            });
        Storage::shouldReceive('disk')->twice()->with('s3')->andReturn($disk);

        $firstExit = Artisan::call('uploads:reservations:expire', ['--limit' => 100]);
        $this->assertSame(1, $firstExit);
        $this->assertSame('pending', DB::table('file_assets')->where('id', $reservation['upload_id'])->value('status'));
        $this->assertTrue($this->s3->doesObjectExist($this->bucket, $reservation['reservation_key']));

        $secondExit = Artisan::call('uploads:reservations:expire', ['--limit' => 100]);
        $this->assertSame(0, $secondExit);
        $this->assertSame('rejected', DB::table('file_assets')->where('id', $reservation['upload_id'])->value('status'));
        $this->assertFalse($this->s3->doesObjectExist($this->bucket, $reservation['reservation_key']));
    }

    /** @param array{organization_id:string,user_id:string,membership_id:string,session_id:string} $actor
     * @return array{upload_id:string,reservation_key:string,final_key:string,hash:string}
     */
    public function test_crm_attachment_policy_rejects_unapproved_mime_and_oversized_files(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach (['sales_leads.create', 'sales_leads.edit', 'crm_attachments.manage'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $lead = app(SalesLeadService::class)->create($actor['session_id'], [
            'first_name' => 'Walidacja', 'last_name' => 'CRM', 'phone' => '500123986',
        ], (string) Str::uuid7());
        $this->withSession(['auth_session_id' => $actor['session_id']])->postJson('/api/v1/uploads/presign', [
            'purpose' => 'crm_attachment', 'filename' => 'niebezpieczny.exe', 'declared_mime' => 'application/octet-stream',
            'size_bytes' => 12, 'sha256' => hash('sha256', 'bad'), 'parent_type' => 'sales_lead', 'parent_id' => $lead['id'],
        ])->assertUnprocessable();
        $this->withSession(['auth_session_id' => $actor['session_id']])->postJson('/api/v1/uploads/presign', [
            'purpose' => 'crm_attachment', 'filename' => 'za-duzy.pdf', 'declared_mime' => 'application/pdf',
            'size_bytes' => 15 * 1024 * 1024 + 1, 'sha256' => hash('sha256', 'oversized'),
            'parent_type' => 'sales_lead', 'parent_id' => $lead['id'],
        ])->assertUnprocessable();
        $this->assertSame(0, DB::table('file_assets')->where('organization_id', $actor['organization_id'])
            ->where('purpose', 'crm_attachment')->count());
    }

    public function test_crm_attachment_upload_is_parent_bound_audited_downloaded_and_physically_deleted(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach (['sales_leads.create', 'sales_leads.view', 'sales_leads.edit', 'crm_attachments.view', 'crm_attachments.manage'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $lead = app(\App\Modules\SalesCrm\SalesLeadService::class)->create($actor['session_id'], [
            'first_name' => 'Załącznik', 'last_name' => 'CRM', 'phone' => '500123987',
        ], (string) Str::uuid7());
        $bytes = $this->pngBytes();
        $hash = hash('sha256', $bytes);
        $presign = $this->withSession(['auth_session_id' => $actor['session_id']])->postJson('/api/v1/uploads/presign', [
            'purpose' => 'crm_attachment', 'filename' => 'dowod.png', 'declared_mime' => 'image/png',
            'size_bytes' => strlen($bytes), 'sha256' => $hash, 'parent_type' => 'sales_lead', 'parent_id' => $lead['id'],
        ])->assertCreated();
        $uploadId = (string) $presign->json('upload_id');
        $reservationKey = (string) DB::table('file_assets')->where('id', $uploadId)->value('storage_key');
        Storage::disk('s3')->put($reservationKey, $bytes);
        $this->withSession(['auth_session_id' => $actor['session_id']])->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/uploads/'.$uploadId.'/complete', ['sha256' => $hash])->assertOk();
        $records = app(CrmRecordNotesService::class);
        $listed = $records->attachments($actor['session_id'], 'sales_lead', $lead['id'])['data'];
        $this->assertCount(1, $listed);
        $this->assertSame('dowod.png', $listed[0]['filename']);
        $createdEvent = DB::table('crm_record_attachment_events')->where('attachment_id', $uploadId)->where('event_type', 'created')->firstOrFail();
        $this->assertSame($actor['membership_id'], $createdEvent->actor_membership_id);
        $this->assertNotNull($createdEvent->occurred_at);

        $download = $records->download($actor['session_id'], 'sales_lead', $lead['id'], $uploadId);
        $this->assertSame($bytes, $download['bytes']);
        $this->assertArrayNotHasKey('storage_key', $listed[0]);
        $this->assertArrayNotHasKey('storage_disk', $listed[0]);
        $asset = DB::table('file_assets')->where('id', $uploadId)->firstOrFail();
        $key = (string) $asset->storage_key;
        $records->deleteAttachment($actor['session_id'], 'sales_lead', $lead['id'], $uploadId, (string) Str::uuid7());
        $this->assertFalse(Storage::disk('s3')->exists($key));
        $this->assertNotNull(DB::table('file_assets')->where('id', $uploadId)->value('deleted_at'));
        $this->assertSame(1, DB::table('crm_record_attachment_events')->where('attachment_id', $uploadId)->where('event_type', 'deleted')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'crm.attachment.deleted')->where('entity_id', $uploadId)->count());
    }

    public function test_lead_retention_anonymization_redacts_notes_and_physically_removes_crm_attachments(): void
    {
        $actor = FoundationSchema::actorWithSalesCrm();
        foreach (['sales_leads.create', 'sales_leads.view', 'sales_leads.edit', 'sales_leads.archive', 'sales_leads.privacy.manage',
            'crm_notes.view', 'crm_notes.manage', 'crm_attachments.view', 'crm_attachments.manage'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $lead = app(\App\Modules\SalesCrm\SalesLeadService::class)->create($actor['session_id'], [
            'first_name' => 'Retencja', 'last_name' => 'A28', 'phone' => '500123985',
        ], (string) Str::uuid7());
        $records = app(\App\Modules\SalesCrm\CrmRecordNotesService::class);
        $note = $records->addNote($actor['session_id'], 'sales_lead', $lead['id'], 'Treść do anonimizacji', (string)Str::uuid7());
        $bytes = $this->pngBytes();
        $hash = hash('sha256', $bytes);
        $presign = $this->withSession(['auth_session_id' => $actor['session_id']])->postJson('/api/v1/uploads/presign', [
            'purpose' => 'crm_attachment', 'filename' => 'retencja.png', 'declared_mime' => 'image/png',
            'size_bytes' => strlen($bytes), 'sha256' => $hash, 'parent_type' => 'sales_lead', 'parent_id' => $lead['id'],
        ])->assertCreated();
        $uploadId = (string)$presign->json('upload_id');
        $asset = DB::table('file_assets')->where('id', $uploadId)->firstOrFail();
        $storageKey = (string)$asset->storage_key;
        Storage::disk('s3')->put($storageKey, $bytes);
        $this->withSession(['auth_session_id' => $actor['session_id']])->withHeader('Idempotency-Key', (string)Str::uuid7())
            ->postJson('/api/v1/uploads/'.$uploadId.'/complete', ['sha256' => $hash])->assertOk();

        $privacy = app(SalesLeadPrivacyService::class);
        $archived = $privacy->archive($actor['session_id'], $lead['id'], 'retention_test', (string)Str::uuid7(), '"v1"');
        DB::table('sales_leads')->where('organization_id', $actor['organization_id'])->where('id', $lead['id'])
            ->update(['archived_at' => now()->subMonths(3)]);
        $privacy->updatePolicy($actor['session_id'], [
            'retention_months' => 1, 'policy_reference' => 'OSK-PRIVACY-A28', 'effective_at' => '2026-01-01T00:00:00Z',
        ], 0, (string)Str::uuid7());
        $privacy->anonymize($actor['session_id'], $lead['id'], 'retention_elapsed', (int)$archived['version'], (string)Str::uuid7());

        $this->assertFalse(Storage::disk('s3')->exists($storageKey));
        $this->assertNotNull(DB::table('crm_record_attachments')->where('id', $uploadId)->value('deleted_at'));
        $this->assertNotNull(DB::table('file_assets')->where('id', $uploadId)->value('deleted_at'));
        $noteProjection = $records->notes($actor['session_id'], 'sales_lead', $lead['id'])['data'];
        $this->assertSame('[Treść zanonimizowana]', $noteProjection[0]['body']);
        $this->assertTrue($noteProjection[0]['redacted']);
        $this->assertSame(2, DB::table('crm_record_note_events')->where('note_id', $note['id'])->count());
        $this->assertSame(1, DB::table('crm_record_attachment_events')->where('attachment_id', $uploadId)->where('event_type', 'deleted')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'crm.attachment.deleted')->where('entity_id', $uploadId)->count());
    }

    private function reserveStaffPhoto(array $actor, string $filename, string $bytes): array
    {
        $hash = hash('sha256', $bytes);
        $presign = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->postJson('/api/v1/uploads/presign', [
                'purpose' => 'staff_photo',
                'filename' => $filename,
                'declared_mime' => 'image/png',
                'size_bytes' => strlen($bytes),
                'sha256' => $hash,
                'parent_type' => 'organization',
                'parent_id' => $actor['organization_id'],
            ])->assertCreated();
        $uploadId = (string) $presign->json('upload_id');
        $reservationKey = (string) DB::table('file_assets')->where('id', $uploadId)->value('storage_key');
        Storage::disk('s3')->put($reservationKey, $bytes);

        return [
            'upload_id' => $uploadId,
            'reservation_key' => $reservationKey,
            'final_key' => str_replace('upload-reservations/', 'assets/', $reservationKey),
            'hash' => $hash,
        ];
    }

    /** @param array{organization_id:string,user_id:string,membership_id:string,session_id:string} $actor */
    private function paperFormalDocument(array $actor, string $instructorId): string
    {
        $studentId = (string) Str::uuid7();
        DB::table('students')->insert([
            'id' => $studentId,
            'organization_id' => $actor['organization_id'],
            'first_name' => 'Anna',
            'last_name' => 'Nowak',
            'birth_date' => '1990-05-17',
            'no_pesel_declared' => true,
            'version' => 1,
            'created_at' => now()->subMonth(),
            'updated_at' => now()->subMonth(),
        ]);

        $categoryId = (string) DB::table('driving_categories')->where('code', 'B')->value('id');
        $courseId = (string) Str::uuid7();
        DB::table('course_enrollments')->insert([
            'id' => $courseId,
            'organization_id' => $actor['organization_id'],
            'student_id' => $studentId,
            'training_type' => 'basic',
            'driving_category_id' => $categoryId,
            'started_at' => now()->subDays(10),
            'lead_instructor_id' => $instructorId,
            'training_stage' => 'theory',
            'version' => 1,
            'requirements_revision' => 1,
            'document_mode' => 'paper',
            'document_mode_selected_at' => now()->subDays(11),
            'document_mode_selected_by_user_id' => $actor['user_id'],
            'created_at' => now()->subDays(12),
            'updated_at' => now()->subDays(10),
        ]);

        $template = DB::table('formal_training_document_templates')
            ->where('document_type', 'training_record_card')
            ->firstOrFail();

        $canonicalAssetId = (string) Str::uuid7();
        $canonicalBytes = $this->pdfBytes();
        $canonicalHash = hash('sha256', $canonicalBytes);
        DB::table('file_assets')->insert([
            'id' => $canonicalAssetId,
            'organization_id' => $actor['organization_id'],
            'storage_disk' => 's3',
            'storage_key' => 'server-generated/'.$canonicalAssetId,
            'original_filename' => 'training-record.pdf',
            'mime_type_declared' => 'application/pdf',
            'mime_type_detected' => 'application/pdf',
            'size_bytes' => strlen($canonicalBytes),
            'sha256' => $canonicalHash,
            'purpose' => 'formal_training_document',
            'status' => 'ready',
            'created_by_user_id' => $actor['user_id'],
            'created_at' => now(),
            'ready_at' => now(),
            'deleted_at' => null,
        ]);

        $documentId = (string) Str::uuid7();
        DB::table('formal_training_documents')->insert([
            'id' => $documentId,
            'organization_id' => $actor['organization_id'],
            'course_enrollment_id' => $courseId,
            'document_type' => 'training_record_card',
            'revision' => 1,
            'document_mode_snapshot' => 'paper',
            'formal_training_document_template_id' => (string) $template->id,
            'template_version_snapshot' => (string) $template->template_version,
            'renderer_version_snapshot' => (string) $template->renderer_version,
            'template_hash_snapshot' => (string) $template->template_content_hash,
            'course_version_snapshot' => 1,
            'requirements_revision_snapshot' => 1,
            'evidence_bundle_hash' => hash('sha256', 'evidence-'.$documentId),
            'asset_id' => $canonicalAssetId,
            'content_hash' => $canonicalHash,
            'approved_by_user_id' => $actor['user_id'],
            'approved_at' => now(),
            'generated_by_user_id' => $actor['user_id'],
            'generated_at' => now(),
            'created_at' => now(),
        ]);

        return $documentId;
    }

    private function staffProfile(string $organizationId, string $firstName, string $lastName): string
    {
        $id = (string) Str::uuid7();
        DB::table('staff_profiles')->insert([
            'id' => $id,
            'organization_id' => $organizationId,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email_normalized' => strtolower($id).'@example.test',
            'authorization_number' => 'INSTR-'.$id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function pngBytes(): string
    {
        $signature = "\x89PNG\r\n\x1a\n";
        $ihdr = pack('NNCCCCC', 1, 1, 8, 2, 0, 0, 0);
        $scanline = "\x00\xff\x00\x00";

        return $signature
            .$this->pngChunk('IHDR', $ihdr)
            .$this->pngChunk('IDAT', gzcompress($scanline))
            .$this->pngChunk('IEND', '');
    }

    private function pngChunk(string $type, string $data): string
    {
        return pack('N', strlen($data))
            .$type
            .$data
            .pack('N', crc32($type.$data));
    }

    private function pdfBytes(): string
    {
        return "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<<>>\n%%EOF\n";
    }

    private function s3Client(): S3Client
    {
        $configuration = config('filesystems.disks.s3');
        if (! is_array($configuration)) {
            throw new \LogicException('S3 test configuration is unavailable.');
        }

        return new S3Client([
            'version' => 'latest',
            'region' => (string) ($configuration['region'] ?? 'us-east-1'),
            'credentials' => [
                'key' => (string) ($configuration['key'] ?? 'test'),
                'secret' => (string) ($configuration['secret'] ?? 'test'),
            ],
            'endpoint' => (string) ($configuration['endpoint'] ?? 'http://localhost:5000'),
            'use_path_style_endpoint' => true,
        ]);
    }

    private function clearBucket(): void
    {
        $objects = $this->s3->listObjectsV2(['Bucket' => $this->bucket])['Contents'] ?? [];
        if ($objects === []) {
            return;
        }

        $this->s3->deleteObjects([
            'Bucket' => $this->bucket,
            'Delete' => [
                'Objects' => array_values(array_map(
                    static fn (array $object): array => ['Key' => (string) $object['Key']],
                    $objects,
                )),
                'Quiet' => true,
            ],
        ]);
    }
}
