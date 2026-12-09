<!doctype html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="learner-booking-enabled" content="{{ config('learner_booking.enabled', false) === true ? 'true' : 'false' }}">
    @if (request()->is('moje-jazdy') && config('learner_booking.enabled', false) === true)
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
