<?php

namespace App\Modules\StudentsCourses;

use App\Modules\AuditNotification\AtomicAuditOutbox;
use App\Modules\CalendarTraining\TrainingSessionScopeAuthorizer;
use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\ResourcesCore\ResourceDomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class PrivateViewController
{
    public function __construct(
        private readonly TenantAuthorizer $tenant,
        private readonly StudentCourseScopeAuthorizer $students,
        private readonly TrainingSessionScopeAuthorizer $training,
        private readonly AtomicAuditOutbox $audit,
    ) {}

    public function __invoke(Request $request, string $area): JsonResponse
    {
        $session = $request->session()->get('auth_session_id');
        if (! is_string($session)) {
            throw new AuthenticationException;
        }

        return DB::transaction(function () use ($session, $request, $area): JsonResponse {
            $actor = $this->tenant->activeMembershipForSession($session);
            $org = $actor['organization_id'];
            $member = $actor['id'];
            $write = $request->isMethod('PUT');
            $query = DB::table('organization_settings')->where('organization_id', $org);
            if ($write) {
                DB::table('organizations')->where('id', $org)->lockForUpdate()->firstOrFail();
                DB::table('organization_memberships')->where('organization_id', $org)->where('id', $member)->lockForUpdate()->firstOrFail();
                $query->lockForUpdate();
            }
            $settings = $query->firstOrFail();
            $exams = $this->authorizeArea($session, $org, $area);
            $blocked = $exams ? [] : ['missingExam'];
            if ($area === 'progress') {
                try {
                    $this->students->visibility($session, 'exams.results.view');
                } catch (AuthorizationException) {
                    $blocked[] = 'exam_result';
                }
                try {
                    $this->students->visibility($session, 'student_finance.view');
                } catch (AuthorizationException) {
                    $blocked[] = 'course_balance';
                }
                try {
                    $this->tenant->requireOrganizationPermission($session, $org, 'sales_leads.view');
                } catch (AuthorizationException) {
                    $blocked[] = 'contact_on';
                }
            }
            $restricted = static fn (array $filters): bool => array_filter(array_intersect_key($filters, array_flip($blocked))) !== [];
            $actor = $this->tenant->activeMembershipForSession($session);
            if ($actor['id'] !== $member || $actor['organization_id'] !== $org) {
                throw ResourceDomainException::notFound();
            }
            $prefs = json_decode((string) ($settings->preferences ?? '{}'), true, 512, JSON_THROW_ON_ERROR);
            $bucket = $prefs['private_views'][$member][$area] ?? [];
            $context = implode(':', [$org, $member, $area, $actor['authorization_version'], implode(',', $blocked)]);
            $revision = hash('sha256', $context.':'.($bucket['version'] ?? '0'));
            $hidden = [];
            $items = [];
            foreach ($bucket['items'] ?? [] as $item) {
                if ($restricted($item['filters'])) {
                    $hidden[] = $item;
                } else {
                    $items[] = $item;
                }
            }

            if ($write) {
                $data = $this->validateViews($request, $area);
                if (! hash_equals($revision, $data['revision'])) {
                    throw ResourceDomainException::conflict();
                }
                $items = $data['items'];
                foreach ($items as $item) {
                    if ($restricted($item['filters'])) {
                        throw new AuthorizationException;
                    }
                }
                $all = array_merge($items, $hidden);
                if (count($all) > 32 || count(array_unique(array_map('mb_strtolower', array_column($all, 'name')))) !== count($all)) {
                    throw ValidationException::withMessages(['items' => 'Use unique names and at most 32 views.']);
                }
                $token = (string) Str::uuid7();
                $revision = hash('sha256', $context.':'.$token);
                $prefs['private_views'][$member][$area] = ['version' => $token, 'items' => $all];
                $version = (int) $settings->version + 1;
                DB::table('organization_settings')->where('organization_id', $org)->update([
                    'preferences' => json_encode($prefs, JSON_THROW_ON_ERROR),
                    'version' => $version,
                    'updated_at' => now(),
                ]);
                $this->audit->recordOrganizationEvent(
                    $org, $member, $actor['user_id'],
                    'organization.settings.updated', 'organization', $org, (string) $request->attributes->get('request_id'),
                    ['fields' => ['private_views'], 'version' => (int) $settings->version],
                    ['fields' => ['private_views'], 'version' => $version],
                );
            }

            return response()->json(compact('revision', 'items'))->header('Cache-Control', 'private, no-store');
        });
    }

    private function authorizeArea(string $session, string $org, string $area): bool
    {
        if (in_array($area, ['leads', 'queue'], true)) {
            $this->tenant->requireOrganizationPermission($session, $org, 'sales_leads.view');
            if ($area === 'queue') {
                $this->tenant->requireOrganizationPermission($session, $org, 'sales_lead_tasks.view');
            }

            return false;
        }
        if (! in_array($area, ['students', 'progress'], true)) {
            throw ResourceDomainException::notFound();
        }
        $this->students->visibility($session, 'students.view');
        if ($area === 'progress') {
            $this->students->visibility($session, 'courses.view');
            $this->students->visibility($session, 'exams.view');
            $this->training->reportStudentIds($session);

            return false;
        }
        try {
            $this->students->visibility($session, 'courses.view');
            $this->students->visibility($session, 'exams.view');

            return true;
        } catch (AuthorizationException) {
            return false;
        }
    }

    /** @return array{revision:string,items:list<array{name:string,filters:array<string,mixed>}>} */
    private function validateViews(Request $request, string $area): array
    {
        $stage = 'string|in:unassigned,theory,practice,documentation,word_exam,supplementary_training,training_completed';
        $category = 'string|regex:/^[A-Z0-9+]{1,8}$/D';
        $date = 'nullable|date_format:Y-m-d';
        $uuid = 'nullable|uuid';
        $boolean = function (string $attribute, mixed $value, callable $fail): void {
            if (! is_bool($value)) {
                $fail('Expected boolean.');
            }
        };
        $fields = match ($area) {
            'leads' => [
                'filter' => 'nullable|string|in:new,contacted,qualified,offer_sent,enrolled,lost,withdrawn',
                'followUpFilter' => 'string|in:all,overdue,upcoming',
                'assignedMembershipId' => $uuid, 'categoryFilter' => $uuid,
                'contactChannelFilter' => 'nullable|string|in:email,phone,sms',
                'createdFromFilter' => $date, 'createdToFilter' => $date,
                'sort' => 'string|in:created_at,updated_at,next_follow_up_at,status,last_name',
                'direction' => 'string|in:asc,desc',
            ],
            'queue' => [
                'period' => 'string|in:all,today,overdue,upcoming,day,unplanned',
                'owner' => function (string $attribute, mixed $value, callable $fail): void {
                    if (! is_string($value) || (! in_array($value, ['team', 'mine', 'unassigned'], true) && ! Str::isUuid($value))) {
                        $fail('Invalid owner.');
                    }
                },
                'date' => $date,
            ],
            'students' => [
                'includeArchived' => $boolean, 'missingExam' => $boolean,
                'selectedCategories' => 'array|list|max:64', 'selectedStages' => 'array|list|max:7',
            ],
            'progress' => [
                'location_id' => $uuid, 'lead_instructor_id' => $uuid,
                'category' => 'nullable|'.$category, 'training_stage' => 'nullable|'.$stage,
                'without_next_lesson' => $boolean,
                'exam_result' => 'nullable|string|in:theory_passed,theory_failed,practical_passed,practical_failed',
                'course_balance' => 'nullable|string|in:outstanding,settled,uncharged',
                'contact_on' => $date,
                'progress_condition' => 'nullable|string|in:no_attendance,unfinished,requirements,interrupted',
                'no_attendance_since' => $date, 'next_lesson_by' => $date,
            ],
            default => throw ResourceDomainException::notFound(),
        };
        $rules = [
            'payload' => 'required|array:revision,items',
            'payload.revision' => 'required|string|size:64',
            'payload.items' => 'present|array|list|max:32',
            'payload.items.*' => 'required|array:name,filters',
            'payload.items.*.name' => 'required|string|max:60',
            'payload.items.*.filters' => 'required|array:'.implode(',', array_keys($fields)),
        ];
        foreach ($fields as $key => $rule) {
            $presence = in_array($key, ['exam_result', 'course_balance', 'contact_on'], true) ? 'sometimes|' : 'present|';
            $rules['payload.items.*.filters.'.$key] = is_string($rule) ? $presence.$rule : ['present', $rule];
        }
        if ($area === 'students') {
            $rules['payload.items.*.filters.selectedCategories.*'] = $category;
            $rules['payload.items.*.filters.selectedStages.*'] = $stage;
        }
        $data = Validator::make(['payload' => $request->json()->all()], $rules)->validate()['payload'];
        foreach ($data['items'] as $index => $item) {
            foreach ($item['filters'] as $key => $value) {
                $data['items'][$index]['filters'][$key] = $value ?? '';
            }
            if (($item['filters']['period'] ?? '') === 'day' && empty($item['filters']['date'])) {
                throw ValidationException::withMessages(['date' => 'Select a day.']);
            }
        }

        return $data;
    }
}
