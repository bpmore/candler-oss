<?php

namespace App\Jobs;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use RuntimeException;
use Throwable;

/** Disposable metadata only. A lost claim is never automatically repeated. */
class ProbeCloudQueue implements ShouldQueue
{
    use Queueable;

    private const APP = 'candler';

    private const QUEUE = 'candler-cloud';

    private const TTL = 86400;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public int $timeout;

    public function __construct(public string $runId, private string $nonce, public int $sleepSeconds = 1, public bool $alarm = false)
    {
        $this->timeout = $alarm ? 1 : 10;
        $this->onQueue(self::QUEUE);
    }

    /** @return array{permit:string,claim:string,started:string,completed:string,failed:string} */
    public static function keys(string $runId): array
    {
        if (! preg_match('/\A'.preg_quote(self::APP, '/').'-probe-[a-z0-9-]{8,64}\z/D', $runId)) {
            throw new RuntimeException('Invalid Cloud queue probe run.');
        }
        $names = ['permit', 'claim', 'started', 'completed', 'failed'];

        return array_combine($names, array_map(fn ($name) => 'cloud-queue-probe:'.self::APP.':'.$runId.':'.$name, $names));
    }

    /** @return array{0:Repository,1:array,2:array} */
    private function validated(): array
    {
        if (config('cloud-queue-probe.enabled') !== true || config('cloud-queue-probe.app') !== self::APP) {
            throw new RuntimeException('Cloud queue probe is disabled or outside this app.');
        }
        $keys = self::keys($this->runId);
        if (! preg_match('/\A[a-f0-9]{64}\z/D', $this->nonce) || $this->sleepSeconds < 1 || $this->sleepSeconds > 3
            || ($this->alarm && $this->sleepSeconds !== 3) || $this->timeout !== ($this->alarm ? 1 : 10)
            || $this->tries !== 1 || ! $this->failOnTimeout || $this->queue !== self::QUEUE) {
            throw new RuntimeException('Invalid Cloud queue probe options.');
        }
        $store = config('cloud-queue-probe.store');
        if (! is_string($store) || ! in_array(config('cache.stores.'.$store.'.driver'), ['database', 'redis'], true)) {
            throw new RuntimeException('Cloud queue probe requires persistent atomic cache.');
        }
        $cache = Cache::store($store);
        $meta = ['app' => self::APP, 'run' => $this->runId, 'nonce_sha256' => hash('sha256', $this->nonce),
            'sleep_seconds' => $this->sleepSeconds, 'timeout' => $this->timeout, 'alarm' => $this->alarm];
        $permit = $cache->get($keys['permit']);
        if (! is_array($permit) || count($permit) !== 5 || ! is_string($permit['nonce_sha256'] ?? null)
            || ! hash_equals($meta['nonce_sha256'], $permit['nonce_sha256'])
            || ($permit['sleep_seconds'] ?? null) !== $this->sleepSeconds || ($permit['timeout'] ?? null) !== $this->timeout
            || ($permit['alarm'] ?? null) !== $this->alarm || ! is_int($permit['expires_at'] ?? null)
            || $permit['expires_at'] <= now()->timestamp || $permit['expires_at'] > now()->timestamp + 3600) {
            throw new RuntimeException('Cloud queue probe permission is missing or invalid.');
        }

        return [$cache, $keys, $meta];
    }

    public function handle(): void
    {
        [$cache, $keys, $meta] = $this->validated();
        if (! $cache->add($keys['claim'], $meta, self::TTL)) {
            return;
        }
        if (! $cache->put($keys['started'], $meta + ['at' => now()->timestamp], self::TTL)) {
            throw new RuntimeException('Cloud queue probe could not save its start.');
        }
        Sleep::for($this->sleepSeconds)->seconds();
        if (! $cache->put($keys['completed'], $meta + ['at' => now()->timestamp], self::TTL)) {
            throw new RuntimeException('Cloud queue probe could not save its completion.');
        }
    }

    public function failed(?Throwable $exception): void
    {
        try {
            [$cache, $keys, $meta] = $this->validated();
        } catch (RuntimeException) {
            return;
        }
        if ($cache->get($keys['claim']) !== $meta || $cache->has($keys['completed'])) {
            return;
        }
        $cache->add($keys['failed'], $meta + ['at' => now()->timestamp,
            'reason' => $exception instanceof TimeoutExceededException ? 'timeout' : 'failed'], self::TTL);
    }
}
