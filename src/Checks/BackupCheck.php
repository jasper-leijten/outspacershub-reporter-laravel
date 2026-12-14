<?php

namespace Outspacers\HubReporter\Checks;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Outspacers\HubReporter\Check;
use Outspacers\HubReporter\CheckResult;
use Outspacers\HubReporter\Support\Text;
use Spatie\Backup\Config\Config as SpatieConfig;
use Spatie\Backup\Tasks\Monitor\BackupDestinationStatusFactory;
use Throwable;

/**
 * The newest backup of spatie/laravel-backup on each monitored destination, and spatie's own health
 * checks (`backup.monitor_backups`). The age is that of the stalest destination. Skipped when the
 * package is not installed or not configured.
 */
class BackupCheck implements Check
{
    public const CACHE_KEY = 'outspacershub:backup:state';

    private const CACHE_SECONDS = 600;

    public function __construct(private ?bool $installed = null) {}

    public function run(): ?CheckResult
    {
        $installed = $this->installed ?? class_exists(BackupDestinationStatusFactory::class);
        if (! $installed || ! is_array(config('backup.monitor_backups'))) {
            return null;
        }

        $state = $this->state();
        if ($state === null) {
            return null;
        }
        if ($state['stalest'] === null) {
            // spatie swallows listing errors, so an unreachable disk also lists no backups. Its
            // health status can't tell the two apart (MaximumAgeInDays fails on an empty disk too),
            // so whether each disk answered is recorded separately.
            return CheckResult::failed($state['reachable'] ? 'No backup found' : 'Backup disk not reachable');
        }

        $stalest = Carbon::createFromTimestamp($state['stalest']);
        $healthy = $state['healthy'];
        $age = max(0, now()->getTimestamp() - $stalest->getTimestamp());
        $summary = 'Newest backup '.Text::age($age).' old';
        if (! $healthy) {
            $summary .= '; the backup health check reports a problem';
        }
        $metrics = ['age_hours' => round($age / 3600, 1)];

        if ($age > 3600 * (int) config('outspacershub.backup.failed_after_hours', 50)) {
            return CheckResult::failed($summary, $metrics, measuredAt: $stalest);
        }
        if (! $healthy || $age > 3600 * (int) config('outspacershub.backup.warning_after_hours', 26)) {
            return CheckResult::warning($summary, $metrics, measuredAt: $stalest);
        }

        return CheckResult::ok($summary, $metrics, measuredAt: $stalest);
    }

    /**
     * Listing a remote backup disk is slow, so a listing with backups is kept 10 minutes; the age is
     * still computed against now. One without (none made yet, or a disk that did not answer) is not
     * kept, so the next report looks again. Only a failing cache store falls back to listing
     * directly; an error from the listing itself goes through (the report shows the check failed).
     *
     * @return array{stalest: ?int, healthy: bool, reachable: bool}|null
     */
    private function state(): ?array
    {
        try {
            $cached = Cache::get(self::CACHE_KEY);
        } catch (Throwable) {
            return $this->inspect();
        }
        if (is_array($cached)) {
            return $cached;
        }

        $state = $this->inspect();
        if ($state !== null && $state['stalest'] !== null) {
            try {
                Cache::put(self::CACHE_KEY, $state, self::CACHE_SECONDS);
            } catch (Throwable) {
                // Not kept: the next report lists again.
            }
        }

        return $state;
    }

    /**
     * @return array{stalest: ?int, healthy: bool, reachable: bool}|null the oldest of the destinations' newest backups
     *                                                  (null when one has none), and spatie's health; null without monitored backups
     */
    protected function inspect(): ?array
    {
        // v9 and later take a typed config object, v8 the plain config array.
        $monitored = class_exists(SpatieConfig::class)
            ? app(SpatieConfig::class)->monitoredBackups
            : config('backup.monitor_backups');
        $statuses = BackupDestinationStatusFactory::createForMonitorConfig($monitored);
        if ($statuses->isEmpty()) {
            return null;
        }

        $healthy = true;
        $reachable = true;
        $missing = false;
        $stalest = null;
        foreach ($statuses as $status) {
            $healthy = $status->isHealthy() && $healthy;
            $reachable = $status->backupDestination()->isReachable() && $reachable;
            $newest = $status->backupDestination()->newestBackup();
            if ($newest === null) {
                $missing = true;

                continue;
            }
            $time = $newest->date()->getTimestamp();
            $stalest = $stalest === null ? $time : min($stalest, $time);
        }

        return ['stalest' => $missing ? null : $stalest, 'healthy' => $healthy, 'reachable' => $reachable];
    }
}
