<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use LogicException;
use Symfony\Component\Yaml\Yaml;

final class FoundationReferenceCatalogSeeder extends Seeder
{
    /** @var array<string, string> */
    private const SCOPE_RESOLVERS = [
        'organization' => 'tenant_resource',
        'own' => 'permission_target_owner',
        'assigned_students' => 'permission_target_assigned_student',
        'assigned_locations' => 'permission_target_assigned_location',
    ];

    /** @var array<string, string> */
    private const AUDIT_POLICIES = [
        'authorization.permission.changed' => 'foundation.authorization.v1',
        'authorization.owner.transferred' => 'foundation.authorization.v1',
        'organization.settings.updated' => 'foundation.settings.v1',
        'organization.sales_crm_access_updated' => 'foundation.settings.v1',
        'auth.account_closure.requested' => 'resources.lifecycle.v1',
        'sales_lead.created' => 'resources.lifecycle.v1',
        'sales_lead.updated' => 'resources.lifecycle.v1',
        'sales_lead.assigned' => 'resources.lifecycle.v1',
        'sales_lead.status_changed' => 'resources.lifecycle.v1',
        'sales_lead.converted' => 'resources.lifecycle.v1',
        'sales_lead.privacy_policy_updated' => 'sales.crm.privacy.v1',
        'sales_lead.archived' => 'sales.crm.privacy.v1',
        'sales_lead.restored' => 'sales.crm.privacy.v1',
        'sales_lead.marketing_consent_granted' => 'sales.crm.privacy.v1',
        'sales_lead.marketing_consent_revoked' => 'sales.crm.privacy.v1',
        'sales_lead.privacy_hold_created' => 'sales.crm.privacy.v1',
        'sales_lead.privacy_hold_released' => 'sales.crm.privacy.v1',
        'sales_lead.anonymized' => 'sales.crm.privacy.v1',
        'sales_lead_task.created' => 'resources.lifecycle.v1',
        'sales_office_segment.bulk_action.record_succeeded' => 'resources.lifecycle.v1',
        'sales_office_segment.bulk_action.record_failed' => 'resources.lifecycle.v1',
        'sales_office_segment.bulk_action.record_conflicted' => 'resources.lifecycle.v1',
        'sales_office_segment.bulk_action.record_denied' => 'resources.lifecycle.v1',
        'sales_lead_task.completed' => 'resources.lifecycle.v1',
        'sales_lead_task.snoozed' => 'resources.lifecycle.v1',
        'sales_lead_task.cancelled' => 'resources.lifecycle.v1',
        'availability.learner_booking_request.submitted' => 'resources.lifecycle.v1',
        'availability.learner_booking_request.withdrawn' => 'resources.lifecycle.v1',
        'availability.learner_booking_request.approved' => 'resources.lifecycle.v1',
        'availability.learner_booking_request.rejected' => 'resources.lifecycle.v1',
        'availability.learner_booking_request.conflict' => 'resources.lifecycle.v1',
        'uploads.reservation.created' => 'resources.lifecycle.v1',
        'uploads.asset.ready' => 'resources.lifecycle.v1',
        'uploads.asset.rejected' => 'resources.lifecycle.v1',
        'uploads.reservation.expired' => 'resources.lifecycle.v1',
        'crm.note.created' => 'resources.lifecycle.v1',
        'crm.note.redacted' => 'resources.lifecycle.v1',
        'crm.attachment.deleted' => 'resources.lifecycle.v1',
        'crm.communication_template.created' => 'resources.lifecycle.v1',
        'crm.communication_template.updated' => 'resources.lifecycle.v1',
        'crm.communication_template.archived' => 'resources.lifecycle.v1',
        'sales_segment.created' => 'resources.lifecycle.v1',
        'sales_segment.renamed' => 'resources.lifecycle.v1',
        'sales_segment.snapshot_created' => 'resources.lifecycle.v1',
        'sales_segment.archived' => 'resources.lifecycle.v1',
        'sales_segment.bulk_action.executed' => 'resources.lifecycle.v1',
        'sales_lead.tag_assigned' => 'resources.lifecycle.v1',
        'sales_lead.tag_removed' => 'resources.lifecycle.v1',
        'course.interrupted' => 'resources.lifecycle.v1',
        'course.resumed' => 'resources.lifecycle.v1',
        'student.owner_assigned' => 'resources.lifecycle.v1',
    ];

