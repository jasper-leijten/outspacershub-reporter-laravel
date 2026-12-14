<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\RedisQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Outspacers\HubReporter\CheckResult;
use Outspacers\HubReporter\Checks\BackupCheck;
use Outspacers\HubReporter\Checks\DatabaseCheck;
use Outspacers\HubReporter\Checks\DebugModeCheck;
use Outspacers\HubReporter\Checks\DiskCheck;
use Outspacers\HubReporter\Checks\QueueCheck;
use Outspacers\HubReporter\Checks\SchedulerCheck;
use Outspacers\HubReporter\HubReporterServiceProvider;
use Outspacers\HubReporter\Tests\TestCase;

it('reports the database ok with its latency', function () {
    $result = (new DatabaseCheck)->run();

    expect($result->status)->toBe(CheckResult::OK)
        ->and($result->summary)->toMatch('/^SQLite answered in \d+ ms$/')
        ->and($result->metrics)->toHaveKey('latency_ms')
        ->and($result->metrics['latency_ms'])->toBeInt();
});

it('reports the database failed without its error text when it does not answer', function () {
    config(['database.connections.broken' => ['driver' => 'sqlite', 'database' => '/nonexistent/secret-dir/db.sqlite', 'password' => TestCase::DB_PASSWORD]]);
    config(['database.default' => 'broken']);

    $result = (new DatabaseCheck)->run();

    expect($result->status)->toBe(CheckResult::FAILED)
        ->and($result->summary)->toBe('Database did not answer')
        ->and($result->metrics)->toBe([]);
});

it('reports the scheduler from its heartbeat', function () {
    $this->freezeTime();
    $at = fn (int $secondsAgo) => cache()->forever(HubReporterServiceProvider::SCHEDULER_HEARTBEAT_KEY, now()->getTimestamp() - $secondsAgo);

    $at(40);
    $result = (new SchedulerCheck)->run();
    expect($result->status)->toBe(CheckResult::OK)
        ->and($result->summary)->toBe('Last run 40 s ago')
        ->and($result->metrics)->toBe(['age_seconds' => 40])
        ->and($result->measuredAt->getTimestamp())->toBe(now()->getTimestamp() - 40);

    $at(300);
    expect((new SchedulerCheck)->run()->status)->toBe(CheckResult::OK);

    $at(6 * 60);
    $result = (new SchedulerCheck)->run();
    expect($result->status)->toBe(CheckResult::WARNING)
        ->and($result->summary)->toBe('Last run 6 min ago');

    $at(16 * 60);
    $result = (new SchedulerCheck)->run();
    expect($result->status)->toBe(CheckResult::FAILED)
        ->and($result->summary)->toBe('Last run 16 min ago');

    $at(3 * 3600);
    expect((new SchedulerCheck)->run()->summary)->toBe('Last run 3 h ago');
});

it('warns while no scheduler heartbeat has been seen yet and fails after 15 min without one', function () {
    $this->freezeTime();

    $result = (new SchedulerCheck)->run();
    expect($result->status)->toBe(CheckResult::WARNING)
        ->and($result->summary)->toBe('No scheduler heartbeat yet')
        ->and($result->metrics)->toBe([]);

    $this->travel(14)->minutes();
    expect((new SchedulerCheck)->run()->status)->toBe(CheckResult::WARNING);

    $this->travel(61)->seconds();
    $result = (new SchedulerCheck)->run();
    expect($result->status)->toBe(CheckResult::FAILED)
        ->and($result->summary)->toBe('Scheduler has not run');

    // A heartbeat clears the marker, so a later missing heartbeat (e.g. cache:clear on deploy) warns first again.
    cache()->forever(HubReporterServiceProvider::SCHEDULER_HEARTBEAT_KEY, now()->getTimestamp());
    expect((new SchedulerCheck)->run()->status)->toBe(CheckResult::OK)
        ->and(cache()->has(SchedulerCheck::FIRST_MISSING_KEY))->toBeFalse();

    cache()->forget(HubReporterServiceProvider::SCHEDULER_HEARTBEAT_KEY);
    $this->travel(1)->hours();
    expect((new SchedulerCheck)->run()->summary)->toBe('No scheduler heartbeat yet');
});

