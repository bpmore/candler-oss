<?php

return [
    'maximum_burst_jobs' => 200,
    'durable_work' => env('CLOUD_TRIAL_DURABLE_WORK', false),
    'durable_stage_seconds' => 330,
    'durable_burst_stages' => 200,
    'catalog_batch_rows' => env('CLOUD_TRIAL_CATALOG_BATCH_ROWS', 10000),
    'durable_delta_batch_events' => env('CLOUD_TRIAL_DURABLE_DELTA_BATCH_EVENTS', 10000),
    'durable_batch_records' => env('CLOUD_TRIAL_DURABLE_BATCH_RECORDS', 1000),
    'queues' => ['candler-cloud', 'feeds', 'inventory', 'alerts'],
    // A null timeout needs a reviewed class-specific budget; it is never guessed.
    'null_timeout_jobs' => [],
    'queue_database' => env('CLOUD_TRIAL_QUEUE_DATABASE'),
    'job_admission_enabled' => env('CLOUD_TRIAL_JOB_ADMISSION', false),
    'cloud_url' => env('CLOUD_TRIAL_APP_URL'),
    'scope' => env('CLOUD_TRIAL_WAKE_SCOPE'),
    'sleep_seconds' => (int) env('CLOUD_TRIAL_SLEEP_SECONDS', 60),
    'safety_seconds' => 20,
    'maximum_job_seconds' => (int) env('CLOUD_TRIAL_MAX_JOB_SECONDS', 30),
];
