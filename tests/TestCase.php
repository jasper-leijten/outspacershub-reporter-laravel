<?php

namespace Outspacers\HubReporter\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use Outspacers\HubReporter\HubReporterServiceProvider;

abstract class TestCase extends Orchestra
{
    public const SECRET = 'ohr_test-secret-0123456789abcdef';

    /** Values a report must never contain. */
    public const APP_KEY = 'base64:cmVwb3J0ZXItdGVzdC1hcHAta2V5LTMyLWJ5dGVzISE=';

    public const DB_PASSWORD = 'db-Passw0rd-not-in-report';

    protected function getPackageProviders($app): array
    {
        return [HubReporterServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('cache.default', 'array');
        $app['config']->set('outspacershub.secret', self::SECRET);
        $app['config']->set('app.key', self::APP_KEY);
        $app['config']->set('database.connections.testing.password', self::DB_PASSWORD);
    }
}
