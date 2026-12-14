<?php

use Outspacers\HubReporter\Signature;

it('matches the shared signing vectors', function () {
    expect(vectors())->not->toBeEmpty();
    foreach (vectors() as $v) {
        expect(Signature::sign($v['secret'], Signature::canonical($v['method'], $v['path'], $v['timestamp'], $v['nonce'], $v['body'])))
            ->toBe($v['signature'], $v['name']);
    }
});

it('builds the documented canonical string', function () {
    $lines = explode("\n", Signature::canonical('get', '/outspacershub/report?packages=1', '1797240000', 'abc', ''));

    expect($lines)->toHaveCount(5)
        ->and($lines[0])->toBe('GET')
        ->and($lines[1])->toBe('/outspacershub/report?packages=1')
        ->and($lines[4])->toBe(hash('sha256', ''));
});

it('has no dependencies, so the Hub can require it on its own', function () {
    $source = file_get_contents(__DIR__.'/../src/Signature.php');

    expect($source)->not->toMatch('/^use\s/m');
});
