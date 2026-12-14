<?php

namespace Outspacers\HubReporter\Checks;

use Outspacers\HubReporter\Check;
use Outspacers\HubReporter\CheckResult;
use Outspacers\HubReporter\Support\Text;
use Spatie\Backup\Config\Config as SpatieConfig;
use Spatie\Backup\Tasks\Monitor\BackupDestinationStatusFactory;

/**
 * The newest backup of spatie/laravel-backup on each monitored destination, and spatie's own health
 * checks (`backup.monitor_backups`). The age is that of the stalest destination. Skipped when the
 * package is not installed or not configured.
 */
class BackupCheck implements Check
{
    public function __construct(private ?bool $installed = null) {}

    public function run(): ?CheckResult
    {
        $installed = $this->installed ?? class_exists(BackupDestinationStatusFactory::class);
        if (! $installed || ! is_array(config('backup.monitor_backups'))) {
            return null;
        }

        // v9 and later take a typed config object, v8 the plain config array.
        $monitored = class_exists(SpatieConfig::class)
            ? app(SpatieConfig::class)->monitoredBackups
            : config('backup.monitor_backups');
        $statuses = BackupDestinationStatusFactory::createForMonitorConfig($monitored);
        if ($statuses->isEmpty()) {
            return null;
        }

        $healthy = true;
        $missing = false;
        $stalest = null;
        foreach ($statuses as $status) {
            $healthy = $status->isHealthy() && $healthy;
            $newest = $status->backupDestination()->newestBackup();
            if ($newest === null) {
                $missing = true;

                continue;
            }
            $date = $newest->date();
            if ($stalest === null || $date->lessThan($stalest)) {
                $stalest = $date;
            }
        }

        if ($missing || $stalest === null) {
            return CheckResult::failed('No backup found');
        }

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
}
