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
    <title>OSK Panel</title>
    @vite(['resources/css/app.css', 'resources/js/app.ts'])
</head>
<body>
    <div id="app"></div>
</body>
</html>
