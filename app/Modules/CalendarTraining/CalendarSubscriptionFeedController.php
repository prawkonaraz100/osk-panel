<?php

namespace App\Modules\CalendarTraining;

use App\Modules\IdentityTenant\TenantAuthorizer;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class CalendarSubscriptionFeedController
{
    public function __invoke(Request $request, string $organizationId, string $instructorId, TenantAuthorizer $authorizer, CalendarIcsExporter $exporter): Response
    {
        $headers = ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow'];
        $token = $request->query('token');
        // Remove the credential from request data before database work or exception reporting.
        $request->query->remove('token');
        $request->server->set('QUERY_STRING', '');
        $request->server->set('REQUEST_URI', '/calendar/subscriptions/'.$organizationId.'/'.$instructorId.'.ics');
        if (! is_string($token) || ! preg_match('/^[a-f0-9]{64}$/D', $token)) {
            return response('', 404, $headers);
        }

        return DB::transaction(function () use ($organizationId, $instructorId, $token, $headers, $authorizer, $exporter): Response {
            $organization = DB::table('organizations')->where('id', $organizationId)->sharedLock()->first();
            $settings = DB::table('organization_settings')->where('organization_id', $organizationId)->sharedLock()->first();
            $preferences = json_decode((string) ($settings->preferences ?? '{}'), true);
            $credential = $preferences['calendar_subscriptions'][$instructorId] ?? null;
            if ($organization === null || $organization->status !== 'active' || ! is_array($credential)
                || ! hash_equals((string) ($credential['token_hash'] ?? ''), hash('sha256', $token))) {
                return response('', 404, $headers);
            }
            $member = DB::table('organization_memberships')->where('id', $credential['membership_id'])
                ->where('organization_id', $organizationId)->where('status', 'active')->first();
            if ($member === null || (int) $member->authorization_version !== (int) $credential['authorization_version']
                || ! DB::table('staff_profiles')->where('organization_id', $organizationId)->where('id', $instructorId)->whereNull('archived_at')->exists()) {
                return response('', 404, $headers);
            }
            $memberId = (string) $member->id;
            $view = $authorizer->grantedScopes($memberId, 'calendar.view');
            $organizationManage = in_array('organization', $authorizer->grantedScopes($memberId, 'calendar.manage.organization'), true);
            $own = DB::table('staff_membership_links')->where('organization_id', $organizationId)
                ->where('organization_membership_id', $memberId)->where('staff_profile_id', $instructorId)->whereNull('unlinked_at')->exists();
            $ownManage = $own && in_array('own', $authorizer->grantedScopes($memberId, 'calendar.manage.own'), true);
            if ((! in_array('organization', $view, true) && ! ($own && in_array('own', $view, true)))
                || (! $organizationManage && ! $ownManage)) {
                return response('', 404, $headers);
            }

            $timezone = CalendarOrganizationTimezone::forOrganization($organizationId);
            $localStart = CarbonImmutable::now('UTC')->setTimezone($timezone)->startOfDay()->subDays(7);
            $localEnd = $localStart->addDays(93);
            $start = $localStart->utc();
            $end = $localEnd->utc();
            $events = [];
            foreach (['calendar_events' => 'general_event', 'training_sessions' => 'driving_lesson', 'availability_slots' => 'driving_lesson'] as $table => $type) {
                $query = DB::table($table)->where('organization_id', $organizationId)->where('instructor_id', $instructorId)
                    ->where('starts_at', '<', $end->toIso8601String())->where('ends_at', '>', $start->toIso8601String())
                    ->where('status', '!=', 'cancelled');
                if ($table === 'calendar_events') {
                    $query->where('event_type', 'general_event');
                } elseif ($table === 'training_sessions') {
                    $query->where('session_type', 'practical');
                } else {
                    $query->where('status', 'booked')->whereNull('training_session_id')->whereNotNull('booked_student_id');
                }
                foreach ($query->get(['id', 'starts_at', 'ends_at', 'status']) as $row) {
                    $events[] = ['id' => (string) $row->id, 'starts_at' => (string) $row->starts_at, 'ends_at' => (string) $row->ends_at, 'status' => (string) $row->status, 'event_type' => $type];
                }
            }

            return response($exporter->render($events), 200, [...$headers, 'Content-Type' => 'text/calendar; charset=UTF-8']);
        });
    }
}
