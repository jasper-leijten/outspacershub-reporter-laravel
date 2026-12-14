<?php

use Illuminate\Support\Facades\Cache;
use Outspacers\HubReporter\Packages\ComposerLock;

it('lists the installed packages without the dev packages, with the v stripped', function () {
    $packages = (new ComposerLock(__DIR__.'/Fixtures/composer.lock'))->packages();

    expect($packages)->toBe([['laravel/framework', '13.1.0'], ['guzzlehttp/guzzle', '7.9.2'], ['statamic/cms', '6.0.3']]);
});

it('caches the list until the lock file changes', function () {
    $lock = tempnam(sys_get_temp_dir(), 'lock');
    file_put_contents($lock, json_encode(['packages' => [['name' => 'a/b', 'version' => 'v1.0.0']], 'packages-dev' => []]));
    $first = 'outspacershub:packages:'.md5_file($lock);

    try {
        expect((new ComposerLock($lock))->packages())->toBe([['a/b', '1.0.0']])
            ->and(Cache::has($first))->toBeTrue();

        // Served from the cache while the lock is unchanged.
        Cache::forever($first, [['cached/list', '9.9.9']]);
        expect((new ComposerLock($lock))->packages())->toBe([['cached/list', '9.9.9']]);

        file_put_contents($lock, json_encode(['packages' => [['name' => 'a/b', 'version' => 'v1.1.0']], 'packages-dev' => []]));
        $second = 'outspacershub:packages:'.md5_file($lock);

        expect($second)->not->toBe($first)
            ->and((new ComposerLock($lock))->packages())->toBe([['a/b', '1.1.0']])
            ->and(Cache::has($second))->toBeTrue();
    } finally {
        unlink($lock);
    }
});

it('returns no packages for a missing or unreadable lock file', function () {
    $broken = tempnam(sys_get_temp_dir(), 'lock');
    file_put_contents($broken, '{not json');

    try {
        expect((new ComposerLock(__DIR__.'/Fixtures/missing.lock'))->packages())->toBe([])
            ->and((new ComposerLock($broken))->packages())->toBe([]);
    } finally {
        unlink($broken);
    }
});

it('skips entries that do not fit the protocol', function () {
    $lock = tempnam(sys_get_temp_dir(), 'lock');
    file_put_contents($lock, json_encode(['packages' => [
        ['name' => 'ok/package', 'version' => 'v2.0.0'],
        ['name' => 'no/version'],
        ['name' => 'long/version', 'version' => str_repeat('1', 65)],
        ['name' => 'v/'.str_repeat('n', 213), 'version' => '1.0.0'],
        ['version' => '1.0.0'],
        'not an object',
        ['name' => 'dev/branch', 'version' => 'dev-main'],
    ]]));

    try {
        expect((new ComposerLock($lock))->packages())->toBe([['ok/package', '2.0.0'], ['dev/branch', 'dev-main']]);
    } finally {
        unlink($lock);
    }
});
