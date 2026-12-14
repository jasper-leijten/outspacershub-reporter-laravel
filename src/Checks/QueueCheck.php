<?php

namespace Outspacers\HubReporter\Checks;

use Illuminate\Queue\RedisQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Outspacers\HubReporter\Check;
use Outspacers\HubReporter\CheckResult;
use Outspacers\HubReporter\Support\Text;

/**
 * Failed jobs in the last 24 h (database failers) and the oldest job waiting on the default queue of
 * the default connection (database and redis drivers). Whatever can't be measured is left out; the
 * check is skipped when nothing can, or when the queue runs jobs in the request (sync and similar).
 */
class QueueCheck implements Check
{
    private const IN_PROCESS = ['sync', 'null', 'deferred', 'background'];

    public const FAILED_JOBS_CAP = 1000;

    public function run(): ?CheckResult
    {
        $connection = config('queue.default');
        $driver = is_string($connection) ? config("queue.connections.{$connection}.driver") : null;
        if (! is_string($driver) || in_array($driver, self::IN_PROCESS, true)) {
            return null;
        }

        $failed = $this->failedInLastDay();
        $waiting = match ($driver) {
            'database' => $this->waitingInDatabase($connection),
            'redis' => $this->waitingInRedis($connection),
            default => null,
        };
        if ($failed === null && $waiting === null) {
            return null;
        }

        $parts = [];
        $metrics = [];
        if ($failed !== null) {
            [$count, $capped] = $failed;
            $parts[] = match (true) {
                $capped => "{$count}+ failed jobs in 24 h",
                $count === 0 => 'no failed jobs in 24 h',
                $count === 1 => '1 failed job in 24 h',
                default => "{$count} failed jobs in 24 h",
            };
            $metrics['failed_jobs_24h'] = $count;
        }
        $oldest = null;
        if ($waiting !== null) {
            [$count, $oldest] = $waiting;
            $metrics['waiting_jobs'] = $count;
            if ($oldest === null) {
                $parts[] = $count === 0 ? 'no jobs waiting' : "{$count} waiting";
            } else {
                $metrics['oldest_waiting_seconds'] = $oldest;
                $parts[] = 'oldest waiting job '.Text::age($oldest);
            }
        }
        $summary = ucfirst(implode(', ', $parts));

        if ($oldest !== null && $oldest > 60 * (int) config('outspacershub.queue.failed_oldest_minutes', 60)) {
            return CheckResult::failed($summary, $metrics);
        }
        if (($failed !== null && $failed[0] >= (int) config('outspacershub.queue.warning_failed_jobs', 1))
            || ($oldest !== null && $oldest > 60 * (int) config('outspacershub.queue.warning_oldest_minutes', 15))) {
            return CheckResult::warning($summary, $metrics);
        }

        return CheckResult::ok($summary, $metrics);
    }

    /**
     * Failed jobs in the last 24 h, for the database failers only: other providers (file, dynamodb)
     * can only list every failed job with its payload, so they are left unmeasured. Only the newest
     * FAILED_JOBS_CAP rows are read, by primary key, because failed_at has no index.
     *
     * @return array{0: int, 1: bool}|null the count and whether it hit the cap; null when unknown
     */
    private function failedInLastDay(): ?array
    {
        $driver = config('queue.failed.driver');
        if ($driver === null || $driver === 'null') {
            return [0, false];
        }
        if (! in_array($driver, ['database', 'database-uuids'], true)) {
            return null;
        }

        $since = now()->subDay()->getTimestamp();
        $recent = DB::connection(config('queue.failed.database'))
            ->table(config('queue.failed.table', 'failed_jobs'))
            ->orderByDesc('id')
            ->limit(self::FAILED_JOBS_CAP)
            ->pluck('failed_at');
        $count = $recent->filter(fn ($at) => ($time = strtotime((string) $at)) !== false && $time >= $since)->count();

        return [$count, $count >= self::FAILED_JOBS_CAP];
    }

    /** @return array{0: int, 1: ?int} the number of waiting jobs and the oldest one's age in seconds */
    private function waitingInDatabase(string $connection): array
    {
        $now = now()->getTimestamp();
        // On the connection's default queue, so the queries can use the index on `queue`.
        $query = DB::connection(config("queue.connections.{$connection}.connection"))
            ->table(config("queue.connections.{$connection}.table", 'jobs'))
            ->where('queue', config("queue.connections.{$connection}.queue", 'default'))
            ->whereNull('reserved_at')
            ->where('available_at', '<=', $now);

        $count = (clone $query)->count();
        $oldest = $count > 0 ? (clone $query)->min('available_at') : null;

        return [$count, $oldest === null ? null : max(0, $now - (int) $oldest)];
    }

    /** @return array{0: int, 1: ?int}|null on the connection's default queue; null when it is not a redis queue */
    private function waitingInRedis(string $connection): ?array
    {
        $queue = Queue::connection($connection);
        if (! $queue instanceof RedisQueue) {
            return null;
        }

        // Laravel's public methods where it has them; otherwise the same reads through its protected
        // key helper. Jobs are pushed to the tail and popped from the head, so the head is the oldest.
        if (method_exists($queue, 'pendingSize') && method_exists($queue, 'creationTimeOfOldestPendingJob')) {
            $count = (int) $queue->pendingSize();
            if ($count === 0) {
                return [0, null];
            }
            $createdAt = $queue->creationTimeOfOldestPendingJob();
        } else {
            $key = (fn () => method_exists($this, 'getQueueRedisKey') ? $this->getQueueRedisKey(null) : $this->getQueue(null))->call($queue);
            $redis = $queue->getConnection();
            $count = (int) $redis->llen($key);
            if ($count === 0) {
                return [0, null];
            }
            $payload = json_decode((string) $redis->lindex($key, 0), true);
            $createdAt = is_array($payload) ? ($payload['createdAt'] ?? null) : null;
        }

        return [$count, is_int($createdAt) ? max(0, now()->getTimestamp() - $createdAt) : null];
    }
}
