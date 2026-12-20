<?php

return [
    // Global kill switch. Each OSK must also explicitly enable its own ledger.
    'enabled' => filter_var(env('CALENDAR_WORKTIME_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
];
