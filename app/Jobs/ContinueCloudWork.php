<?php

namespace App\Jobs;

use App\Alerts\CloudAlertProgress;
use App\Dependabot\CloudDependabotProgress;
use App\Dependabot\CloudDependabotSweep;
use App\Feeds\CloudFeedProgress;
use App\Feeds\CloudOsvProgress;
use App\Feeds\CloudWordfenceDelta;
use App\Feeds\SyncFeeds;
use App\GitHub\CloudGitHubConnection;
use App\GitHub\CloudGitHubWebhook;
use App\Inventory\CloudInventoryProgress;
use App\Models\CloudWorkItem;
use App\Models\FeedSync;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ContinueCloudWork implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout;

    public function __construct(public int $workId)
    {
        $this->timeout = (int) config('cloud-trial.durable_stage_seconds', 330);
        $this->onQueue('feeds');
    }

    public function handle(CloudFeedProgress $feeds, CloudOsvProgress $osv): void
    {
        CloudWorkItem::requireDatabaseQueue();
        $work = CloudWorkItem::find($this->workId);
        if (! $work) {
            return;
        }
        $token = $work->claim();
        if ($token === null) {
            $work->refresh();
            if (in_array($work->state, ['unknown', 'held', 'failed'], true) && $work->kind === 'github-connect') {
                app(CloudGitHubConnection::class)->purge($work);
            }
            if ($work->state === 'unknown' && $work->kind === 'alert-delivery') {
                app(CloudAlertProgress::class)->markUncertain($work);
            }
            if ($work->state === 'unknown' && $work->kind === 'dependabot') {
                app(CloudDependabotProgress::class)->markUncertain($work);
            }
            if ($work->state === 'unknown' && isset($work->payload['sync_id'])) {
                $osv->markMatchError($work, 'A saved provider intent needs review. No repeat request was made.');
                FeedSync::whereKey($work->payload['sync_id'])->where('status', 'running')->update([
                    'status' => 'failed', 'finished_at' => now(), 'error' => 'A saved provider intent needs review. No repeat request was made.',
                ]);
            }
            if ($work->lease_until?->isFuture()) {
                $this->release(max(1, (int) now()->diffInSeconds($work->lease_until) + 1));
            }

            return;
        }
        try {
            match ($work->kind) {
                'digest-fanout', 'digest-team', 'digest-channel', 'recover-fanout', 'recover-team', 'alert-event', 'alert-delivery' => app(CloudAlertProgress::class)->step($work, $token),
                'github-webhook' => app(CloudGitHubWebhook::class)->step($work, $token),
                'github-connect' => app(CloudGitHubConnection::class)->step($work, $token),
                'dependabot-sweep' => app(CloudDependabotSweep::class)->step($work, $token),
                'dependabot' => app(CloudDependabotProgress::class)->step($work, $token),
                'wordfence-delta' => app(CloudWordfenceDelta::class)->step($work, $token),
                'feed' => $feeds->step($work, $token),
                'osv-query', 'osv-match' => $osv->step($work, $token),
                'wordpress-fanout', 'kev-fanout', 'repository-fanout' => (new CloudInventoryProgress)->step($work, $token),
                default => $work->finish($token, 'held'),
            };
        } catch (Throwable $error) {
            $work->refresh();
            if ($work->claim_token !== $token || ! $work->lease_until?->isFuture()) {
                return;
            }
            $savedPublication = in_array($work->phase, ['cache', 'record-cache'], true);
            $state = $work->state === 'requested' ? 'unknown' : ($savedPublication ? 'held' : 'failed');
            $work->finish($token, $state, function () use ($work, $osv, $savedPublication, $error, $state): void {
                if ($state === 'unknown' && $work->kind === 'alert-delivery') {
                    app(CloudAlertProgress::class)->markUncertain($work);
                }
                if (! $savedPublication) {
                    $osv->markMatchError($work, (new SyncFeeds)->safeError($error));
                }
            });
            if (isset($work->payload['sync_id'])) {
                FeedSync::whereKey($work->payload['sync_id'])->where('status', 'running')
                    ->update(['status' => 'failed', 'finished_at' => now(),
                        'error' => (new SyncFeeds)->safeError($error)]);
            }
        }
    }

    public function failed(?Throwable $error): void
    {
        // A killed process leaves its persisted intent authoritative for review.
    }
}
