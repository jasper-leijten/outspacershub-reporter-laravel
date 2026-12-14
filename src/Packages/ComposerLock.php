<?php

namespace Outspacers\HubReporter\Packages;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The installed packages from the app's composer.lock (`packages`, not `packages-dev`), as
 * [name, version] pairs for the Hub's advisory check. Cached until the lock file changes.
 */
class ComposerLock
{
    public function __construct(private ?string $path = null) {}

    /** @return list<array{0: string, 1: string}> empty when the lock file is missing or unreadable */
    public function packages(): array
    {
        $path = $this->path();
        $hash = is_file($path) ? @md5_file($path) : false;
        if ($hash === false) {
            return [];
        }

        try {
            return Cache::remember("outspacershub:packages:{$hash}", now()->addDays(30), fn () => $this->read($path));
        } catch (Throwable) {
            return $this->read($path);
        }
    }

    /** When the lock file last changed, as the list's generated_at. */
    public function generatedAt(): ?string
    {
        $time = @filemtime($this->path());

        return $time === false ? null : Carbon::createFromTimestamp($time)->toIso8601String();
    }

    private function path(): string
    {
        return $this->path ?? base_path('composer.lock');
    }

    /** @return list<array{0: string, 1: string}> */
    private function read(string $path): array
    {
        try {
            $lock = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return [];
        }

        $packages = [];
        foreach (is_array($lock['packages'] ?? null) ? $lock['packages'] : [] as $package) {
            $name = is_array($package) ? ($package['name'] ?? null) : null;
            $version = is_array($package) ? ($package['version'] ?? null) : null;
            if (! is_string($name) || ! is_string($version) || $name === '') {
                continue;
            }
            $version = preg_replace('/^v(?=\d)/', '', $version);
            // The protocol's limits; names and versions are ASCII.
            if (strlen($name) > 214 || strlen($version) > 64) {
                continue;
            }
            $packages[] = [$name, $version];
        }

        return $packages;
    }
}
