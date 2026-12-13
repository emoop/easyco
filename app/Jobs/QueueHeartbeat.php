<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * DEP-2: the heartbeat of the `queue` container. The scheduler dispatches it every two minutes (routes/console.php); the worker that runs it touches
 * `storage/framework/queue-heartbeat`, and the container's healthcheck (docker-compose.yml) passes while that file is younger than six minutes. So «healthy»
 * means a job was dispatched, stored, picked up and run end to end, not only that a process exists. It does nothing else and logs nothing, except as below.
 *
 * The same beat is also written to the DATABASE cache store, which the web container can read (the file lives in the queue container): the mail settings check
 * asks isAlive(). The file comes first: a cache that cannot be written never fails the job or the healthcheck; it is logged as a warning.
 *
 * ShouldBeUnique: while the queue is down the scheduler keeps ticking; without the lock a backlog of heartbeats would pile up and run in a burst.
 */
final class QueueHeartbeat implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 30;

    public int $uniqueFor = 600;

    private const CACHE_KEY = 'queue.heartbeat';

    /** Two-minute beats: six minutes without one means no worker is running them (the healthcheck's own limit). */
    public const STALE_AFTER_SECONDS = 360;

    public static function isAlive(): bool
    {
        try {
            $last = (int) Cache::store('database')->get(self::CACHE_KEY);
        } catch (Throwable) {
            return false;
        }

        return $last > 0 && now()->getTimestamp() - $last <= self::STALE_AFTER_SECONDS;
    }

    public static function path(): string
    {
        return storage_path('framework/queue-heartbeat');
    }

    public function handle(): void
    {
        touch(self::path());

        try {
            Cache::store('database')->put(self::CACHE_KEY, now()->getTimestamp(), 86400);
        } catch (Throwable $e) {
            Log::warning('queue.heartbeat_cache_failed', ['exception' => $e::class]);
        }
    }
}
