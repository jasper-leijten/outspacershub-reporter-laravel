<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Outspacers\HubReporter\Http\VerifySignature;
use Outspacers\HubReporter\Signature;
use Outspacers\HubReporter\Tests\TestCase;

const REPORT = '/outspacershub/report';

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

it('answers a signed request with the protocol-1 shell report', function () {
    $response = $this->get(REPORT, signed(REPORT));

    $response->assertOk();
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
    $report = $response->json();
    expect($report['protocol'])->toBe(1)
        ->and($report['reporter'])->toBe(['name' => 'outspacers/hub-reporter-laravel', 'version' => '1.0.0'])
        ->and($report['platform'])->toBe('laravel')
        ->and($report['environment'])->toBe(app()->environment())
        ->and(array_keys($report['versions']))->toBe(['php', 'laravel'])
        ->and($report['versions']['php'])->toBe(PHP_VERSION)
        ->and($report['generated_at'])->toMatch('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(\.\d+)?(Z|[+-]\d\d:\d\d)$/')
        ->and($report['checks'])->toBe([]);
});

it('answers 404 without a secret', function (?string $secret) {
    config(['outspacershub.secret' => $secret]);

    $response = $this->get(REPORT, signed(REPORT));

    $response->assertNotFound();
    expect($response->getContent())->toBe('');
})->with([null, '']);

it('answers 401 with an empty body for a bad signature, a timestamp 301 s off, or a replayed nonce', function () {
    $now = now()->getTimestamp();
    $rejected = function (array $headers) {
        $response = $this->get(REPORT, $headers);
        $response->assertUnauthorized();
        expect($response->getContent())->toBe('');
    };

    $rejected(signed(REPORT, [], 'ohr_some-other-secret'));
    $rejected(signed(REPORT, ['timestamp' => (string) ($now - 301)]));
    $rejected(signed(REPORT, ['timestamp' => (string) ($now + 301)]));

    $headers = signed(REPORT);
    $this->get(REPORT, $headers)->assertOk();
    $rejected($headers);
});

it('accepts a timestamp exactly 300 s off', function () {
    $now = now()->getTimestamp();

    $this->get(REPORT, signed(REPORT, ['timestamp' => (string) ($now - 300)]))->assertOk();
    $this->get(REPORT, signed(REPORT, ['timestamp' => (string) ($now + 300)]))->assertOk();
});

it('fails closed on missing or malformed headers', function (array $change) {
    $headers = array_filter(array_merge(signed(REPORT), $change), fn ($v) => $v !== null);

    $response = $this->get(REPORT, $headers);

    $response->assertUnauthorized();
    expect($response->getContent())->toBe('');
})->with([
    'no headers' => [['X-OH-Timestamp' => null, 'X-OH-Nonce' => null, 'X-OH-Signature' => null]],
    'no timestamp' => [['X-OH-Timestamp' => null]],
    'no nonce' => [['X-OH-Nonce' => null]],
    'no signature' => [['X-OH-Signature' => null]],
    'empty nonce' => [['X-OH-Nonce' => '']],
    'timestamp not digits' => [['X-OH-Timestamp' => '17972400e0']],
    'negative timestamp' => [['X-OH-Timestamp' => '-1797240000']],
    'timestamp too long' => [['X-OH-Timestamp' => '0000000000001797240000']],
    'nonce with odd characters' => [['X-OH-Nonce' => 'abc/def']],
    'nonce too long' => [['X-OH-Nonce' => str_repeat('a', 129)]],
    'signature too short' => [['X-OH-Signature' => str_repeat('a', 63)]],
    'signature not hex' => [['X-OH-Signature' => str_repeat('g', 64)]],
]);

it('rejects an uppercase signature and a trailing newline', function () {
    $headers = signed(REPORT);
    $this->get(REPORT, array_merge($headers, ['X-OH-Signature' => strtoupper($headers['X-OH-Signature'])]))->assertUnauthorized();

    $headers = signed(REPORT);
    $this->get(REPORT, array_merge($headers, ['X-OH-Signature' => $headers['X-OH-Signature']."\n"]))->assertUnauthorized();
    $this->get(REPORT, array_merge($headers, ['X-OH-Timestamp' => $headers['X-OH-Timestamp']."\n"]))->assertUnauthorized();
});

it('signs the raw path and query', function () {
    $path = REPORT.'?packages=1';

    $this->get($path, signed($path))->assertOk();
    $this->get($path, signed($path, ['signed_path' => REPORT]))->assertUnauthorized();
});

it('does not let a bad signature consume its nonce', function () {
    $nonce = '0123456789abcdef0123456789abcdef';

    $this->get(REPORT, signed(REPORT, ['nonce' => $nonce], 'ohr_some-other-secret'))->assertUnauthorized();
    $this->get(REPORT, signed(REPORT, ['nonce' => $nonce]))->assertOk();
});

it('keeps a nonce for the whole 600 s a request can be valid', function () {
    $timestamp = now()->getTimestamp();
    $headers = signed(REPORT, ['timestamp' => (string) $timestamp]);

    $this->travelTo(now()->setTimestamp($timestamp - 300));
    $this->get(REPORT, $headers)->assertOk();

    $this->travelTo(now()->setTimestamp($timestamp + 300));
    $this->get(REPORT, $headers)->assertUnauthorized();
});

it('runs without session or CSRF middleware', function () {
    $route = Route::getRoutes()->getByName('outspacershub.report');

    expect($route)->not->toBeNull()
        ->and($route->methods())->toContain('GET')
        ->and($route->uri())->toBe('outspacershub/report')
        ->and($route->gatherMiddleware())->toBe([VerifySignature::class]);
});

it('publishes the config under the outspacershub-config tag', function () {
    $paths = ServiceProvider::pathsToPublish(null, 'outspacershub-config');

    expect(array_values($paths))->toBe([config_path('outspacershub.php')])
        ->and(config('outspacershub.path'))->toBe('/outspacershub/report')
        ->and(config('outspacershub.check_timeout_seconds'))->toBe(5)
        ->and(config('outspacershub.scheduler'))->toBe(['warning_after' => 300, 'failed_after' => 900])
        ->and(config('outspacershub.backup'))->toBe(['warning_after_hours' => 26, 'failed_after_hours' => 50])
        ->and(config('outspacershub.disk'))->toBe(['warning_below_percent' => 10, 'failed_below_percent' => 5])
        ->and(config('outspacershub.queue'))->toBe(['warning_failed_jobs' => 1, 'warning_oldest_minutes' => 15, 'failed_oldest_minutes' => 60]);
});

it('writes a scheduler heartbeat every minute', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => $event->description === 'outspacershub:scheduler-heartbeat');

    expect($events)->toHaveCount(1);
    $event = $events->first();
    expect($event->expression)->toBe('* * * * *');

    $event->run(app());

    expect(Cache::get('outspacershub:scheduler:last_run'))->toBe(now()->getTimestamp());
});
