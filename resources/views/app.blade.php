<!doctype html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @php
        $learnerBookingEffectiveEnabled = app(\App\Modules\CalendarTraining\LearnerBookingFeatureAccess::class)
            ->isEnabledForCurrentSession(
                is_string(session()->get('auth_session_id')) ? session()->get('auth_session_id') : null,
                session()->getId(),
            );
    @endphp
    <meta name="learner-booking-enabled" content="{{ $learnerBookingEffectiveEnabled ? 'true' : 'false' }}">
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
