<?php

namespace Outspacers\HubReporter;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Outspacers\HubReporter\Http\ReportController;
use Outspacers\HubReporter\Http\VerifySignature;

class HubReporterServiceProvider extends ServiceProvider
{
    public const SCHEDULER_HEARTBEAT_KEY = 'outspacershub:scheduler:last_run';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/outspacershub.php', 'outspacershub');
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/outspacershub.php' => config_path('outspacershub.php'),
        ], 'outspacershub-config');

        if (! $this->app->routesAreCached()) {
            // Only VerifySignature: no `web` group, so no session, cookies or CSRF.
            Route::get(config('outspacershub.path', '/outspacershub/report'), ReportController::class)
                ->middleware(VerifySignature::class)
                ->name('outspacershub.report');
        }

        // The scheduler check reads this heartbeat.
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->call(fn () => Cache::forever(self::SCHEDULER_HEARTBEAT_KEY, now()->getTimestamp()))
                ->everyMinute()
                ->name('outspacershub:scheduler-heartbeat');
        });
    }
}
