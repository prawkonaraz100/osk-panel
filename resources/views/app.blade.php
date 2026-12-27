<!doctype html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @php
        $learnerBookingAccess = app(\App\Modules\CalendarTraining\LearnerBookingFeatureAccess::class);
        $learnerBookingSessionId = session()->get('auth_session_id');
        $learnerBookingSessionId = is_string($learnerBookingSessionId) ? $learnerBookingSessionId : null;
        $learnerBookingHasSession = $learnerBookingAccess->hasAuthenticatedSession(
            $learnerBookingSessionId,
            session()->getId(),
        );
        $learnerBookingEffectiveEnabled = $learnerBookingAccess->isEnabledForCurrentSession(
            $learnerBookingSessionId,
            session()->getId(),
        );
        // A guest may enter the learner URL only to be redirected to login.
        // This UI hint does not expose a tenant, data, manifest or service worker.
        $learnerBookingLoginEntry = request()->is('moje-jazdy')
            && ! $learnerBookingHasSession
            && $learnerBookingAccess->globalEnabled();
        $learnerBookingUiEnabled = $learnerBookingEffectiveEnabled || $learnerBookingLoginEntry;
    @endphp
    <meta name="learner-booking-enabled" content="{{ $learnerBookingUiEnabled ? 'true' : 'false' }}">
    @if (request()->is('moje-jazdy') && $learnerBookingEffectiveEnabled)
        <meta name="theme-color" content="#efc54f">
        <link rel="manifest" href="/learner.webmanifest">
        <link rel="icon" href="/learner-icon.svg" type="image/svg+xml">
    @endif
    @php
        $officeContext = null;
        $salesPermissions = [];
        $salesCrmEnabled = false;
        $financePermissions = [];
        $coursePermissions = [];
        $ownerCockpitVisible = false;
        if ($learnerBookingHasSession && $learnerBookingSessionId !== null) {
            $authorizer = app(\App\Modules\IdentityTenant\TenantAuthorizer::class);
            try {
                $membership = $authorizer->activeMembershipForSession($learnerBookingSessionId);
                if (request()->is('/', 'raporty-finansowe', 'raporty/wlasciciela', 'sprzedaz', 'zapytania', 'kursanci', 'kursanci/*')) {
                    $officeContext = $authorizer::officeContext($membership);
                }
                $salesCrmEnabled = \Illuminate\Support\Facades\DB::table('organization_feature_access')
                    ->where('organization_id', $membership['organization_id'])
                    ->where('feature_code', 'sales_crm')
                    ->where('enabled', true)
                    ->exists();
                if ($salesCrmEnabled) {
                    // These are UI capability hints only. Every API still enforces
                    // the same explicit organization-scoped grants independently.
                    foreach (['sales_leads.view', 'sales_leads.create', 'sales_leads.edit', 'sales_leads.assign', 'sales_leads.transition', 'sales_leads.convert', 'sales_leads.archive', 'sales_leads.privacy.manage', 'sales_leads.consent.manage', 'sales_lead_tasks.view', 'sales_lead_tasks.manage', 'students.create', 'students.view', 'students.edit', 'courses.view', 'courses.create', 'courses.edit', 'courses.stage.change', 'courses.cancel', 'courses.restore', 'courses.interrupt', 'courses.resume', 'students.owner.assign', 'staff.view', 'training_sessions.create', 'locations.view', 'student_finance.view', 'students.progress.view', 'calendar.view', 'crm_office_segments.view_students', 'crm_office_segments.manage_students', 'crm_office_segment_actions.execute_students', 'sales_segments.view', 'sales_segments.manage', 'sales_segments.view_all', 'sales_segments.manage_all', 'sales_segment_actions.execute', 'sales_segment_actions.execute_all', 'crm_saved_views.view_team', 'crm_saved_views.manage_team', 'crm_communication_templates.view', 'crm_communication_templates.manage'] as $permission) {
                        if (in_array('organization', $authorizer->grantedScopes($membership['id'], $permission), true)) {
                            $salesPermissions[] = $permission;
                        }
                    }
                }
                foreach (['crm_notes.view', 'crm_notes.manage', 'crm_attachments.view', 'crm_attachments.manage'] as $permission) {
                    if ($authorizer->grantedScopes($membership['id'], $permission) !== []) {
                        $salesPermissions[] = $permission;
                    }
                }
                foreach (['courses.edit'] as $permission) {
                    if ($authorizer->grantedScopes($membership['id'], $permission) !== []) {
                        $coursePermissions[] = $permission;
                    }
                }
                foreach (['student_finance.view', 'organization_expenses.view'] as $permission) {
                    if (in_array('organization', $authorizer->grantedScopes($membership['id'], $permission), true)) {
                        $financePermissions[] = $permission;
                    }
                }
                $ownerCockpitVisible = (in_array('sales_leads.view', $salesPermissions, true) && in_array('sales_lead_tasks.view', $salesPermissions, true))
                    || (in_array('student_finance.view', $financePermissions, true) && in_array('organization_expenses.view', $financePermissions, true));
            } catch (\Illuminate\Auth\Access\AuthorizationException | \Illuminate\Auth\AuthenticationException) {
                $salesPermissions = [];
                $financePermissions = [];
                $coursePermissions = [];
                $ownerCockpitVisible = false;
            }
        }
    @endphp
    @if ($officeContext !== null)
        <meta name="office-context" content="{{ $officeContext }}">
    @endif
    <meta name="sales-crm-enabled" content="{{ $salesCrmEnabled ? 'true' : 'false' }}">
    <meta name="sales-permissions" content="{{ implode(',', $salesPermissions) }}">
    <meta name="course-permissions" content="{{ implode(',', $coursePermissions) }}">
    <meta name="owner-cockpit-visible" content="{{ $ownerCockpitVisible ? 'true' : 'false' }}">
    <title>OSK Panel</title>
    @vite(['resources/css/app.css', 'resources/js/app.ts'])
</head>
<body>
    <div id="app"></div>
</body>
</html>
