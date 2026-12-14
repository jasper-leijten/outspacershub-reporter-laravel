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
    /** When the check first found no heartbeat, so a cleared cache (e.g. `cache:clear` on deploy) warns before it fails. */
    public const FIRST_MISSING_KEY = 'outspacershub:scheduler:first_missing';

    public function run(): ?CheckResult
    {
        $failedAfter = (int) config('outspacershub.scheduler.failed_after', 900);
        $lastRun = Cache::get(HubReporterServiceProvider::SCHEDULER_HEARTBEAT_KEY);
        if (! is_int($lastRun) && ! (is_string($lastRun) && ctype_digit($lastRun))) {
            Cache::add(self::FIRST_MISSING_KEY, now()->getTimestamp(), now()->addDays(30));
            $firstMissing = Cache::get(self::FIRST_MISSING_KEY);
            $missingFor = is_numeric($firstMissing) ? now()->getTimestamp() - (int) $firstMissing : 0;

            return $missingFor > $failedAfter
                ? CheckResult::failed('Scheduler has not run')
                : CheckResult::warning('No scheduler heartbeat yet');
        }
        Cache::forget(self::FIRST_MISSING_KEY);

        $lastRun = (int) $lastRun;
        $age = max(0, now()->getTimestamp() - $lastRun);
        $summary = 'Last run '.Text::age($age).' ago';
        $metrics = ['age_seconds' => $age];
        $measuredAt = Carbon::createFromTimestamp($lastRun);

        if ($age > $failedAfter) {
            return CheckResult::failed($summary, $metrics, measuredAt: $measuredAt);
        }
        if ($age > (int) config('outspacershub.scheduler.warning_after', 300)) {
            return CheckResult::warning($summary, $metrics, measuredAt: $measuredAt);
        }

        return CheckResult::ok($summary, $metrics, measuredAt: $measuredAt);
    }
}
