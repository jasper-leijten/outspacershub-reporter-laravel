<?php

namespace Outspacers\HubReporter;

use Closure;
use InvalidArgumentException;

/**
 * The checks of the report, in order: the built-in ones first, then the app's own. Registering a
 * key again replaces the earlier check, so an app can override a built-in one.
 */
class CheckRegistry
{
    public const KEY = '/^[a-z][a-z0-9_]{0,39}\z/';

    /** @var array<string, array{check: Closure|Check|class-string<Check>, label: ?string}> */
    private array $checks = [];

    /** @var array<string, string> */
    private array $versions = [];

    /** @param Closure|Check|class-string<Check> $check */
    public function register(string $key, Closure|Check|string $check, ?string $label = null): void
    {
        if (! preg_match(self::KEY, $key)) {
            throw new InvalidArgumentException('A check key starts with a-z and holds at most 40 characters a-z, 0-9 and _.');
        }

        $this->checks[$key] = ['check' => $check, 'label' => $label];
    }

    /** @return array<string, array{check: Closure|Check|class-string<Check>, label: ?string}> */
    public function all(): array
    {
        return $this->checks;
    }

    public function version(string $key, string $value): void
    {
        $this->versions[$key] = $value;
    }

    /** @return array<string, string> */
    public function versions(): array
    {
        return $this->versions;
    }
}
