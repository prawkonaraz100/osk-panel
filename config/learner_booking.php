<?php

return [
    // Global emergency kill switch. Defaults off and requires an explicit deployment setting.
    'enabled' => env('LEARNER_BOOKING_ENABLED', false),
];
