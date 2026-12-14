<?php

namespace Outspacers\HubReporter\Checks;

use Outspacers\HubReporter\Check;
use Outspacers\HubReporter\CheckResult;
use Outspacers\HubReporter\Support\Text;
use RuntimeException;

/** Free space on the disk that holds storage/. */
class DiskCheck implements Check
{
    public function run(): ?CheckResult
    {
        $free = @disk_free_space(storage_path());
        $total = @disk_total_space(storage_path());
        if ($free === false || $total === false) {
            throw new RuntimeException('Disk space unavailable');
        }

        return self::fromFreeAndTotal($free, $total);
    }

    public static function fromFreeAndTotal(float $free, float $total): CheckResult
    {
        if ($total <= 0) {
            return CheckResult::failed('Disk size unknown');
        }

        $percent = round($free / $total * 100, 1);
        $gb = 1024 ** 3;
        $summary = Text::number($percent).'% free ('.Text::number($free / $gb).' GB of '.Text::number($total / $gb).' GB)';
        $metrics = ['free_percent' => $percent, 'free_bytes' => (int) $free, 'total_bytes' => (int) $total];

        if ($percent < (float) config('outspacershub.disk.failed_below_percent', 5)) {
            return CheckResult::failed($summary, $metrics);
        }
        if ($percent < (float) config('outspacershub.disk.warning_below_percent', 10)) {
            return CheckResult::warning($summary, $metrics);
        }

        return CheckResult::ok($summary, $metrics);
    }
}
