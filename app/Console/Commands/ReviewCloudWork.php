<?php

namespace App\Console\Commands;

use App\Jobs\ContinueCloudWork;
use App\Models\CloudWorkItem;
use App\Models\FeedSync;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('app:review-cloud-work {--resume= : Resume one safe saved stage} {--abandon= : Abandon an inactive unresolved request after manual review}')]
#[Description('Review durable stage metadata without exposing saved private inputs or responses')]
class ReviewCloudWork extends Command
{
    public function handle(): int
    {
        $resume = $this->option('resume');
        $abandon = $this->option('abandon');
        if ($resume === null && $abandon === null) {
            $rows = CloudWorkItem::whereNotIn('state', ['done', 'superseded'])->orderBy('id')->limit(100)
                ->get(['id', 'kind', 'state', 'phase', 'attempts', 'lease_until']);
            $this->table(['ID', 'Kind', 'State', 'Phase', 'Attempts', 'Lease until'], $rows->map(fn ($work) => [
                $work->id, $work->kind, $work->state, $work->phase, $work->attempts, $work->lease_until?->toIso8601String(),
            ]));

            return self::SUCCESS;
        }
        $id = $resume ?? $abandon;
        if (($resume !== null && $abandon !== null) || ! ctype_digit((string) $id) || (int) $id < 1) {
            $this->error('Choose one positive work ID and one review action.');

            return self::FAILURE;
        }
        if ($resume !== null) {
            CloudWorkItem::requireDatabaseQueue();
        }
        $accepted = DB::transaction(function () use ($id, $resume): bool {
            $work = CloudWorkItem::lockForUpdate()->find((int) $id);
            if (! $work || $work->lease_until?->isFuture() || in_array($work->state, ['done', 'superseded'], true)) {
                return false;
            }
            if ($resume !== null && ! in_array($work->state, ['pending', 'claimed', 'held', 'failed'], true)) {
                return false;
            }
            if ($work->kind === 'feed') {
                $head = DB::table('cloud_feed_heads')->where('source', $work->payload['source'])->lockForUpdate()->first();
                if (! $head || (int) $head->cloud_work_item_id !== $work->id
                    || ($resume === null && (int) $head->published_work_item_id === $work->id)) {
                    return false;
                }
            }
            $work->update(['state' => $resume !== null ? 'pending' : 'failed', 'attempts' => 0,
                'claim_token' => null, 'lease_until' => null]);
            if ($resume !== null) {
                if (isset($work->payload['sync_id'])) {
                    FeedSync::whereKey($work->payload['sync_id'])->where('status', 'failed')
                        ->update(['status' => 'running', 'finished_at' => null, 'error' => null]);
                }
                ContinueCloudWork::dispatch($work->id)->beforeCommit();
            }

            return true;
        });
        if (! $accepted) {
            $this->error('Work is active, superseded, already complete, or requires a different review. Nothing changed.');

            return self::FAILURE;
        }
        $this->info($resume !== null ? 'Queued the safe saved stage.' : 'Abandoned the inactive work. Published data was retained.');

        return self::SUCCESS;
    }
}
