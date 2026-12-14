<?php

namespace Outspacers\HubReporter;

use Closure;
use Composer\InstalledVersions;
use Illuminate\Support\Carbon;
use Outspacers\HubReporter\Packages\ComposerLock;
use Outspacers\HubReporter\Support\Text;
use Throwable;

/**
 * Builds the protocol-1 report. Every value is cut to the Hub's limits here, so one long value never
 * makes the Hub reject the whole report, and a check that throws or runs too long becomes that check's
 * `failed` status. Summaries come from the checks; error text never reaches the report.
 */
class ReportBuilder
{
    /** The protocol's `reporter.name`: the Composer package name. */
    public const REPORTER_NAME = 'outspacers/hub-reporter';

    /** Sent when Composer can't tell the installed version; keep it in step with the release tag. */
    public const REPORTER_VERSION = '1.0.0';

    public const LIMITS = ['checks' => 30, 'metrics' => 10, 'versions' => 15, 'packages' => 5000, 'summary' => 200, 'label' => 80, 'key' => 40, 'version' => 64, 'environment' => 32];

    /** Keeps the package list well under the Hub's 1 MB response cap. */
    private const PACKAGE_BYTES = 800_000;

    /**
     * The Hub gives up on the report after 15 s. Once this much of it has gone to checks, the remaining
     * checks are reported as not run, so the Hub still gets an answer.
     */
    public const TIME_BUDGET_SECONDS = 10.0;

    private Closure $clock;

    /** @param  Closure|null  $clock  seconds as a float; a seam for the time limit tests */
    public function __construct(private CheckRegistry $registry, ?Closure $clock = null)
    {
        $this->clock = $clock ?? fn (): float => hrtime(true) / 1e9;
    }

    /** Composer's version of this package ("v1.0.0", "dev-main"), or null when it can't tell. */
    private static function installedVersion(): ?string
    {
        try {
            return InstalledVersions::isInstalled(self::REPORTER_NAME) ? InstalledVersions::getPrettyVersion(self::REPORTER_NAME) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** The version as reported: without a tag's leading "v", the constant when unknown, at most 32 characters. */
    public static function reporterVersion(?string $installed): string
    {
        $version = preg_replace('/^v(?=\d)/', '', (string) $installed);

        return $version === '' ? self::REPORTER_VERSION : Text::clamp($version, 32, ellipsis: false);
    }

    public function build(bool $withPackages): array
    {
        $statamic = InstalledVersions::isInstalled('statamic/cms');

        $report = [
            'protocol' => 1,
            'reporter' => ['name' => self::REPORTER_NAME, 'version' => self::reporterVersion(self::installedVersion())],
            'platform' => $statamic ? 'statamic' : 'laravel',
            'environment' => Text::clamp((string) app()->environment(), self::LIMITS['environment'], ellipsis: false),
            'versions' => $this->versions($statamic),
            'generated_at' => now()->toIso8601String(),
            'checks' => $this->checks(),
        ];

        if ($withPackages && ($packages = $this->packages()) !== null) {
            $report['packages'] = $packages;
        }

        return $report;
    }

    /** @return array<string, string> */
    private function versions(bool $statamic): array
    {
        $versions = ['php' => PHP_VERSION, 'laravel' => app()->version()];
        if ($statamic && is_string($version = InstalledVersions::getPrettyVersion('statamic/cms'))) {
            $versions['statamic'] = preg_replace('/^v(?=\d)/', '', $version);
        }
        $versions += $this->registry->versions();

        $valid = [];
        foreach ($versions as $key => $value) {
            $key = (string) $key;
            if ($key !== '' && Text::length($key) <= self::LIMITS['key'] && is_string($value) && Text::length($value) <= self::LIMITS['version']) {
                $valid[mb_scrub($key)] = mb_scrub($value);
            }
        }

        return array_slice($valid, 0, self::LIMITS['versions'], true);
    }

    /** @return list<array<string, mixed>> */
    private function checks(): array
    {
        $limit = config('outspacershub.check_timeout_seconds', 5);
        $limit = is_numeric($limit) && $limit > 0 ? (float) $limit : 5.0;

        $started = ($this->clock)();
        $checks = [];
        foreach ($this->registry->all() as $key => $entry) {
            if (count($checks) >= self::LIMITS['checks']) {
                break;
            }
            $check = ($this->clock)() - $started >= self::TIME_BUDGET_SECONDS
                ? $this->format($key, CheckResult::warning('Not run: report time budget used'), $entry['label'])
                : $this->run($key, $entry['check'], $entry['label'], $limit);
            if ($check !== null) {
                $checks[] = $check;
            }
        }

        return $checks;
    }

    /** @param Closure|Check|class-string<Check> $check */
    private function run(string $key, Closure|Check|string $check, ?string $label, float $limit): ?array
    {
        $start = ($this->clock)();
        $threw = false;
        try {
            $instance = is_string($check) ? app($check) : $check;
            $result = $instance instanceof Check ? $instance->run() : ($instance instanceof Closure ? $instance() : false);
        } catch (Throwable) {
            // Never the exception's text: it can hold a connection string or other configuration.
            $result = CheckResult::failed('Check threw an error');
            $threw = true;
        }
        $elapsed = ($this->clock)() - $start;

        if ($result === null) {
            return null;
        }
        if (! $result instanceof CheckResult) {
            $result = CheckResult::failed('Check returned no valid result');
        } elseif (! $threw && $elapsed > $limit) {
            // PHP cannot interrupt a running check, so the limit is enforced once it returns.
            $result = CheckResult::failed(sprintf('Took %.1f s (limit %s s)', $elapsed, Text::number($limit)));
        }

        return $this->format($key, $result, $label);
    }

    /** The result as the protocol's check object, cut to the Hub's limits. */
    private function format(string $key, CheckResult $result, ?string $label): array
    {
        $out = ['key' => $key];
        $label ??= $result->label;
        if ($label !== null && $label !== '') {
            $out['label'] = Text::clamp($label, self::LIMITS['label']);
        }
        $out['status'] = $result->status;
        $out['summary'] = Text::clamp($result->summary, self::LIMITS['summary']);

        $metrics = [];
        foreach ($result->metrics as $name => $value) {
            if (count($metrics) >= self::LIMITS['metrics']) {
                break;
            }
            if (is_string($name) && Text::length($name) <= self::LIMITS['key'] && (is_int($value) || (is_float($value) && is_finite($value)))) {
                $metrics[mb_scrub($name)] = $value;
            }
        }
        if ($metrics !== []) {
            $out['metrics'] = $metrics;
        }

        if ($result->measuredAt !== null) {
            $out['measured_at'] = Carbon::instance($result->measuredAt)->toIso8601String();
        }

        return $out;
    }

    /** @return array{generated_at: string, ecosystems: array{Packagist: list<array{0: string, 1: string}>}}|null */
    private function packages(): ?array
    {
        try {
            $lock = app(ComposerLock::class);
            $all = $lock->packages();
            $generatedAt = $lock->generatedAt();
        } catch (Throwable) {
            return null;
        }
        if ($all === []) {
            return null;
        }

        $list = [];
        $bytes = 0;
        foreach ($all as [$name, $version]) {
            $bytes += strlen($name) + strlen($version) + 8;
            if (count($list) >= self::LIMITS['packages'] || $bytes > self::PACKAGE_BYTES) {
                break;
            }
            $list[] = [$name, $version];
        }

        return ['generated_at' => $generatedAt ?? now()->toIso8601String(), 'ecosystems' => ['Packagist' => $list]];
    }
}
