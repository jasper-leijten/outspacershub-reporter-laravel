# outspacers/hub-reporter

A signed report endpoint that lets OutspacersHub monitor a Laravel (or Statamic) app. The Hub polls
`GET /outspacershub/report` every few minutes; the app answers with its versions, a few health checks
and, once a day, its installed packages. The report never contains secrets, environment values or
error text.

Requires PHP 8.2+ and Laravel 11+.

## Install

The package is not on Packagist. Add this repository to the app's `composer.json`, then require it:

```sh
composer config repositories.outspacershub-reporter vcs https://github.com/jasper-leijten/outspacershub-reporter-laravel
composer require outspacers/hub-reporter:^1.0
```

Put the Monitoring secret you set for the site in OutspacersHub in `.env`:

```dotenv
OUTSPACERSHUB_SECRET=...
```

If the app caches its config (`php artisan config:cache`, common on deploy), run `config:cache` again
after adding it; until then the cached config has no secret. Without it the report route answers 404.
If it caches its routes (`php artisan route:cache`), run `route:cache` again after installing the
package (or changing its `path`), so the cached routes include the report route.
The route registers itself, outside the `web` middleware
group, so it has no session, cookies or CSRF.

To change the thresholds or the path, publish the config to `config/outspacershub.php`:

```sh
php artisan vendor:publish --tag=outspacershub-config
```

### App in a subdirectory

The signature covers the path the request arrives at. For an app served from a subdirectory
(`https://example.com/shop`), set the site's Report path in OutspacersHub to the subdirectory plus the
configured `path`, e.g. `/shop/outspacershub/report`.

## Requirements on the app

- **The scheduler must run every minute** (`* * * * * php artisan schedule:run`). The package adds a
  task that writes a heartbeat to the cache each minute; the `scheduler` check reads it. After the
  cache is emptied (e.g. `cache:clear` on deploy) it reports `warning` "No scheduler heartbeat yet"
  until the next run, and `failed` only when 15 min pass without one.
- **A shared, persistent cache store.** The nonces (replay protection) and the scheduler heartbeat live
  in the default cache store. With the `array` driver neither survives the request: replays are not
  caught, and the `scheduler` check never gets past `warning` "No scheduler heartbeat yet" (it never
  turns `failed`, so a scheduler that stopped goes unnoticed). Use `file`, `database`, `redis` or
  similar, shared by the web server and the scheduler.

## Checks

| Key | What it looks at | Warning | Failed |
|---|---|---|---|
| `database` | `select 1` on the default connection, with its latency | | no answer |
| `scheduler` | age of the scheduler heartbeat | after 5 min, or no heartbeat seen yet | after 15 min, or no heartbeat for 15 min |
| `queue` | failed jobs in the last 24 h and the oldest waiting job; skipped when jobs run in the request (`sync`, `null`, `deferred`, `background`) | any failed job in 24 h, or a waiting job older than 15 min | a waiting job older than 60 min |
| `backup` | newest backup of [spatie/laravel-backup](https://github.com/spatie/laravel-backup) on each monitored disk, and spatie's own health checks; skipped without spatie | older than 26 h, or a spatie health check fails | older than 50 h, or no backup |
| `disk` | free space on the disk holding `storage/` | under 10% | under 5% |
| `debug_mode` | `APP_DEBUG` in production | | on |

The queue check looks at the default queue of the default connection. The oldest waiting job is
known for the `database` and `redis` drivers. With `redis` its age counts from when the job was first
pushed, so a job released back for a retry looks older than its wait. Failed jobs are counted for the
`database` and `database-uuids` failers, from the newest 1,000 rows (shown as "1000+" when that many
failed in 24 h). Other failers would have to load every failed job, so they are left out.

Each check has a time limit (`check_timeout_seconds`, default 5). PHP cannot interrupt a running check,
so a check that takes longer reports `failed` once it returns. The Hub waits 15 s for the report, so
once 10 s have gone to checks, the remaining ones report `warning` "Not run: report time budget used".
An unreachable database host can hang until PHP's connect timeout; set a short one on the connection,
e.g. `'options' => [PDO::ATTR_TIMEOUT => 3]` in `config/database.php`. A check that throws reports
`failed` with "Check threw an error", never the exception's text; the other checks still run.

The backup check lists the backup disks at most every 10 minutes (cached); the age is always
computed against now. A listing without backups is not cached. spatie's listing hides a disk that
can't be reached, so the check asks each disk whether it answers and reports `failed` "Backup disk
not reachable" or "No backup found".

### Your own checks

Register them in a service provider's `boot()`:

```php
use Outspacers\HubReporter\CheckResult;
use Outspacers\HubReporter\HubReporter;

HubReporter::check('scan_import', function () {
    $last = cache('scan_import:last_success'); // a Carbon instance or null

    return $last && $last->greaterThan(now()->subHours(26))
        ? CheckResult::ok('Last import succeeded recently')
        : CheckResult::failed('No successful import in 26 h');
}, 'DOCX scan import');
```

- The key matches `^[a-z][a-z0-9_]{0,39}$`; using a built-in key replaces that check. Any other key
  throws an `InvalidArgumentException` at registration, so the app fails to boot: use literal keys,
  never ones built from data.
- The check is a closure, a class implementing `Outspacers\HubReporter\Check` or its class name.
  Return `null` to leave the check out.
- `CheckResult::ok|warning|failed($summary, $metrics = [], $label = null, $measuredAt = null)`.
  Summaries are cut to 200 characters and labels to 80; up to 10 numeric metrics are kept. Write
  summaries that describe, never ones that echo configuration.
- `HubReporter::version('app', '2.3.1')` adds a version to the report. The report holds 15 at most,
  and `php`, `laravel` and (on Statamic) `statamic` count toward them; those three always come from the
  app itself, so registering one of their keys has no effect.

## Security model

- The Hub signs each request with HMAC-SHA256 over the method, the path and query, a timestamp, a
  nonce and the body hash, using the shared secret.
- A timestamp more than 300 s from the app's clock is rejected, and so is a nonce already seen in that
  window. Only a correctly signed request records its nonce.
- Every rejection is a 401 with an empty body. Without a secret the route answers 404, as if it did
  not exist. If the cache store fails, the route answers an empty 503, and if the report itself cannot
  be built, an empty 500: never an error page, which in debug mode could show configuration.
- The report is read-only and sent with `Cache-Control: no-store`.

## License

MIT
