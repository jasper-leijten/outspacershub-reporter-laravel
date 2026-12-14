<?php

namespace Outspacers\HubReporter\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use Outspacers\HubReporter\HubReporterServiceProvider;

abstract class TestCase extends Orchestra
{
    public const SECRET = 'ohr_test-secret-0123456789abcdef';

    protected function getPackageProviders($app): array
    {
        return [HubReporterServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('cache.default', 'array');
        $app['config']->set('outspacershub.secret', self::SECRET);
    }
}
