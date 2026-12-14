<?php

namespace Outspacers\HubReporter;

use DateTimeInterface;

/**
 * The outcome of one check. A summary describes what was found; it never echoes configuration,
 * environment values or error text. The report builder cuts the summary to 200 characters, the label
 * to 80 and the metrics to 10 numeric values.
 */
final class CheckResult
{
    public const OK = 'ok';

    public const WARNING = 'warning';

    public const FAILED = 'failed';

    /** @param array<string, int|float> $metrics */
    private function __construct(
        public readonly string $status,
        public readonly string $summary,
        public readonly array $metrics = [],
        public readonly ?string $label = null,
        public readonly ?DateTimeInterface $measuredAt = null,
    ) {}

    /** @param array<string, int|float> $metrics */
    public static function ok(string $summary, array $metrics = [], ?string $label = null, ?DateTimeInterface $measuredAt = null): self
    {
        return new self(self::OK, $summary, $metrics, $label, $measuredAt);
    }

    /** @param array<string, int|float> $metrics */
    public static function warning(string $summary, array $metrics = [], ?string $label = null, ?DateTimeInterface $measuredAt = null): self
    {
        return new self(self::WARNING, $summary, $metrics, $label, $measuredAt);
    }

    /** @param array<string, int|float> $metrics */
    public static function failed(string $summary, array $metrics = [], ?string $label = null, ?DateTimeInterface $measuredAt = null): self
    {
        return new self(self::FAILED, $summary, $metrics, $label, $measuredAt);
    }
}