it('skips the queue check for the sync driver', function () {
    config(['queue.default' => 'sync']);

    expect((new QueueCheck)->run())->toBeNull();
});

/** A database queue on the test connection, with the jobs and failed_jobs tables. */
function useDatabaseQueue(): void
{
    config([
        'queue.default' => 'database',
        'queue.connections.database' => ['driver' => 'database', 'connection' => null, 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90],
        'queue.failed' => ['driver' => 'database-uuids', 'database' => config('database.default'), 'table' => 'failed_jobs'],
    ]);
    Schema::create('jobs', function (Blueprint $table) {
        $table->id();
        $table->string('queue');
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
    Schema::create('failed_jobs', function (Blueprint $table) {
        $table->id();
        $table->string('uuid')->unique();
        $table->text('connection');
        $table->text('queue');
        $table->longText('payload');
        $table->longText('exception');
        $table->timestamp('failed_at')->useCurrent();
    });
}

function waitingJob(int $minutesAgo, bool $reserved = false, string $queue = 'default'): void
{
    $at = now()->subMinutes($minutesAgo)->getTimestamp();
    DB::table('jobs')->insert(['queue' => $queue, 'payload' => '{}', 'attempts' => 0, 'reserved_at' => $reserved ? $at : null, 'available_at' => $at, 'created_at' => $at]);
}

function failedJob(int $hoursAgo): void
{
    DB::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'PDOException: mysql://root:secret@db', 'failed_at' => now()->subHours($hoursAgo)]);
}

it('reports a database queue ok when nothing failed and nothing waits long', function () {
    $this->freezeTime();
    useDatabaseQueue();
    failedJob(30);
    waitingJob(2);
    waitingJob(40, reserved: true);

    $result = (new QueueCheck)->run();

    expect($result->status)->toBe(CheckResult::OK)
        ->and($result->summary)->toBe('No failed jobs in 24 h, oldest waiting job 2 min')
        ->and($result->metrics)->toBe(['failed_jobs_24h' => 0, 'waiting_jobs' => 1, 'oldest_waiting_seconds' => 120]);
});

it('warns about a failed job in the last 24 h', function () {
    $this->freezeTime();
    useDatabaseQueue();
    failedJob(2);

    $result = (new QueueCheck)->run();

    expect($result->status)->toBe(CheckResult::WARNING)
        ->and($result->summary)->toBe('1 failed job in 24 h, no jobs waiting')
        ->and($result->summary)->not->toContain('secret')
        ->and($result->metrics)->toBe(['failed_jobs_24h' => 1, 'waiting_jobs' => 0]);
});

it('warns about a job waiting over 15 min and fails one waiting over 60 min', function () {
    $this->freezeTime();
    useDatabaseQueue();

    waitingJob(16);
    $result = (new QueueCheck)->run();
    expect($result->status)->toBe(CheckResult::WARNING)
        ->and($result->summary)->toBe('No failed jobs in 24 h, oldest waiting job 16 min');

    waitingJob(61);
    $result = (new QueueCheck)->run();
    expect($result->status)->toBe(CheckResult::FAILED)
        ->and($result->summary)->toBe('No failed jobs in 24 h, oldest waiting job 1 h 1 min');
});

it('counts only the jobs on the connection\'s default queue', function () {
    $this->freezeTime();
    useDatabaseQueue();
    config(['queue.connections.database.queue' => 'main']);
    waitingJob(3, queue: 'main');
    waitingJob(90, queue: 'mail');

    $result = (new QueueCheck)->run();

    expect($result->status)->toBe(CheckResult::OK)
        ->and($result->summary)->toBe('No failed jobs in 24 h, oldest waiting job 3 min')
        ->and($result->metrics['waiting_jobs'])->toBe(1);
});

