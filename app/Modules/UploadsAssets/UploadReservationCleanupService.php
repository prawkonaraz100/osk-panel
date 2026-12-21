<?php

namespace App\Modules\UploadsAssets;

use App\Modules\AuditNotification\AtomicAuditOutbox;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Throwable;

final class UploadReservationCleanupService
{
    public function __construct(private readonly AtomicAuditOutbox $auditOutbox) {}

    /** @return array{candidates:int,expired:int,failed:int,limit:int,ttl_minutes:int} */
    public function expire(int $limit = 100): array
    {
        $limit = min(500, max(1, $limit));
        $ttlMinutes = min(60, max(1, (int) config('uploads.ttl_minutes', 15)));
        $cutoff = CarbonImmutable::now()->subMinutes($ttlMinutes);

        $uploadIds = DB::table('file_assets')
            ->where('status', 'pending')
            ->whereNull('deleted_at')
            ->where('created_at', '<=', $cutoff)
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        $expired = 0;
        $failed = 0;

        foreach ($uploadIds as $uploadId) {
            try {
                $didExpire = DB::transaction(function () use ($uploadId, $cutoff): bool {
                    /** @var object{id:string,organization_id:string,purpose:string,storage_key:string,storage_disk:string,status:string,created_at:string,deleted_at:?string}|null $row */
                    $row = DB::table('file_assets')
                        ->where('id', $uploadId)
                        ->lockForUpdate()
                        ->first();

                    if ($row === null
                        || $row->deleted_at !== null
                        || (string) $row->status !== 'pending'
                        || CarbonImmutable::parse((string) $row->created_at)->gt($cutoff)) {
                        return false;
                    }

                    $this->assertReservationBinding($row);
                    $disk = trim((string) $row->storage_disk);
                    if ($disk === '') {
                        throw new LogicException('Expired upload reservation has no storage disk.');
                    }

                    // Delete is idempotent. If storage or the database fails, the
                    // transaction leaves the row pending and the next run retries.
                    if (Storage::disk($disk)->delete((string) $row->storage_key) !== true) {
                        throw new RuntimeException('Expired upload reservation object could not be deleted.');
                    }

                    if ((string) $row->purpose === 'crm_attachment') {
                        DB::table('crm_record_attachments')->where('organization_id', (string) $row->organization_id)
                            ->where('file_asset_id', (string) $row->id)->whereNull('deleted_at')
                            ->update(['deleted_at' => now(), 'deleted_by_membership_id' => null]);
                    }

                    $updated = DB::table('file_assets')
                        ->where('organization_id', (string) $row->organization_id)
                        ->where('id', (string) $row->id)
                        ->where('status', 'pending')
                        ->whereNull('deleted_at')
                        ->update(['status' => 'rejected']);

                    if ($updated !== 1) {
                        throw new RuntimeException('Expired upload reservation state changed during cleanup.');
                    }

                    $this->auditOutbox->recordOrganizationSystemEvent(
                        (string) $row->organization_id,
                        'uploads.reservation.expired',
                        'file_asset',
                        (string) $row->id,
                        (string) Str::uuid7(),
                        ['fields' => ['status'], 'state' => 'pending'],
                        ['fields' => ['status'], 'state' => 'rejected'],
                        'reservation_expired',
                    );

                    return true;
                });

                if ($didExpire) {
                    $expired++;
                }
            } catch (Throwable) {
                // Keep failures retryable; never mark an asset rejected before
                // its reservation object has been safely removed.
                $failed++;
            }
        }

        return [
            'candidates' => $uploadIds->count(),
            'expired' => $expired,
            'failed' => $failed,
            'limit' => $limit,
            'ttl_minutes' => $ttlMinutes,
        ];
    }

    /** @param object{id:string,organization_id:string,purpose:string,storage_key:string} $row */
    private function assertReservationBinding(object $row): void
    {
        $segments = explode('/', (string) $row->storage_key);
        $allowedPurposes = [
            'formal_training_signed_scan',
            'staff_photo',
            'vehicle_photo',
            'vehicle_document',
            'crm_attachment',
        ];

        if (count($segments) !== 6
            || $segments[0] !== 'upload-reservations'
            || $segments[1] !== (string) $row->organization_id
            || $segments[2] !== (string) $row->purpose
            || ! in_array($segments[2], $allowedPurposes, true)
            || preg_match('/^[a-z_]+$/', $segments[3]) !== 1
            || ! Str::isUuid($segments[4])
            || $segments[5] !== (string) $row->id) {
            throw new LogicException('Expired upload reservation storage binding is invalid.');
        }
    }
}
