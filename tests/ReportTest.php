<?php

use Composer\InstalledVersions;
use Illuminate\Support\Facades\Cache;
use Outspacers\HubReporter\CheckResult;
use Outspacers\HubReporter\HubReporter;
use Outspacers\HubReporter\Packages\ComposerLock;
use Outspacers\HubReporter\ReportBuilder;
use Outspacers\HubReporter\Tests\TestCase;
use Symfony\Component\Process\Process;

beforeEach(function () {
    app()->instance(ComposerLock::class, new ComposerLock(__DIR__.'/Fixtures/composer.lock'));
});

it('answers a protocol-1 report for a Laravel app', function () {
    $response = fetchReport();

    $response->assertOk();
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
    $report = $response->json();
    expect($report['protocol'])->toBe(1)
        ->and($report['reporter'])->toBe(['name' => 'outspacers/hub-reporter', 'version' => ReportBuilder::reporterVersion(InstalledVersions::getPrettyVersion('outspacers/hub-reporter'))])
        ->and($report['platform'])->toBe('laravel')
        ->and($report['environment'])->toBe(app()->environment())
        ->and($report['versions'])->toBe(['php' => PHP_VERSION, 'laravel' => app()->version()])
        ->and(array_column($report['checks'], 'key'))->toBe(['database', 'scheduler', 'disk', 'debug_mode']);
});

it('names the reporter after its Composer package, with the installed version', function () {
    expect(ReportBuilder::REPORTER_NAME)->toBe('outspacers/hub-reporter')
        ->and(ReportBuilder::reporterVersion('v1.2.3'))->toBe('1.2.3')
        ->and(ReportBuilder::reporterVersion('1.0.0'))->toBe('1.0.0')
        ->and(ReportBuilder::reporterVersion('dev-main'))->toBe('dev-main')
        ->and(ReportBuilder::reporterVersion(null))->toBe(ReportBuilder::REPORTER_VERSION)
        ->and(ReportBuilder::reporterVersion(''))->toBe(ReportBuilder::REPORTER_VERSION)
        ->and(strlen(ReportBuilder::reporterVersion('dev-'.str_repeat('x', 60))))->toBe(32);
});

it('never puts the app key or the database password in the report', function () {
    $body = fetchReport(packages: true)->assertOk()->getContent();

    expect($body)->not->toContain(TestCase::APP_KEY)
        ->and($body)->not->toContain(TestCase::DB_PASSWORD)
        ->and($body)->not->toContain(TestCase::SECRET);
});

it('lists the packages only when asked with ?packages=1', function () {
    expect(fetchReport()->json())->not->toHaveKey('packages');

    $packages = fetchReport(packages: true)->json('packages');
    expect($packages['ecosystems'])->toBe(['Packagist' => [['laravel/framework', '13.1.0'], ['guzzlehttp/guzzle', '7.9.2'], ['statamic/cms', '6.0.3']]])
        ->and($packages['generated_at'])->toMatch('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(Z|[+-]\d\d:\d\d)$/');
});

it('leaves the packages out when the lock file cannot be read', function () {
    app()->instance(ComposerLock::class, new ComposerLock(__DIR__.'/Fixtures/missing.lock'));

    $response = fetchReport(packages: true);

    $response->assertOk();
    expect($response->json())->not->toHaveKey('packages');
});

it('reports platform statamic with its version when Statamic is installed', function () {
    $installed = InstalledVersions::getAllRawData()[0];
    $withStatamic = $installed;
    $withStatamic['versions']['statamic/cms'] = ['pretty_version' => 'v6.0.3', 'version' => '6.0.3.0', 'reference' => null, 'type' => 'library', 'install_path' => __DIR__, 'aliases' => [], 'dev_requirement' => false];
    InstalledVersions::reload($withStatamic);

    try {
        $report = app(ReportBuilder::class)->build(false);
    } finally {
        InstalledVersions::reload($installed);
    }

    expect($report['platform'])->toBe('statamic')
        ->and($report['versions']['statamic'])->toBe('6.0.3');
});

it('cuts the summary to 200 characters, the label to 80 and the metrics to 10 numbers', function () {
    HubReporter::check('long_text', fn () => CheckResult::warning(str_repeat('é', 250), [
        'not_a_number' => 'twelve', 'a_bool' => true, 'not_finite' => INF,
        str_repeat('k', 41) => 1,
        'm1' => 1, 'm2' => 2.5, 'm3' => 3, 'm4' => 4, 'm5' => 5, 'm6' => 6, 'm7' => 7, 'm8' => 8, 'm9' => 9, 'm10' => 10, 'm11' => 11,
    ]), str_repeat('L', 100));

    $check = reportCheck(fetchReport()->json(), 'long_text');

    expect(mb_strlen($check['summary']))->toBe(200)
        ->and($check['summary'])->toEndWith('…')
        ->and(mb_strlen($check['label']))->toBe(80)
        ->and($check['metrics'])->toBe(['m1' => 1, 'm2' => 2.5, 'm3' => 3, 'm4' => 4, 'm5' => 5, 'm6' => 6, 'm7' => 7, 'm8' => 8, 'm9' => 9, 'm10' => 10]);
});

it('counts lengths in UTF-16 units, as the Hub does', function () {
    HubReporter::check('emoji', fn () => CheckResult::ok(str_repeat('😀', 150)."\xff", label: str_repeat('🚀', 50)));

    $check = reportCheck(fetchReport()->json(), 'emoji');

    expect($check['summary'])->toBe(str_repeat('😀', 99).'…')
        ->and($check['label'])->toBe(str_repeat('🚀', 39).'…');
});

