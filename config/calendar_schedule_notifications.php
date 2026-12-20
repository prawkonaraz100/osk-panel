<?php

return [
    // Global kill switch. Instructors must also opt in per OSK membership.
    'enabled' => filter_var(env('CALENDAR_SCHEDULE_NOTIFICATIONS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
];
