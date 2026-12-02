<?php

return [
    'enabled' => env('CLOUD_TRIAL_QUEUE_PROBE', false),
    'app' => 'candler',
    'store' => env('CLOUD_TRIAL_QUEUE_PROBE_CACHE_STORE', 'database'),
];
