<?php

use Illuminate\Testing\TestResponse;
use Outspacers\HubReporter\Signature;
use Outspacers\HubReporter\Tests\TestCase;

uses(TestCase::class)->in(__DIR__);

const REPORT = '/outspacershub/report';

/** The signing vectors shared with the Hub (a byte-for-byte copy of its signing-vectors.json). */
function vectors(): array
{
    return json_decode(file_get_contents(__DIR__.'/Fixtures/signing-vectors.json'), true, 512, JSON_THROW_ON_ERROR);
}

/** Headers the Hub would send for a GET of $pathAndQuery. */
function signed(string $pathAndQuery, array $overrides = [], string $secret = TestCase::SECRET): array
{
    $timestamp = $overrides['timestamp'] ?? (string) now()->getTimestamp();
    $nonce = $overrides['nonce'] ?? bin2hex(random_bytes(16));
    $signature = Signature::sign($secret, Signature::canonical('GET', $overrides['signed_path'] ?? $pathAndQuery, $timestamp, $nonce, ''));

    return [
        'X-OH-Timestamp' => $timestamp,
        'X-OH-Nonce' => $nonce,
        'X-OH-Signature' => $signature,
    ];
}

/** A signed GET of the report, as the Hub sends it. */
function fetchReport(bool $packages = false): TestResponse
{
    $path = REPORT.($packages ? '?packages=1' : '');

    return test()->get($path, signed($path));
}

/** The report's check with $key, or null. */
function reportCheck(array $report, string $key): ?array
{
    foreach ($report['checks'] as $check) {
        if ($check['key'] === $key) {
            return $check;
        }
    }

    return null;
}
