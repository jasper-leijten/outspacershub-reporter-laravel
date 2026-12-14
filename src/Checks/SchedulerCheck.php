<?php

namespace Outspacers\HubReporter\Checks;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Outspacers\HubReporter\Check;
use Outspacers\HubReporter\CheckResult;
use Outspacers\HubReporter\HubReporterServiceProvider;
use Outspacers\HubReporter\Support\Text;

/** The age of the heartbeat the scheduler writes every minute (see HubReporterServiceProvider). */
class SchedulerCheck implements Check
{
    public function run(): ?CheckResult
    {
        $lastRun = Cache::get(HubReporterServiceProvider::SCHEDULER_HEARTBEAT_KEY);
        if (! is_int($lastRun) && ! (is_string($lastRun) && ctype_digit($lastRun))) {
            return CheckResult::failed('Scheduler has not run');
        }

        $lastRun = (int) $lastRun;
        $age = max(0, now()->getTimestamp() - $lastRun);
        $summary = 'Last run '.Text::age($age).' ago';
        $metrics = ['age_seconds' => $age];
        $measuredAt = Carbon::createFromTimestamp($lastRun);

        if ($age > (int) config('outspacershub.scheduler.failed_after', 900)) {
            return CheckResult::failed($summary, $metrics, measuredAt: $measuredAt);
        }
        if ($age > (int) config('outspacershub.scheduler.warning_after', 300)) {
            return CheckResult::warning($summary, $metrics, measuredAt: $measuredAt);
        }

        return CheckResult::ok($summary, $metrics, measuredAt: $measuredAt);
    }
}
