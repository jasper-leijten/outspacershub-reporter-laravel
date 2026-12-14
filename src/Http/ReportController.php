<?php

namespace Outspacers\HubReporter\Http;

use Illuminate\Http\JsonResponse;

/** Answers the Hub's report request (protocol 1). */
class ReportController
{
    public const REPORTER = ['name' => 'outspacers/hub-reporter-laravel', 'version' => '1.0.0'];

    public function __invoke(): JsonResponse
    {
        return response()->json([
            'protocol' => 1,
            'reporter' => self::REPORTER,
            'platform' => 'laravel',
            'environment' => mb_substr((string) app()->environment(), 0, 32),
            'versions' => [
                'php' => PHP_VERSION,
                'laravel' => mb_substr(app()->version(), 0, 64),
            ],
            'generated_at' => now()->toIso8601String(),
            'checks' => [],
        ], 200, ['Cache-Control' => 'no-store']);
    }
}