it('reports at most 30 checks', function () {
    foreach (range(1, 40) as $i) {
        HubReporter::check("extra_{$i}", fn () => CheckResult::ok('Fine'));
    }

    $checks = fetchReport()->json('checks');

    expect($checks)->toHaveCount(30)
        ->and($checks[0]['key'])->toBe('database')
        ->and(end($checks)['key'])->toBe('extra_26');
});

it('reports at most 15 versions and drops ones that do not fit', function () {
    HubReporter::version(str_repeat('k', 41), '1.0');
    HubReporter::version('long', str_repeat('9', 65));
    foreach (range(1, 20) as $i) {
        HubReporter::version("v{$i}", "{$i}.0");
    }

    $versions = fetchReport()->json('versions');

    expect($versions)->toHaveCount(15)
        ->and(array_slice(array_keys($versions), 0, 3))->toBe(['php', 'laravel', 'v1'])
        ->and($versions)->not->toHaveKey('long');
});

it('reports at most 5000 packages', function () {
    $lock = tempnam(sys_get_temp_dir(), 'lock');
    $packages = array_map(fn ($i) => ['name' => "vendor/package-{$i}", 'version' => "1.0.{$i}"], range(1, 5001));
    $packages[] = ['name' => 'vendor/'.str_repeat('x', 220), 'version' => '1.0.0'];
    file_put_contents($lock, json_encode(['packages' => $packages, 'packages-dev' => []]));
    app()->instance(ComposerLock::class, new ComposerLock($lock));

    try {
        $list = fetchReport(packages: true)->json('packages.ecosystems.Packagist');
    } finally {
        unlink($lock);
    }

    expect($list)->toHaveCount(5000)
        ->and($list[4999])->toBe(['vendor/package-5000', '1.0.5000']);
});

it('keeps the package list within 800 KB so the report stays under the Hub\'s 1 MB cap', function () {
    $lock = tempnam(sys_get_temp_dir(), 'lock');
    // 200-character names: 213 bytes each by the builder's count, so 3755 fit in 800,000 bytes.
    $packages = array_map(fn ($i) => ['name' => sprintf('vendor/%s-%05d', str_repeat('p', 187), $i), 'version' => '1.0.0'], range(1, 4500));
    file_put_contents($lock, json_encode(['packages' => $packages, 'packages-dev' => []]));
    app()->instance(ComposerLock::class, new ComposerLock($lock));

    try {
        $response = fetchReport(packages: true);
    } finally {
        unlink($lock);
    }

    expect($response->json('packages.ecosystems.Packagist'))->toHaveCount(3755)
        ->and(strlen($response->getContent()))->toBeLessThan(1024 * 1024);
});

it('answers an empty 500 when the report cannot be built', function () {
    $this->mock(ReportBuilder::class)->shouldReceive('build')->andThrow(new RuntimeException('pgsql://app:'.TestCase::DB_PASSWORD.'@db'));

    $response = fetchReport();

    $response->assertStatus(500);
    expect($response->getContent())->toBe('')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
});

it('cuts the environment to 32 characters', function () {
    app()['env'] = str_repeat('e', 40);

    expect(fetchReport()->json('environment'))->toBe(str_repeat('e', 32));
});

it('parses under the Hub\'s report schema', function () {
    HubReporter::check('scan_import', fn () => CheckResult::ok('Last import 2 h ago', ['age_seconds' => 7200], 'DOCX scan import', now()->subHours(2)));
    HubReporter::check('long_text', fn () => CheckResult::warning(str_repeat('x', 300), array_fill_keys(range('a', 'l'), 1), str_repeat('L', 100)));
    HubReporter::check('emoji', fn () => CheckResult::ok(str_repeat('😀', 150), label: str_repeat('🚀', 50)));
    Cache::forever('outspacershub:scheduler:last_run', now()->subMinutes(7)->getTimestamp());
    $report = fetchReport(packages: true)->assertOk()->getContent();

    $file = tempnam(sys_get_temp_dir(), 'report');
    file_put_contents($file, $report);
    $script = 'import { readFileSync } from "node:fs"; import { reportSchema } from "./src/server/report/protocol.ts";'
        .' const r = reportSchema.safeParse(JSON.parse(readFileSync(process.argv[1], "utf8")));'
        .' if (!r.success) { console.error(JSON.stringify(r.error.issues)); process.exit(1); } console.log("valid");';
    $process = new Process([hubDir().'/node_modules/.bin/tsx', '--eval', $script, $file], hubDir());
    $process->run();
    unlink($file);

    expect($process->getErrorOutput())->toBe('')
        ->and(trim($process->getOutput()))->toBe('valid');
})->skip(fn () => ! is_file(hubDir().'/src/server/report/protocol.ts') || ! is_file(hubDir().'/node_modules/.bin/tsx'), 'no OutspacersHub checkout with protocol.ts (set OUTSPACERSHUB_HUB_DIR)');

/** The Hub checkout to validate against: OUTSPACERSHUB_HUB_DIR, else a sibling `OutspacersHub` folder. */
function hubDir(): string
{
    return getenv('OUTSPACERSHUB_HUB_DIR') ?: dirname(__DIR__, 2).'/OutspacersHub';
}
