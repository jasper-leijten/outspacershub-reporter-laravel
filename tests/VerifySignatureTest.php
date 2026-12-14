<?php

use Composer\InstalledVersions;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Outspacers\HubReporter\Http\VerifySignature;
use Outspacers\HubReporter\ReportBuilder;

it('answers a signed request with a protocol-1 report', function () {
    $response = $this->get(REPORT, signed(REPORT));

    $response->assertOk();
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
    $report = $response->json();
    expect($report['protocol'])->toBe(1)
        ->and($report['reporter'])->toBe(['name' => 'outspacers/hub-reporter', 'version' => ReportBuilder::reporterVersion(InstalledVersions::getPrettyVersion('outspacers/hub-reporter'))])
        ->and($report['platform'])->toBe('laravel')
        ->and($report['environment'])->toBe(app()->environment())
        ->and(array_keys($report['versions']))->toBe(['php', 'laravel'])
        ->and($report['versions']['php'])->toBe(PHP_VERSION)
        ->and($report['generated_at'])->toMatch('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(\.\d+)?(Z|[+-]\d\d:\d\d)$/')
        ->and(array_is_list($report['checks']))->toBeTrue();
});

it('answers 404 without a secret', function (?string $secret) {
    config(['outspacershub.secret' => $secret]);

    $response = $this->get(REPORT, signed(REPORT));

    $response->assertNotFound();
    expect($response->getContent())->toBe('');
})->with([null, '']);

it('answers 401 with an empty body for a bad signature, a timestamp 301 s off, or a replayed nonce', function () {
    $this->freezeTime();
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
    $this->freezeTime();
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

it('answers an empty 503 when the nonce store fails', function () {
    Cache::shouldReceive('add')->andThrow(new RuntimeException('Connection refused [tcp://redis-user:redis-pass@10.0.0.5:6379]'));

    $response = $this->get(REPORT, signed(REPORT));

    $response->assertStatus(503);
    expect($response->getContent())->toBe('')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
});

it('verifies the signature over the base path of an app served from a subdirectory', function () {
    $server = ['SCRIPT_NAME' => '/sub/index.php', 'SCRIPT_FILENAME' => '/var/www/sub/index.php', 'PHP_SELF' => '/sub/index.php'];
    $headers = fn (array $signed) => collect($signed)->mapWithKeys(fn ($v, $k) => ['HTTP_'.strtoupper(str_replace('-', '_', $k)) => $v])->all();
    $url = 'http://localhost/sub'.REPORT.'?packages=1';

    $response = $this->call('GET', $url, [], [], [], array_merge($server, $headers(signed('/sub'.REPORT.'?packages=1'))));
    $response->assertOk();
    expect($response->json('protocol'))->toBe(1);

    // Signed over the route path alone (without /sub) it does not verify.
    $this->call('GET', $url, [], [], [], array_merge($server, $headers(signed(REPORT.'?packages=1'))))->assertUnauthorized();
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
    $this->freezeTime();
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => $event->description === 'outspacershub:scheduler-heartbeat');

    expect($events)->toHaveCount(1);
    $event = $events->first();
    expect($event->expression)->toBe('* * * * *');

    $event->run(app());

    expect(Cache::get('outspacershub:scheduler:last_run'))->toBe(now()->getTimestamp());
});
