<?php

namespace App\Services;

use App\Jobs\QueueProbeJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;

class QueueHealthService
{
    public function probe(int $timeoutMs = 2500): bool
    {
        // Sync queue runs jobs inline — no worker needed, always online.
        $driver = Config::get('queue.default');
        if ($driver === 'sync') {
            return true;
        }

        // Database queue: assume online so the UI allows starting migrations.
        // The user must run `php artisan queue:work` for jobs to actually process.
        if ($driver === 'database') {
            return true;
        }

        $probeKey = 'queue_probe:'.bin2hex(random_bytes(16));

        Cache::forget($probeKey);

        // Probe on the same queue used for migrations to avoid false negatives when workers
        // are listening to a subset of queues.
        QueueProbeJob::dispatch($probeKey)->onQueue('default');

        $deadline = microtime(true) + ($timeoutMs / 1000);
        while (microtime(true) < $deadline) {
            if (Cache::has($probeKey)) {
                Cache::forget($probeKey);
                return true;
            }

            usleep(200000);
        }

        return false;
    }

    public function isWorkerOnlineCached(int $cacheSeconds = 10): bool
    {
        $driver = Config::get('queue.default');
        if (in_array($driver, ['sync', 'database'], true)) {
            return true;
        }

        $cacheKey = 'queue_health:worker_online';

        $cached = Cache::get($cacheKey);
        if ($cached !== null) {
            return (bool) $cached;
        }

        $online = $this->probe(4000);

        Cache::put($cacheKey, $online ? 1 : 0, now()->addSeconds($cacheSeconds));

        return $online;
    }
}
