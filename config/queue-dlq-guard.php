<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Failed Jobs Table & Database Connection
    |--------------------------------------------------------------------------
    */
    'failed_jobs_table' => env('QUEUE_FAILED_TABLE', 'failed_jobs'),
    'connection' => env('QUEUE_FAILED_DB_CONNECTION', null),

    /*
    |--------------------------------------------------------------------------
    | Supported Queue Drivers
    |--------------------------------------------------------------------------
    */
    'supported_drivers' => ['database', 'redis', 'sqs'],

    /*
    |--------------------------------------------------------------------------
    | Poison Job Classification
    |--------------------------------------------------------------------------
    |
    | Exceptions listed here are deterministic failures (retrying blindly will
    | keep failing) and are immediately flagged as high-risk poison messages.
    |
    */
    'poison_exceptions' => [
        'Illuminate\Database\Eloquent\ModelNotFoundException',
        'Illuminate\Validation\ValidationException',
        'InvalidArgumentException',
        'TypeError',
        'JsonException',
        'Illuminate\Contracts\Encryption\DecryptException',
        'Symfony\Component\Serializer\Exception\ExceptionInterface',
    ],

    /*
    |--------------------------------------------------------------------------
    | Poison Loop Detection Window
    |--------------------------------------------------------------------------
    |
    | Any job + exception signature occurring at least `poison_repeat_threshold`
    | times within `poison_window_minutes` is flagged as a poison loop.
    |
    */
    'poison_repeat_threshold' => (int) env('DLQ_POISON_REPEAT_THRESHOLD', 3),
    'poison_window_minutes' => (int) env('DLQ_POISON_WINDOW_MINUTES', 60),

    /*
    |--------------------------------------------------------------------------
    | Failure-Spike Alert Thresholds
    |--------------------------------------------------------------------------
    |
    | When exceeded during inspection, `DlqThresholdExceeded` is dispatched.
    |
    */
    'alert_thresholds' => [
        'total_failed' => (int) env('DLQ_ALERT_TOTAL_FAILED', 100),
        'signature_count' => (int) env('DLQ_ALERT_SIGNATURE_COUNT', 20),
        'poison_count' => (int) env('DLQ_ALERT_POISON_COUNT', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Safe Replay Defaults
    |--------------------------------------------------------------------------
    */
    'replay' => [
        'default_limit' => 500,
        'default_delay_ms' => 20,
        'exclude_poison_by_default' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Safe Prune Defaults
    |--------------------------------------------------------------------------
    */
    'prune' => [
        'default_older_than_hours' => 168, // 7 days
    ],
];
