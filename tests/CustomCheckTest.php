<?php

use Outspacers\HubReporter\Check;
use Outspacers\HubReporter\CheckRegistry;
use Outspacers\HubReporter\CheckResult;
use Outspacers\HubReporter\HubReporter;
use Outspacers\HubReporter\ReportBuilder;

final class ScanImportCheck implements Check
{
    public function run(): ?CheckResult
    {
        return CheckResult::warning('Last import 30 h ago', ['age_hours' => 30]);
    }
}

it('reports a closure check with its label', function () {
    $this->freezeTime();
    HubReporter::check('scan_import', fn () => CheckResult::ok('Last import succeeded 2 h ago', ['age_seconds' => 7200], measuredAt: now()->subHours(2)), 'DOCX scan import');

    expect(reportCheck(fetchReport()->json(), 'scan_import'))->toBe([
        'key' => 'scan_import',
        'label' => 'DOCX scan import',
        'status' => 'ok',
        'summary' => 'Last import succeeded 2 h ago',
        'metrics' => ['age_seconds' => 7200],
        'measured_at' => now()->subHours(2)->toIso8601String(),
    ]);
});

it('takes the label from the result when the registration has none', function () {
    HubReporter::check('scan_import', fn () => CheckResult::ok('Fine', label: 'Scan import'));

    expect(reportCheck(fetchReport()->json(), 'scan_import')['label'])->toBe('Scan import');
});

it('reports a check class, resolved from the container', function () {
    HubReporter::check('scan_import', ScanImportCheck::class);

    expect(reportCheck(fetchReport()->json(), 'scan_import'))->toBe([
        'key' => 'scan_import', 'status' => 'warning', 'summary' => 'Last import 30 h ago', 'metrics' => ['age_hours' => 30],
    ]);
});

it('leaves out a check that returns null', function () {
    HubReporter::check('not_here', fn () => null);

    expect(reportCheck(fetchReport()->json(), 'not_here'))->toBeNull();
});

it('lets an app replace a built-in check', function () {
    HubReporter::check('database', fn () => CheckResult::ok('Custom database check'));

    $checks = fetchReport()->json('checks');
    expect(array_column($checks, 'key'))->toContain('database')
        ->and(reportCheck(['checks' => $checks], 'database')['summary'])->toBe('Custom database check');
});

it('refuses a key the protocol does not allow', function (string $key) {
    HubReporter::check($key, fn () => CheckResult::ok('Fine'));
})->throws(InvalidArgumentException::class)->with(['Upper', '1st', 'with-dash', '', 'a'.str_repeat('b', 40)]);

it('reports a check that throws as failed, without the error text', function () {
    HubReporter::check('exploding', function () {
        throw new RuntimeException('mysql://root:secret@db');
    });
    HubReporter::check('after', fn () => CheckResult::ok('Still runs'));

    $response = fetchReport();

    $response->assertOk();
    expect($response->getContent())->not->toContain('secret@')
        ->and($response->getContent())->not->toContain('mysql://');
    expect(reportCheck($response->json(), 'exploding'))->toBe(['key' => 'exploding', 'status' => 'failed', 'summary' => 'Check threw an error'])
        ->and(reportCheck($response->json(), 'after')['status'])->toBe('ok');
});

it('reports a PDO error as failed, without host, user or password', function () {
    HubReporter::check('pdo', function () {
        throw new PDOException('SQLSTATE[HY000] [1045] Access denied for user \'shop\'@\'db.internal\' (using password: YES) pass=hunter2');
    });

    $body = fetchReport()->assertOk()->getContent();

    expect($body)->not->toContain('db.internal')
        ->and($body)->not->toContain('shop')
        ->and($body)->not->toContain('hunter2')
        ->and(reportCheck(json_decode($body, true), 'pdo')['summary'])->toBe('Check threw an error');
});

it('reports a check that returns something else as failed', function () {
    HubReporter::check('wrong', fn () => 'ok');

    expect(reportCheck(fetchReport()->json(), 'wrong'))->toBe(['key' => 'wrong', 'status' => 'failed', 'summary' => 'Check returned no valid result']);
});

it('reports a check over its time limit as failed', function () {
    $now = 1000.0;
    app()->instance(ReportBuilder::class, new ReportBuilder(app(CheckRegistry::class), clock: function () use (&$now) {
        return $now;
    }));
    HubReporter::check('slow', function () use (&$now) {
        $now += 6.1;

        return CheckResult::ok('Fine');
    });
    HubReporter::check('quick', function () use (&$now) {
        $now += 4.9;

        return CheckResult::ok('Fine');
    });

    $report = fetchReport()->json();

    expect(reportCheck($report, 'slow'))->toBe(['key' => 'slow', 'status' => 'failed', 'summary' => 'Took 6.1 s (limit 5 s)'])
        ->and(reportCheck($report, 'quick')['status'])->toBe('ok');
});

it('takes the time limit from the config', function () {
    config(['outspacershub.check_timeout_seconds' => 2.5]);
    $now = 0.0;
    app()->instance(ReportBuilder::class, new ReportBuilder(app(CheckRegistry::class), clock: function () use (&$now) {
        return $now;
    }));
    HubReporter::check('slow', function () use (&$now) {
        $now += 3;

        return CheckResult::ok('Fine');
    });

    expect(reportCheck(fetchReport()->json(), 'slow')['summary'])->toBe('Took 3.0 s (limit 2.5 s)');
});

it('reports the remaining checks as not run once 10 s of the report have passed', function () {
    $now = 0.0;
    app()->instance(ReportBuilder::class, new ReportBuilder(app(CheckRegistry::class), clock: function () use (&$now) {
        return $now;
    }));
    $ran = [];
    HubReporter::check('first', function () use (&$now, &$ran) {
        $ran[] = 'first';
        $now += 4.5;

        return CheckResult::ok('Fine');
    });
    HubReporter::check('second', function () use (&$now, &$ran) {
        $ran[] = 'second';
        $now += 4.5;

        return CheckResult::ok('Fine');
    });
    HubReporter::check('third', function () use (&$now, &$ran) {
        $ran[] = 'third';
        $now += 1.5;

        return CheckResult::ok('Fine');
    });
    HubReporter::check('fourth', function () use (&$ran) {
        $ran[] = 'fourth';

        return CheckResult::ok('Fine');
    }, 'Fourth check');

    $report = fetchReport()->assertOk()->json();

    expect($ran)->toBe(['first', 'second', 'third'])
        ->and(reportCheck($report, 'third')['status'])->toBe('ok')
        ->and(reportCheck($report, 'fourth'))->toBe(['key' => 'fourth', 'label' => 'Fourth check', 'status' => 'warning', 'summary' => 'Not run: report time budget used']);
});
