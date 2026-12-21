<?php

namespace App\Modules\SalesCrm;

use App\Modules\AuditNotification\AtomicAuditOutbox;
use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\ResourcesCore\ResourceDomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CrmCommunicationTemplatesService
{
    private const PLACEHOLDERS = [
        'first_name',
        'last_name',
        'phone',
        'email',
        'requested_category',
        'organization_name',
        'lead_status',
        'next_follow_up_at',
    ];

    public function __construct(private readonly TenantAuthorizer $tenant, private readonly AtomicAuditOutbox $audit) {}

    /** @return array{data:list<array<string,mixed>>} */
    public function list(string $sessionId): array
    {
        $actor = $this->authorize($sessionId, 'crm_communication_templates.view');
        $rows = DB::table('crm_communication_templates')
            ->where('organization_id', $actor['organization_id'])
            ->whereNull('archived_at')
            ->orderBy('name')
            ->get();

        return ['data' => array_values($rows->map(fn ($row) => $this->project($row))->all())];
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function save(string $sessionId, ?string $templateId, array $input, string $requestId): array
    {
        $actor = $this->authorize($sessionId, 'crm_communication_templates.manage');
        $name = trim($input['name']);
        $channel = $input['channel'];
        $subject = isset($input['subject']) ? trim($input['subject']) : null;
        $body = trim($input['body']);
        $combined = $body.' '.($subject ?? '');

        preg_match_all('/\{\{\s*([a-z][a-z0-9_]*)\s*\}\}/', $combined, $matches);
        $withoutValidTokens = preg_replace('/\{\{\s*[a-z][a-z0-9_]*\s*\}\}/', '', $combined) ?? $combined;
        if (str_contains($withoutValidTokens, '{{') || str_contains($withoutValidTokens, '}}')) {
            throw ResourceDomainException::conflict('Template contains an invalid placeholder token.');
        }

        $placeholders = array_values(array_unique($matches[1]));
        sort($placeholders);
        if (array_diff($placeholders, self::PLACEHOLDERS) !== []) {
            throw ResourceDomainException::conflict('Template contains an unsupported placeholder.');
        }

        if ($channel !== 'email' && $subject !== null && $subject !== '') {
            throw ResourceDomainException::conflict('Only email templates may have a subject.');
        }

        $now = now();
        $id = $templateId ?? (string) Str::uuid7();

        return DB::transaction(function () use ($actor, $templateId, $name, $channel, $subject, $body, $placeholders, $requestId, $now, $id): array {
            $before = null;
            if ($templateId !== null) {
                $row = DB::table('crm_communication_templates')
                    ->where('organization_id', $actor['organization_id'])
                    ->where('id', $templateId)
                    ->whereNull('archived_at')
                    ->lockForUpdate()
                    ->first();

                if ($row === null) {
                    throw ResourceDomainException::notFound();
                }

                $before = $this->project($row);
                if ((int) $row->version !== request()->integer('version')) {
                    throw ResourceDomainException::conflict('Template version changed; reload before saving.');
                }

                $version = (int) $row->version + 1;
                DB::table('crm_communication_templates')
                    ->where('organization_id', $actor['organization_id'])
                    ->where('id', $id)
                    ->update([
                        'name' => $name,
                        'channel' => $channel,
                        'subject' => $subject ?: null,
                        'body' => $body,
                        'placeholders' => json_encode($placeholders, JSON_THROW_ON_ERROR),
                        'version' => $version,
                        'updated_by_membership_id' => $actor['id'],
                        'updated_at' => $now,
                    ]);
                $action = 'crm.communication_template.updated';
                $event = 'updated';
            } else {
                $version = 1;
                DB::table('crm_communication_templates')->insert([
                    'id' => $id,
                    'organization_id' => $actor['organization_id'],
                    'name' => $name,
                    'channel' => $channel,
                    'subject' => $subject ?: null,
                    'body' => $body,
                    'placeholders' => json_encode($placeholders, JSON_THROW_ON_ERROR),
                    'version' => $version,
                    'created_by_membership_id' => $actor['id'],
                    'updated_by_membership_id' => $actor['id'],
                    'created_at' => $now,
                    'updated_at' => $now,
                    'archived_at' => null,
                    'archived_by_membership_id' => null,
                ]);
                $action = 'crm.communication_template.created';
                $event = 'created';
            }

            DB::table('crm_communication_template_events')->insert([
                'id' => (string) Str::uuid7(),
                'organization_id' => $actor['organization_id'],
                'template_id' => $id,
                'event_type' => $event,
                'actor_membership_id' => $actor['id'],
                'template_version' => $version,
                'changed_fields' => json_encode(['name', 'channel', 'subject', 'body', 'placeholders'], JSON_THROW_ON_ERROR),
                'occurred_at' => $now,
            ]);

            $this->audit->recordOrganizationEvent(
                $actor['organization_id'],
                $actor['id'],
                $actor['user_id'],
                $action,
                'crm_communication_template',
                $id,
                $requestId,
                $before === null ? ['state' => 'absent'] : ['state' => 'active', 'fields' => ['name', 'channel', 'subject', 'body']],
                ['state' => 'active', 'fields' => ['name', 'channel', 'subject', 'body', 'version']],
            );

            $saved = DB::table('crm_communication_templates')
                ->where('organization_id', $actor['organization_id'])
                ->where('id', $id)
                ->first();

            if ($saved === null) {
                throw ResourceDomainException::notFound();
            }

            return $this->project($saved);
        });
    }

    /** @param array<string,mixed> $input
     * @return array{subject:?string,body:string}
     */
    public function preview(string $sessionId, array $input): array
    {
        $this->authorize($sessionId, 'crm_communication_templates.view');
        $combined = $input['body'].' '.($input['subject'] ?? '');

        preg_match_all('/\\{\\{\\s*([a-z][a-z0-9_]*)\\s*\\}\\}/', $combined, $matches);
        $withoutValidTokens = preg_replace('/\\{\\{\\s*[a-z][a-z0-9_]*\\s*\\}\\}/', '', $combined) ?? $combined;
        if (str_contains($withoutValidTokens, '{{') || str_contains($withoutValidTokens, '}}')) {
            throw ResourceDomainException::conflict('Template contains an invalid placeholder token.');
        }

        $placeholders = array_values(array_unique($matches[1]));
        if (array_diff($placeholders, self::PLACEHOLDERS) !== []) {
            throw ResourceDomainException::conflict('Template contains an unsupported placeholder.');
        }

        $values = $input['values'] ?? [];
        $render = static function (?string $text) use ($values): ?string {
            if ($text === null) {
                return null;
            }

            return preg_replace_callback(
                '/\{\{\s*([a-z][a-z0-9_]*)\s*\}\}/',
                static fn ($match) => htmlspecialchars(
                    (string) ($values[$match[1]] ?? '['.$match[1].']'),
                    ENT_QUOTES | ENT_SUBSTITUTE,
                    'UTF-8',
                ),
                $text,
            );
        };

        return [
            'subject' => $render($input['subject'] ?? null),
            'body' => (string) $render($input['body']),
        ];
    }

    /** @return array{id:string,archived:bool} */
    public function archive(string $sessionId, string $id, int $version, string $requestId): array
    {
        $actor = $this->authorize($sessionId, 'crm_communication_templates.manage');
        $now = now();

        return DB::transaction(function () use ($actor, $id, $version, $requestId, $now): array {
            $row = DB::table('crm_communication_templates')
                ->where('organization_id', $actor['organization_id'])
                ->where('id', $id)
                ->whereNull('archived_at')
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                throw ResourceDomainException::notFound();
            }

            if ((int) $row->version !== $version) {
                throw ResourceDomainException::conflict('Template version changed; reload before archiving.');
            }

            DB::table('crm_communication_templates')
                ->where('organization_id', $actor['organization_id'])
                ->where('id', $id)
                ->update([
                    'archived_at' => $now,
                    'archived_by_membership_id' => $actor['id'],
                    'updated_at' => $now,
                    'version' => $version + 1,
                ]);

            DB::table('crm_communication_template_events')->insert([
                'id' => (string) Str::uuid7(),
                'organization_id' => $actor['organization_id'],
                'template_id' => $id,
                'event_type' => 'archived',
                'actor_membership_id' => $actor['id'],
                'template_version' => $version + 1,
                'changed_fields' => json_encode(['archived_at'], JSON_THROW_ON_ERROR),
                'occurred_at' => $now,
            ]);

            $this->audit->recordOrganizationEvent(
                $actor['organization_id'],
                $actor['id'],
                $actor['user_id'],
                'crm.communication_template.archived',
                'crm_communication_template',
                $id,
                $requestId,
                ['state' => 'active', 'fields' => ['name', 'channel']],
                ['state' => 'archived', 'fields' => ['archived_at', 'version']],
            );

            return ['id' => $id, 'archived' => true];
        });
    }

    /** @return array<string,mixed> */
    private function authorize(string $sessionId, string $permission): array
    {
        $actor = $this->tenant->activeMembershipForSession($sessionId);
        $enabled = DB::table('organization_feature_access')
            ->where('organization_id', $actor['organization_id'])
            ->where('feature_code', 'sales_crm')
            ->where('enabled', true)
            ->exists();

        if (! $enabled) {
            throw ResourceDomainException::notFound();
        }

        $this->tenant->requireOrganizationPermission($sessionId, $actor['organization_id'], $permission);

        return $actor;
    }

    /** @return array<string, mixed> */
    private function project(\stdClass $row): array
    {
        return [
            'id' => (string) $row->id,
            'name' => (string) $row->name,
            'channel' => (string) $row->channel,
            'subject' => $row->subject,
            'body' => (string) $row->body,
            'placeholders' => json_decode((string) $row->placeholders, true, 512, JSON_THROW_ON_ERROR),
            'version' => (int) $row->version,
            'updated_at' => (string) $row->updated_at,
        ];
    }
}