    public function run(): void
    {
        $document = Yaml::parseFile(base_path('specs/security/permissions.yml'));
        if (! is_array($document)) {
            throw new LogicException('Permission catalog must decode to a map.');
        }

        $permissionGroups = $document['permission_groups'] ?? null;
        $scopeProfiles = $document['scope_profiles'] ?? null;
        $profileByPermission = $document['permission_scope_profile_by_code'] ?? null;
        $dataScopes = $document['data_scopes'] ?? null;
        if (! is_array($permissionGroups) || ! is_array($scopeProfiles) || ! is_array($profileByPermission) || ! is_array($dataScopes)) {
            throw new LogicException('Permission catalog is missing required foundation sections.');
        }

        /** @var list<string> $permissionCodes */
        $permissionCodes = [];
        foreach ($permissionGroups as $codes) {
            if (! is_array($codes)) {
                throw new LogicException('Permission group must contain a list.');
            }
            foreach ($codes as $code) {
                if (! is_string($code) || $code === '') {
                    throw new LogicException('Permission code must be a non-empty string.');
                }
                $permissionCodes[] = $code;
            }
        }
        $permissionCodes = array_values(array_unique($permissionCodes));
        sort($permissionCodes);

        DB::transaction(function () use ($permissionCodes, $scopeProfiles, $profileByPermission, $dataScopes): void {
            foreach ($dataScopes as $scopeCode => $definition) {
                if (! is_string($scopeCode) || ! isset(self::SCOPE_RESOLVERS[$scopeCode]) || ! is_array($definition)) {
                    throw new LogicException('Unsupported data scope in permission catalog.');
                }
                $semantics = $definition['semantics'] ?? $scopeCode;
                DB::table('data_scopes')->updateOrInsert(
                    ['code' => $scopeCode],
                    ['description' => is_string($semantics) ? $semantics : $scopeCode],
                );
            }

            foreach ($permissionCodes as $permissionCode) {
                DB::table('permissions')->updateOrInsert(
                    ['code' => $permissionCode],
                    ['description' => $permissionCode],
                );

                $profileCode = $profileByPermission[$permissionCode] ?? null;
                if (! is_string($profileCode)) {
                    throw new LogicException("Missing scope profile for permission {$permissionCode}.");
                }
                $profile = $scopeProfiles[$profileCode] ?? null;
                if (! is_array($profile) || ! isset($profile['allowed_scopes']) || ! is_array($profile['allowed_scopes'])) {
                    throw new LogicException("Invalid scope profile {$profileCode}.");
                }

                foreach ($profile['allowed_scopes'] as $scopeCode) {
                    if (! is_string($scopeCode) || ! isset(self::SCOPE_RESOLVERS[$scopeCode])) {
                        throw new LogicException("Unsupported scope {$scopeCode} for {$permissionCode}.");
                    }
                    DB::table('permission_scope_options')->updateOrInsert(
                        ['permission_code' => $permissionCode, 'scope_code' => $scopeCode],
                        ['resolver_code' => self::SCOPE_RESOLVERS[$scopeCode]],
                    );
                }
            }

            foreach (self::AUDIT_POLICIES as $action => $validator) {
                DB::table('audit_action_policy_revisions')->insertOrIgnore([
                    'action' => $action,
                    'policy_version' => 1,
                    'payload_validator_code' => $validator,
                    'before_payload_requirement' => 'required',
                    'after_payload_requirement' => 'required',
                    'reason_requirement' => 'optional',
                    'policy_hash' => hash('sha256', $action.'|1|'.$validator),
                    'created_at' => now(),
                ]);
                DB::table('audit_action_policy_currents')->updateOrInsert(
                    ['action' => $action],
                    ['policy_version' => 1, 'updated_at' => now()],
                );
            }
        });
    }
}
