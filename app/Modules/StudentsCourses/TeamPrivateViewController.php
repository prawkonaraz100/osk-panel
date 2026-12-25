<?php

namespace App\Modules\StudentsCourses;

use App\Modules\AuditNotification\AtomicAuditOutbox;
use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\ResourcesCore\ResourceDomainException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class TeamPrivateViewController
{
    private const AREAS = ['leads', 'queue', 'students', 'progress'];

    private const FILTERS = [
        'leads' => ['filter', 'followUpFilter', 'assignedMembershipId', 'categoryFilter', 'contactChannelFilter', 'createdFromFilter', 'createdToFilter', 'sort', 'direction'],
        'queue' => ['period', 'owner', 'date'],
        'students' => ['includeArchived', 'missingExam', 'selectedCategories', 'selectedStages'],
        'progress' => ['location_id', 'lead_instructor_id', 'category', 'training_stage', 'without_next_lesson', 'exam_result', 'course_balance', 'contact_on', 'progress_condition', 'no_attendance_since', 'next_lesson_by'],
    ];

    public function __construct(
        private readonly TenantAuthorizer $tenant,
        private readonly AtomicAuditOutbox $audit,
    ) {}

    public function __invoke(Request $request, string $area): JsonResponse
    {
        if (! in_array($area, self::AREAS, true)) {
            throw ResourceDomainException::notFound();
        }
        $session = $request->session()->get('auth_session_id');
        if (! is_string($session) || $session === '') {
            throw new AuthenticationException;
        }

        return DB::transaction(function () use ($request, $session, $area): JsonResponse {
            $actor = $this->tenant->activeMembershipForSession($session);
            $org = $actor['organization_id'];
            $write = $request->isMethod('PUT');
            $this->tenant->requireOrganizationPermission($session, $org, 'crm_saved_views.view_team');
            if ($write) {
                $this->tenant->requireOrganizationPermission($session, $org, 'crm_saved_views.manage_team');
            }
            $query = DB::table('organization_settings')->where('organization_id', $org);
            if ($write) {
                DB::table('organizations')->where('id', $org)->lockForUpdate()->firstOrFail();
                DB::table('organization_memberships')->where('organization_id', $org)->where('id', $actor['id'])->lockForUpdate()->firstOrFail();
                $query->lockForUpdate();
            }
            $settings = $query->firstOrFail();
            $preferences = json_decode((string) ($settings->preferences ?? '{}'), true, 512, JSON_THROW_ON_ERROR);
            $bucket = $preferences['team_views'][$area] ?? ['version' => '0', 'items' => []];
            $context = implode(':', [$org, $area, $actor['authorization_version']]);
            $revision = hash('sha256', $context.':'.($bucket['version'] ?? '0'));
            $items = $bucket['items'] ?? [];

            if ($write) {
                $data = Validator::make(['payload' => $request->json()->all()], [
                    'payload' => 'required|array:revision,items',
                    'payload.revision' => 'required|string|size:64',
                    'payload.items' => 'present|array|list|max:32',
                    'payload.items.*' => 'required|array:name,filters',
                    'payload.items.*.name' => 'required|string|min:1|max:60',
                    'payload.items.*.filters' => 'required|array',
                ])->validate()['payload'];
                if (! hash_equals($revision, $data['revision'])) {
                    throw ResourceDomainException::conflict('Team views changed; reload before saving.');
                }
                $items = [];
                $names = [];
                foreach ($data['items'] as $item) {
                    $name = trim($item['name']);
                    $filters = $item['filters'];
                    if ($name === '' || array_diff(array_keys($filters), self::FILTERS[$area]) !== []) {
                        throw ValidationException::withMessages(['payload.items' => 'Unknown filter or empty view name.']);
                    }
                    if (isset($names[mb_strtolower($name)])) {
                        throw ValidationException::withMessages(['payload.items' => 'Team view names must be unique.']);
                    }
                    $names[mb_strtolower($name)] = true;
                    $items[] = [
                        'name' => $name,
                        'filters' => $filters,
                        'created_by_membership_id' => $actor['id'],
                        'updated_by_membership_id' => $actor['id'],
                    ];
                }
                $token = (string) Str::uuid7();
                $preferences['team_views'][$area] = ['version' => $token, 'items' => $items];
                $version = (int) $settings->version + 1;
                DB::table('organization_settings')->where('organization_id', $org)->update([
                    'preferences' => json_encode($preferences, JSON_THROW_ON_ERROR),
                    'version' => $version,
                    'updated_at' => now(),
                ]);
                $this->audit->recordOrganizationEvent(
                    $org, $actor['id'], $actor['user_id'],
                    'organization.settings.updated', 'organization', $org,
                    (string) $request->attributes->get('request_id'),
                    ['fields' => ['team_views'], 'version' => (int) $settings->version],
                    ['fields' => ['team_views'], 'version' => $version, 'area' => $area, 'view_count' => count($items)],
                );
                $revision = hash('sha256', $context.':'.$token);
            }

            $visibleItems = array_map(static fn (array $item): array => [
                'name' => (string) $item['name'],
                'filters' => (array) $item['filters'],
            ], $items);

            return response()->json(['revision' => $revision, 'items' => $visibleItems])
                ->header('Cache-Control', 'private, no-store');
        });
    }
}
