<?php

return [
    // Global emergency kill switch. Defaults on; each organization must still opt in.
    'enabled' => env('LEARNER_BOOKING_ENABLED', true),
];
