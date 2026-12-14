<?php

namespace Outspacers\HubReporter\Checks;

use Illuminate\Queue\RedisQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Outspacers\HubReporter\Check;
use Outspacers\HubReporter\CheckResult;
use Outspacers\HubReporter\Support\Text;

/**
 * Failed jobs in the last 24 h and the oldest job waiting on the default queue connection. The
 * oldest waiting job is known for the database and redis drivers; other drivers report failed jobs
 * only. Skipped when the queue runs jobs in the request (sync and similar drivers).
 */
class QueueCheck implements Check
{
    private const IN_PROCESS = ['sync', 'null', 'deferred', 'background'];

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

        $parts = [match ($failed) {
            0 => 'No failed jobs in 24 h',
            1 => '1 failed job in 24 h',
            default => "{$failed} failed jobs in 24 h",
        }];
        $metrics = ['failed_jobs_24h' => $failed];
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
        $summary = implode(', ', $parts);

        if ($oldest !== null && $oldest > 60 * (int) config('outspacershub.queue.failed_oldest_minutes', 60)) {
            return CheckResult::failed($summary, $metrics);
        }
        if ($failed >= (int) config('outspacershub.queue.warning_failed_jobs', 1)
            || ($oldest !== null && $oldest > 60 * (int) config('outspacershub.queue.warning_oldest_minutes', 15))) {
            return CheckResult::warning($summary, $metrics);
        }

        return CheckResult::ok($summary, $metrics);
    }

    private function failedInLastDay(): int
    {
        $since = now()->subDay();
        $driver = config('queue.failed.driver');

        if ($driver === null || $driver === 'null') {
            return 0;
        }
        if (in_array($driver, ['database', 'database-uuids'], true)) {
            return DB::connection(config('queue.failed.database'))
                ->table(config('queue.failed.table', 'failed_jobs'))
                ->where('failed_at', '>=', $since)
                ->count();
        }

        // file, dynamodb and custom providers: count what they list.
        return collect(app('queue.failer')->all())
            ->filter(function ($job) use ($since) {
                $at = data_get($job, 'failed_at');

                return is_string($at) && ($time = strtotime($at)) !== false && $time >= $since->getTimestamp();
            })
            ->count();
    }

    /** @return array{0: int, 1: ?int} the number of waiting jobs and the oldest one's age in seconds */
    private function waitingInDatabase(string $connection): array
    {
        $now = now()->getTimestamp();
        $query = DB::connection(config("queue.connections.{$connection}.connection"))
            ->table(config("queue.connections.{$connection}.table", 'jobs'))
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

        // Jobs are pushed to the tail and popped from the head, so the head is the oldest.
        $key = (fn () => method_exists($this, 'getQueueRedisKey') ? $this->getQueueRedisKey(null) : $this->getQueue(null))->call($queue);
        $redis = $queue->getConnection();
        $count = (int) $redis->llen($key);
        if ($count === 0) {
            return [0, null];
        }

        $payload = json_decode((string) $redis->lindex($key, 0), true);
        $createdAt = is_array($payload) ? ($payload['createdAt'] ?? null) : null;

        return [$count, is_int($createdAt) ? max(0, now()->getTimestamp() - $createdAt) : null];
    }
}
