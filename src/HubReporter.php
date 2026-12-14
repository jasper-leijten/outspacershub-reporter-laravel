<?php

namespace Outspacers\HubReporter;

use Closure;

/**
 * The app's entry point, for example in a service provider's boot():
 *
 *     HubReporter::check('scan_import', fn () => CheckResult::ok('Last import 2 h ago'), 'DOCX scan import');
 */
final class HubReporter
{
    /**
     * Adds a check to the report, or replaces the one with the same key. $check is a closure returning
     * a CheckResult (or null to leave it out), a Check instance or the class name of a Check.
     *
     * @param  Closure|Check|class-string<Check>  $check
     */
    public static function check(string $key, Closure|Check|string $check, ?string $label = null): void
    {
        app(CheckRegistry::class)->register($key, $check, $label);
    }

    /** Adds a version to the report's versions, for example the app's own release. */
    public static function version(string $key, string $value): void
    {
        app(CheckRegistry::class)->version($key, $value);
    }
}
