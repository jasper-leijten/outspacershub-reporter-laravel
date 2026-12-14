<?php

namespace Outspacers\HubReporter\Checks;

use Outspacers\HubReporter\Check;
use Outspacers\HubReporter\CheckResult;

/** Debug pages show configuration and stack traces, so APP_DEBUG must be off in production. */
class DebugModeCheck implements Check
{
    public function run(): ?CheckResult
    {
        if (! config('app.debug')) {
            return CheckResult::ok('Debug mode is off');
        }

        return app()->environment('production')
            ? CheckResult::failed('Debug mode is on in production')
            : CheckResult::ok('Debug mode is on, but this is not production');
    }
}
