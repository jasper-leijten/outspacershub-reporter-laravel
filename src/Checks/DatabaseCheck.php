<?php

namespace Outspacers\HubReporter\Checks;

use Illuminate\Support\Facades\DB;
use Outspacers\HubReporter\Check;
use Outspacers\HubReporter\CheckResult;
use Throwable;

/** `select 1` on the default connection, with its latency. */
class DatabaseCheck implements Check
{
    public function run(): ?CheckResult
    {
        try {
            $connection = DB::connection();
            $start = hrtime(true);
            $connection->select('select 1');
            $latency = (int) round((hrtime(true) - $start) / 1e6);
        } catch (Throwable) {
            // Never the error text: it can hold the host, user or password.
            return CheckResult::failed('Database did not answer');
        }

        try {
            $title = method_exists($connection, 'getDriverTitle') ? (string) $connection->getDriverTitle() : 'Database';
        } catch (Throwable) {
            $title = 'Database';
        }

        return CheckResult::ok("{$title} answered in {$latency} ms", ['latency_ms' => $latency]);
    }
}
