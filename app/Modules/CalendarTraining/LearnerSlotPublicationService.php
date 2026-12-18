<?php

namespace App\Modules\CalendarTraining;

use App\Modules\AuditNotification\AtomicAuditOutbox;
use App\Modules\ResourcesCore\ResourceDomainException;
use App\Modules\ResourcesCore\ResourceIdempotency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class LearnerSlotPublicationService
{
    public function __construct(
        private readonly AvailabilityScopeAuthorizer $scopeAuthorizer,
        private readonly LearnerBookingFeatureAccess $featureAccess,
        private readonly LearnerSlotPublicationPreflight $preflight,
        private readonly ScheduleClaimService $claims,
        private readonly ResourceIdempotency $idempotency,
        private readonly AtomicAuditOutbox $audit,
    ) {}

    /**
     * Staff management projection, not a guarantee of learner eligibility.
     * An unwithdrawn publication may be stale or temporarily unavailable.
     *
     * @return array{slot_id:string,slot_version:int,publication:?array<string,mixed>,matches_slot_version:bool}
     */
    public function inspect(string $sessionId, string $slotId): array
    {
        $membership = $this->scopeAuthorizer->membership($sessionId);
        if (! $this->featureAccess->isEnabledForOrganization($membership['organization_id'])) {
            throw ResourceDomainException::notFound();
        }
        if (! Str::isUuid($slotId)) {
            throw ResourceDomainException::notFound();
        }

        return DB::transaction(function () use ($sessionId, $slotId, $membership): array {
            $slot = DB::table('availability_slots')
                ->where('organization_id', $membership['organization_id'])
                ->where('id', $slotId)
                ->sharedLock()
                ->first();
            if ($slot === null) {
                throw ResourceDomainException::notFound();
            }
            $actor = $this->scopeAuthorizer->requireTarget($sessionId, $slot, $slot->instructor_id === null ? null : (string) $slot->instructor_id);
            if ($actor['id'] !== $membership['id'] || $actor['organization_id'] !== $membership['organization_id']) {
                throw ResourceDomainException::notFound();
            }
            if (! Schema::hasTable('learner_slot_publications')) {
                throw new ResourceDomainException('LEARNER_PUBLICATION_UNAVAILABLE', 503, 'Learner publication schema is not available.');
            }
            $row = DB::table('learner_slot_publications')
                ->where('organization_id', $actor['organization_id'])
                ->where('availability_slot_id', $slotId)
                ->whereNull('withdrawn_at')
                ->first();

            return [
                'slot_id' => $slotId,
                'slot_version' => (int) $slot->version,
                'publication' => $row === null ? null : $this->present($row),
                'matches_slot_version' => $row !== null && (int) $row->slot_version === (int) $slot->version,
            ];
        });
    }

    /** @return array<string,mixed> */
    public function publish(
        string $sessionId,
        string $slotId,
        string $categoryId,
        int $expectedVersion,
        string $idempotencyKey,
        string $requestId,
    ): array {
        return $this->command($sessionId, $slotId, 'publish', [
            'category_id' => $categoryId,
            'slot_version' => $expectedVersion,
        ], $idempotencyKey, function (array $actor, \stdClass $slot) use ($sessionId, $slotId, $categoryId, $expectedVersion, $requestId): array {
            $this->claims->lockAvailabilityPublicationResources(
                $actor['organization_id'],
                $slot->instructor_id === null ? null : (string) $slot->instructor_id,
                $slot->vehicle_id === null ? null : (string) $slot->vehicle_id,
                $slot->location_id === null ? null : (string) $slot->location_id,
            );
            $this->preflight->preview($sessionId, $slotId, $categoryId, $expectedVersion);

            $current = $this->current($actor['organization_id'], $slotId);
            if ($current !== null && (int) $current->slot_version === $expectedVersion
                && (string) $current->driving_category_id === $categoryId) {
                return $this->present($current);
            }
            if ($current !== null) {
                $this->withdrawRow($actor, $current, $requestId);
            }

            $id = (string) Str::uuid7();
            DB::table('learner_slot_publications')->insert([
                'id' => $id,
                'organization_id' => $actor['organization_id'],
                'availability_slot_id' => $slotId,
                'slot_version' => $expectedVersion,
                'driving_category_id' => $categoryId,
                'published_by_membership_id' => $actor['id'],
                'published_at' => now(),
                'withdrawn_by_membership_id' => null,
                'withdrawn_at' => null,
            ]);
            $this->audit->recordOrganizationEvent(
                $actor['organization_id'], $actor['id'], $actor['user_id'],
                'availability.learner_publication.published', 'learner_slot_publication', $id, $requestId,
                ['fields' => [], 'state' => 'absent'],
                ['fields' => ['availability_slot_id', 'slot_version', 'driving_category_id'], 'state' => 'published'],
            );

            return $this->present(DB::table('learner_slot_publications')->where('id', $id)->firstOrFail());
        });
    }

    /**
     * Withdraw the exact offer, not whatever offer happens to be current.
     * Staff can close stale, expired or booked publications without reopening slots.
     *
     * @return array<string,mixed>
     */
    public function withdraw(string $sessionId, string $slotId, string $publicationId, string $idempotencyKey, string $requestId): array
    {
        return $this->command($sessionId, $slotId, 'withdraw', [
            'publication_id' => $publicationId,
        ], $idempotencyKey, function (array $actor, \stdClass $slot) use ($publicationId, $requestId): array {
            if (! Str::isUuid($publicationId)) {
                throw ResourceDomainException::notFound();
            }
            $row = DB::table('learner_slot_publications')
                ->where('organization_id', $actor['organization_id'])
                ->where('availability_slot_id', $slot->id)
                ->where('id', $publicationId)
                ->lockForUpdate()
                ->first();
            if ($row === null) {
                throw ResourceDomainException::notFound();
            }
            if ($row->withdrawn_at === null) {
                $this->withdrawRow($actor, $row, $requestId);
            }

            return $this->present(DB::table('learner_slot_publications')->where('id', $publicationId)->firstOrFail());
        });
    }

    /**
     * Publish a bounded set of selected learner offers as one all-or-nothing command.
     *
     * @param  list<array{slot_id:string,slot_version:int,driving_category_id:string}>  $items
     * @return array{count:int,publications:list<array<string,mixed>>}
     */
    public function publishMany(string $sessionId, array $items, string $idempotencyKey, string $requestId): array
    {
        $membership = $this->scopeAuthorizer->membership($sessionId);
        if (! $this->featureAccess->isEnabledForOrganization($membership['organization_id'])) {
            throw ResourceDomainException::notFound();
        }

        $ordered = $items;
        usort($ordered, static fn (array $left, array $right): int => strcmp($left['slot_id'], $right['slot_id']));

        // Recheck target authorization before the batch idempotency replay path.
        foreach ($ordered as $item) {
            $this->inspect($sessionId, $item['slot_id']);
        }

        return DB::transaction(function () use ($sessionId, $membership, $ordered, $idempotencyKey, $requestId): array {
            $result = $this->idempotency->execute(
                $membership['organization_id'],
                'availability.learner_publication.bulk_publish',
                $idempotencyKey,
                ['membership_id' => $membership['id'], 'user_id' => $membership['user_id'], 'items' => $ordered],
                function () use ($sessionId, $ordered, $requestId): array {
                    $publications = [];
                    foreach ($ordered as $item) {
                        $publications[] = $this->publish(
                            $sessionId,
                            $item['slot_id'],
                            $item['driving_category_id'],
                            $item['slot_version'],
                            (string) Str::uuid7(),
                            $requestId,
                        );
                    }

                    return [
                        'status' => 200,
                        'resource_type' => 'learner_slot_publication_batch',
                        'resource_id' => (string) Str::uuid7(),
                        'body' => ['count' => count($publications), 'publications' => $publications],
                    ];
                },
            );

            /** @var array{count:int,publications:list<array<string,mixed>>} $body */
            $body = $result['body'];

            return $body;
        });
    }

    /**
     * Lock tenant, durable session, membership and slot before idempotency lookup.
     * Authorization is checked on replay as well as on the initial write.
     *
     * @param  array<string,mixed>  $payload
     * @param  callable(array{id:string,organization_id:string,user_id:string,status:string,is_owner:bool,version:int,authorization_version:int},\stdClass):array<string,mixed>  $operation
     * @return array<string,mixed>
     */
    private function command(string $sessionId, string $slotId, string $action, array $payload, string $key, callable $operation): array
    {
        $snapshot = $this->scopeAuthorizer->membership($sessionId);
        if (! $this->featureAccess->isEnabledForOrganization($snapshot['organization_id'])) {
            throw ResourceDomainException::notFound();
        }
        if (! Str::isUuid($slotId)) {
            throw ResourceDomainException::notFound();
        }

        return DB::transaction(function () use ($sessionId, $slotId, $action, $payload, $key, $operation, $snapshot): array {
            DB::table('organizations')->where('id', $snapshot['organization_id'])->lockForUpdate()->firstOrFail();
            DB::table('auth_sessions')->where('id', $sessionId)->lockForUpdate()->firstOrFail();
            DB::table('organization_memberships')->where('id', $snapshot['id'])->lockForUpdate()->firstOrFail();
            $slot = DB::table('availability_slots')
                ->where('organization_id', $snapshot['organization_id'])
                ->where('id', $slotId)
                ->lockForUpdate()
                ->first();
            if ($slot === null) {
                throw ResourceDomainException::notFound();
            }
            $actor = $this->scopeAuthorizer->requireTarget($sessionId, $slot, $slot->instructor_id === null ? null : (string) $slot->instructor_id);
            if ($actor['id'] !== $snapshot['id'] || $actor['organization_id'] !== $snapshot['organization_id']) {
                throw ResourceDomainException::notFound();
            }
            if (! Str::isUuid($key)) {
                throw ResourceDomainException::rule('A UUID idempotency key is required.');
            }
            if (! Schema::hasTable('learner_slot_publications')) {
                throw new ResourceDomainException('LEARNER_PUBLICATION_UNAVAILABLE', 503, 'Learner publication schema is not available.');
            }

            $body = $this->idempotency->execute(
                $actor['organization_id'],
                'availability.learner_publication.'.$action,
                $key,
                ['membership_id' => $actor['id'], 'user_id' => $actor['user_id'], 'slot_id' => $slotId, ...$payload],
                function () use ($actor, $slot, $operation): array {
                    $body = $operation($actor, $slot);

                    return ['status' => 200, 'resource_type' => 'learner_slot_publication', 'resource_id' => (string) $body['id'], 'body' => $body];
                },
            )['body'];

            // PostgreSQL JSONB does not preserve object member order on replay.
            ksort($body, SORT_STRING);

            return $body;
        });
    }

    private function current(string $organizationId, string $slotId): ?\stdClass
    {
        return DB::table('learner_slot_publications')
            ->where('organization_id', $organizationId)
            ->where('availability_slot_id', $slotId)
            ->whereNull('withdrawn_at')
            ->lockForUpdate()
            ->first();
    }

    /** @param array{id:string,organization_id:string,user_id:string,status:string,is_owner:bool,version:int,authorization_version:int} $actor */
    private function withdrawRow(array $actor, \stdClass $row, string $requestId): void
    {
        DB::table('learner_slot_publications')->where('id', $row->id)->update([
            'withdrawn_at' => now(),
            'withdrawn_by_membership_id' => $actor['id'],
        ]);
        $this->audit->recordOrganizationEvent(
            $actor['organization_id'], $actor['id'], $actor['user_id'],
            'availability.learner_publication.withdrawn', 'learner_slot_publication', (string) $row->id, $requestId,
            ['fields' => [], 'state' => 'published'],
            ['fields' => ['withdrawn_at', 'withdrawn_by_membership_id'], 'state' => 'withdrawn'],
        );
    }

    /** @return array{id:string,slot_id:string,slot_version:int,driving_category_id:string,published_at:string,withdrawn_at:?string} */
    private function present(\stdClass $row): array
    {
        return [
            'id' => (string) $row->id,
            'slot_id' => (string) $row->availability_slot_id,
            'slot_version' => (int) $row->slot_version,
            'driving_category_id' => (string) $row->driving_category_id,
            'published_at' => (string) $row->published_at,
            'withdrawn_at' => $row->withdrawn_at === null ? null : (string) $row->withdrawn_at,
        ];
    }
}
