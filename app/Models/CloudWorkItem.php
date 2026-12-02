<?php

namespace App\Models;

use App\Jobs\ContinueCloudWork;
use Closure;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** Durable stage ownership; unanswered requests always require explicit review. */
class CloudWorkItem extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $hidden = ['payload', 'progress', 'claim_token'];

    protected $attributes = ['state' => 'pending', 'phase' => 'start', 'attempts' => 0];

    protected function casts(): array
    {
        return ['payload' => 'array', 'progress' => 'array', 'lease_until' => 'immutable_datetime'];
    }

    public function claim(): ?string
    {
        return DB::transaction(function (): ?string {
            $work = self::lockForUpdate()->findOrFail($this->id);
            if (in_array($work->state, ['done', 'unknown', 'failed', 'held', 'superseded'], true)
                || $work->lease_until?->isFuture()) {
                return null;
            }
            if ($work->state === 'requested') {
                $work->update(['state' => 'unknown', 'lease_until' => null]);

                return null;
            }
            if ($work->attempts >= 3) {
                $work->update(['state' => 'held', 'lease_until' => null]);

                return null;
            }
            $token = (string) Str::uuid();
            $work->update(['claim_token' => $token, 'lease_until' => now()->addSeconds($this->leaseSeconds()),
                'state' => 'claimed', 'attempts' => $work->attempts + 1]);
            $this->refresh();

            return $token;
        });
    }

    /** Fence the checkpoint and all database effects within one transaction. */
    public function owned(string $token, Closure $operation): mixed
    {
        $result = DB::transaction(function () use ($token, $operation): mixed {
            $work = self::lockForUpdate()->findOrFail($this->id);
            if ($work->claim_token !== $token || ! $work->lease_until?->isFuture()
                || ! in_array($work->state, ['claimed', 'requested'], true)) {
                throw new RuntimeException('Cloud stage ownership expired.');
            }

            return $operation($work);
        });
        $this->refresh();

        return $result;
    }

    public function requested(string $token): void
    {
        $this->owned($token, fn (self $work) => $work->update(['state' => 'requested']));
    }

    public static function requireDatabaseQueue(?string $destination = null): void
    {
        $destinations = config('cloud-trial.queues', []);
        if ($destination !== null && (! is_array($destinations) || ! in_array($destination, $destinations, true))) {
            throw new RuntimeException('Durable dispatch destination is outside the reviewed queues.');
        }
        $connection = config('queue.connections.'.config('queue.default'), []);
        $stage = (int) config('cloud-trial.durable_stage_seconds', 330);
        if ($stage < 60 || $stage > 540 || (int) ($connection['retry_after'] ?? 0) < $stage + 60
            || (! app()->runningUnitTests() && ($connection['driver'] ?? null) !== 'cloud-database')
            || ! in_array($connection['driver'] ?? null, ['database', 'cloud-database'], true)
            || ($connection['connection'] ?? config('database.default')) !== config('database.default')
            || ($connection['table'] ?? 'jobs') !== 'jobs') {
            throw new RuntimeException('Durable stages require the same database queue connection and jobs table.');
        }
    }

    public function advance(string $token, string $phase, array $progress, ?Closure $effects = null): void
    {
        self::requireDatabaseQueue();
        $this->owned($token, function (self $work) use ($phase, $progress, $effects): void {
            $effects?->__invoke($work);
            $turn = (int) ($work->progress['_turns'] ?? 0) + 1;
            $progress['_turns'] = $turn;
            $work->update(['phase' => $phase, 'progress' => $progress, 'state' => 'pending', 'attempts' => 0,
                'claim_token' => null, 'lease_until' => null]);
            $job = ContinueCloudWork::dispatch($work->id)->beforeCommit();
            if ($turn % max(1, (int) config('cloud-trial.durable_burst_stages', 5)) === 0) {
                $job->delay(now()->addSeconds(max(660, (int) config('cloud-trial.sleep_seconds', 600) + 60)));
            }
        });
    }

    public function finish(string $token, string $state = 'done', ?Closure $effects = null): void
    {
        $this->owned($token, function (self $work) use ($state, $effects): void {
            $effects?->__invoke($work);
            $work->update(['state' => $state, 'claim_token' => null, 'lease_until' => null]);
        });
    }

    private function leaseSeconds(): int
    {
        return max(120, (int) config('cloud-trial.durable_stage_seconds', 330) + 60);
    }
}
