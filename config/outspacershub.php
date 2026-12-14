<?php

return [

    // The Monitoring credential from OutspacersHub. Without it the report route answers 404.
    'secret' => env('OUTSPACERSHUB_SECRET'),

    // Must match the site's report path in OutspacersHub.
    'path' => '/outspacershub/report',

    // A check that takes longer is reported as failed.
    'check_timeout_seconds' => 5,

    // Seconds since the scheduler's last heartbeat.
    'scheduler' => [
        'warning_after' => 300,
        'failed_after' => 900,
    ],

    // Hours since the newest backup (spatie/laravel-backup).
    'backup' => [
        'warning_after_hours' => 26,
        'failed_after_hours' => 50,
    ],

    // Free space on storage/.
    'disk' => [
        'warning_below_percent' => 10,
        'failed_below_percent' => 5,
    ],

    'queue' => [
        'warning_failed_jobs' => 1,
        'warning_oldest_minutes' => 15,
        'failed_oldest_minutes' => 60,
    ],

];