it('reads at most 1000 failed jobs and says so', function () {
    $this->freezeTime();
    useDatabaseQueue();
    $rows = [];
    foreach (range(1, QueueCheck::FAILED_JOBS_CAP + 5) as $i) {
        $rows[] = ['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => '', 'failed_at' => now()->subMinutes($i)];
    }
    foreach (array_chunk($rows, 100) as $chunk) {
        DB::table('failed_jobs')->insert($chunk);
    }

    $result = (new QueueCheck)->run();

    expect($result->status)->toBe(CheckResult::WARNING)
        ->and($result->summary)->toBe('1000+ failed jobs in 24 h, no jobs waiting')
        ->and($result->metrics['failed_jobs_24h'])->toBe(1000);
});

it('leaves failed jobs out for a failer that can only list them all', function () {
    $this->freezeTime();
    useDatabaseQueue();
    config(['queue.failed' => ['driver' => 'file', 'path' => storage_path('framework/cache/failed-jobs.json')]]);
    app()->forgetInstance('queue.failer');
    waitingJob(16);

    $result = (new QueueCheck)->run();

    expect($result->status)->toBe(CheckResult::WARNING)
        ->and($result->summary)->toBe('Oldest waiting job 16 min')
        ->and($result->metrics)->toBe(['waiting_jobs' => 1, 'oldest_waiting_seconds' => 960]);
});

it('reads a redis queue through its public pending-job methods', function () {
    $this->freezeTime();
    config([
        'queue.default' => 'redis',
        'queue.connections.redis' => ['driver' => 'redis', 'connection' => 'default', 'queue' => 'default'],
        'queue.failed' => ['driver' => 'null'],
    ]);
    $redis = Mockery::mock(RedisQueue::class);
    $redis->shouldReceive('pendingSize')->once()->andReturn(3);
    $redis->shouldReceive('creationTimeOfOldestPendingJob')->once()->andReturn(now()->subMinutes(20)->getTimestamp());
    $redis->shouldNotReceive('getConnection');
    Queue::shouldReceive('connection')->with('redis')->andReturn($redis);

    $result = (new QueueCheck)->run();

    expect($result->status)->toBe(CheckResult::WARNING)
        ->and($result->summary)->toBe('No failed jobs in 24 h, oldest waiting job 20 min')
        ->and($result->metrics)->toBe(['failed_jobs_24h' => 0, 'waiting_jobs' => 3, 'oldest_waiting_seconds' => 1200]);
});

it('reports an empty redis queue without asking for its oldest job', function () {
    config([
        'queue.default' => 'redis',
        'queue.connections.redis' => ['driver' => 'redis', 'connection' => 'default', 'queue' => 'default'],
        'queue.failed' => ['driver' => 'null'],
    ]);
    $redis = Mockery::mock(RedisQueue::class);
    $redis->shouldReceive('pendingSize')->once()->andReturn(0);
    $redis->shouldNotReceive('creationTimeOfOldestPendingJob');
    Queue::shouldReceive('connection')->with('redis')->andReturn($redis);

    $result = (new QueueCheck)->run();

    expect($result->status)->toBe(CheckResult::OK)
        ->and($result->summary)->toBe('No failed jobs in 24 h, no jobs waiting');
});

it('skips the queue check when nothing can be measured', function () {
    config([
        'queue.default' => 'sqs',
        'queue.connections.sqs' => ['driver' => 'sqs'],
        'queue.failed' => ['driver' => 'dynamodb'],
    ]);

    expect((new QueueCheck)->run())->toBeNull();
});

it('skips the backup check when spatie/laravel-backup is absent', function () {
    expect((new BackupCheck(installed: false))->run())->toBeNull();
});

it('skips the backup check when spatie/laravel-backup is not configured', function () {
    expect(config('backup'))->toBeNull()
        ->and((new BackupCheck)->run())->toBeNull();
});

it('reports the age of the newest spatie backup', function () {
    $this->freezeTime();
    $root = sys_get_temp_dir().'/outspacershub-backup-'.bin2hex(random_bytes(4));
    config(['filesystems.disks.backups' => ['driver' => 'local', 'root' => $root]]);
    $this->app->register(Spatie\Backup\BackupServiceProvider::class);
    config(['backup.monitor_backups' => [['name' => 'site', 'disks' => ['backups'], 'health_checks' => []]]]);
    $backupAt = function (int $hoursAgo) use ($root) {
        @mkdir("{$root}/site", 0777, true);
        array_map('unlink', glob("{$root}/site/*.zip"));
        Cache::forget(BackupCheck::CACHE_KEY);
        touch("{$root}/site/".now()->subHours($hoursAgo)->format('Y-m-d-H-i-s').'.zip');
    };

    try {
        @mkdir("{$root}/site", 0777, true);
        $result = (new BackupCheck)->run();
        expect($result->status)->toBe(CheckResult::FAILED)
            ->and($result->summary)->toBe('No backup found');

        $backupAt(3);
        $result = (new BackupCheck)->run();
        expect($result->status)->toBe(CheckResult::OK)
            ->and($result->summary)->toBe('Newest backup 3 h old')
            ->and($result->metrics)->toBe(['age_hours' => 3.0])
            ->and($result->measuredAt->getTimestamp())->toBe(now()->subHours(3)->getTimestamp());

        $backupAt(27);
        expect((new BackupCheck)->run()->status)->toBe(CheckResult::WARNING);

        $backupAt(51);
        expect((new BackupCheck)->run()->status)->toBe(CheckResult::FAILED);
    } finally {
        array_map('unlink', glob("{$root}/site/*") ?: []);
        @rmdir("{$root}/site");
        @rmdir($root);
    }
});

it('warns when spatie\'s own health checks find a problem', function () {
    $this->freezeTime();
    $root = sys_get_temp_dir().'/outspacershub-backup-'.bin2hex(random_bytes(4));
    config(['filesystems.disks.backups' => ['driver' => 'local', 'root' => $root]]);
    $this->app->register(Spatie\Backup\BackupServiceProvider::class);
    config(['backup.monitor_backups' => [['name' => 'site', 'disks' => ['backups'], 'health_checks' => [
        Spatie\Backup\Tasks\Monitor\HealthChecks\MaximumAgeInDays::class => 1,
    ]]]]);
    @mkdir("{$root}/site", 0777, true);
    touch("{$root}/site/".now()->subHours(25)->format('Y-m-d-H-i-s').'.zip');

    try {
        $result = (new BackupCheck)->run();
    } finally {
        array_map('unlink', glob("{$root}/site/*") ?: []);
        @rmdir("{$root}/site");
        @rmdir($root);
    }

    expect($result->status)->toBe(CheckResult::WARNING)
        ->and($result->summary)->toBe('Newest backup 25 h old; the backup health check reports a problem');
});

/** A spatie backup set-up on a temporary local disk; returns its root. */
function spatieBackups(array $healthChecks = []): string
{
    $root = sys_get_temp_dir().'/outspacershub-backup-'.bin2hex(random_bytes(4));
    config(['filesystems.disks.backups' => ['driver' => 'local', 'root' => $root]]);
    app()->register(Spatie\Backup\BackupServiceProvider::class);
    config(['backup.monitor_backups' => [['name' => 'site', 'disks' => ['backups'], 'health_checks' => $healthChecks]]]);
    @mkdir("{$root}/site", 0777, true);

    return $root;
}

function removeBackups(string $root): void
{
    array_map('unlink', glob("{$root}/site/*") ?: []);
    @rmdir("{$root}/site");
    @rmdir($root);
}

it('lists the backups at most every 10 minutes', function () {
    $this->freezeTime();
    $root = spatieBackups();
    $file = "{$root}/site/".now()->subHours(3)->format('Y-m-d-H-i-s').'.zip';
    touch($file);

    try {
        expect((new BackupCheck)->run()->summary)->toBe('Newest backup 3 h old');

        unlink($file);
        $this->travel(5)->minutes();
        expect((new BackupCheck)->run()->summary)->toBe('Newest backup 3 h 5 min old');

        $this->travel(6)->minutes();
        expect((new BackupCheck)->run()->summary)->toBe('No backup found');
    } finally {
        removeBackups($root);
    }
});

it('does not keep a listing without backups, so a new backup shows on the next report', function () {
    $this->freezeTime();
    $root = spatieBackups();

    try {
        expect((new BackupCheck)->run()->summary)->toBe('No backup found')
            ->and(Cache::has(BackupCheck::CACHE_KEY))->toBeFalse();

        touch("{$root}/site/".now()->subHours(1)->format('Y-m-d-H-i-s').'.zip');
        expect((new BackupCheck)->run()->summary)->toBe('Newest backup 1 h old');
    } finally {
        removeBackups($root);
    }
});

it('says no backup found on a reachable empty disk with spatie\'s default health checks', function () {
    $root = spatieBackups([
        Spatie\Backup\Tasks\Monitor\HealthChecks\MaximumAgeInDays::class => 1,
        Spatie\Backup\Tasks\Monitor\HealthChecks\MaximumStorageInMegabytes::class => 5000,
    ]);

    try {
        $result = (new BackupCheck)->run();
    } finally {
        removeBackups($root);
    }

    expect($result->status)->toBe(CheckResult::FAILED)
        ->and($result->summary)->toBe('No backup found');
});

it('says the backup disk may be unreachable, and does not keep that', function () {
    app()->register(Spatie\Backup\BackupServiceProvider::class);
    config(['backup.monitor_backups' => [['name' => 'site', 'disks' => ['not_configured'], 'health_checks' => []]]]);

    $result = (new BackupCheck)->run();

    expect($result->status)->toBe(CheckResult::FAILED)
        ->and($result->summary)->toBe('Backup disk not reachable')
        ->and(Cache::has(BackupCheck::CACHE_KEY))->toBeFalse();
});

it('lists the backups directly when the cache fails', function () {
    $this->freezeTime();
    $root = spatieBackups();
    touch("{$root}/site/".now()->subHours(2)->format('Y-m-d-H-i-s').'.zip');
    Cache::shouldReceive('get')->andThrow(new RuntimeException('redis down'));

    try {
        expect((new BackupCheck)->run()->summary)->toBe('Newest backup 2 h old');
    } finally {
        removeBackups($root);
    }
});

it('lets a listing error through instead of listing a second time', function () {
    $listings = 0;
    $check = new class($listings) extends BackupCheck
    {
        public function __construct(private int &$listings)
        {
            parent::__construct(installed: true);
        }

        protected function inspect(): ?array
        {
            $this->listings++;

            throw new RuntimeException('listing failed');
        }
    };
    config(['backup.monitor_backups' => [['name' => 'site', 'disks' => ['backups'], 'health_checks' => []]]]);

    expect(fn () => $check->run())->toThrow(RuntimeException::class, 'listing failed')
        ->and($listings)->toBe(1);
});

it('reports disk space against the 10% and 5% thresholds', function () {
    $gb = 1024 ** 3;

    $ok = DiskCheck::fromFreeAndTotal(50 * $gb, 200 * $gb);
    expect($ok->status)->toBe(CheckResult::OK)
        ->and($ok->summary)->toBe('25% free (50 GB of 200 GB)')
        ->and($ok->metrics)->toBe(['free_percent' => 25.0, 'free_bytes' => 50 * $gb, 'total_bytes' => 200 * $gb]);

    expect(DiskCheck::fromFreeAndTotal(10 * $gb, 100 * $gb)->status)->toBe(CheckResult::OK)
        ->and(DiskCheck::fromFreeAndTotal(9.9 * $gb, 100 * $gb)->status)->toBe(CheckResult::WARNING)
        ->and(DiskCheck::fromFreeAndTotal(5 * $gb, 100 * $gb)->status)->toBe(CheckResult::WARNING)
        ->and(DiskCheck::fromFreeAndTotal(4.9 * $gb, 100 * $gb)->status)->toBe(CheckResult::FAILED)
        ->and(DiskCheck::fromFreeAndTotal(4.9 * $gb, 100 * $gb)->summary)->toBe('4.9% free (4.9 GB of 100 GB)');

    expect((new DiskCheck)->run()->metrics)->toHaveKeys(['free_percent', 'free_bytes', 'total_bytes']);
});

it('fails debug mode on in production, and is ok otherwise', function (bool $debug, string $env, string $status, string $summary) {
    config(['app.debug' => $debug]);
    app()['env'] = $env;

    $result = (new DebugModeCheck)->run();

    expect($result->status)->toBe($status)
        ->and($result->summary)->toBe($summary);
})->with([
    'on in production' => [true, 'production', CheckResult::FAILED, 'Debug mode is on in production'],
    'off in production' => [false, 'production', CheckResult::OK, 'Debug mode is off'],
    'on in local' => [true, 'local', CheckResult::OK, 'Debug mode is on, but this is not production'],
]);
