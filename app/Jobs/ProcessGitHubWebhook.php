<?php

namespace App\Jobs;

use App\GitHub\CloudGitHubWebhook;
use App\Inventory\FindingReconciler;
use App\Inventory\Inventory;
use App\Models\Asset;
use App\Models\CloudWorkItem;
use App\Models\GitHubConnection;
use App\Models\GitHubRepository;
use App\Models\GitHubWebhook;
use App\Models\Team;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class ProcessGitHubWebhook implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 240;

    public bool $cloudDurable = false;

    public int $uniqueFor = 600;

    public function __construct(public int $receiptId)
    {
        if (config('cloud-trial.durable_work')) {
            $this->cloudDurable = true;
            $this->timeout = 25;
        }
        $this->onQueue('inventory');
    }

    public function uniqueId(): string
    {
        return 'github:'.$this->receiptId;
    }

    public function handle(TenantContext $context): void
    {
        if (($this->cloudDurable ?? false) || config('cloud-trial.durable_work')
            || (Schema::hasTable('cloud_work_items') && CloudWorkItem::where('identity', hash('sha256', 'github-webhook:'.$this->receiptId))->exists())) {
            app(CloudGitHubWebhook::class)->start($this->receiptId);

            return;
        }
        Cache::lock('candler:github-webhook:'.$this->receiptId, 300)->block(5, function () use ($context) {
            $receipt = GitHubWebhook::findOrFail($this->receiptId);
            if ($receipt->status === 'processed') {
                return;
            }
            try {
                $payload = $receipt->payload;
                $installation = $payload['installation']['id'];
                $connections = GitHubConnection::withoutGlobalScope('tenant')->where('installation_id', $installation)->whereIn('team_id', Team::select('id'))->get();
                foreach ($connections as $connection) {
                    $context->run((int) $connection->team_id, function () use ($connection, $receipt, $payload) {
                        if ($connection->status === 'disconnected') {
                            return;
                        }
                        if ($receipt->event === 'installation') {
                            $action = $payload['action'] ?? null;
                            if (in_array($action, ['deleted', 'suspend'], true)) {
                                $connection->update(['status' => 'unavailable', 'last_error' => 'GitHub installation deleted or suspended.']);
                                $this->unavailable($connection->id, null, 'GitHub installation deleted or suspended.');
                            } elseif ($action === 'unsuspend') {
                                $connection->update(['status' => 'active', 'last_error' => null]);
                                $this->queueAssets($connection->id);
                            }
                        } elseif ($receipt->event === 'installation_repositories') {
                            foreach ($payload['repositories_removed'] ?? [] as $repository) {
                                if (! is_int($repository['id'] ?? null)) {
                                    throw new RuntimeException('Invalid removed repository identity.');
                                }
                                GitHubRepository::where('github_connection_id', $connection->id)->where('repository_id', $repository['id'])->update(['available' => false]);
                                $this->unavailable($connection->id, $repository['id'], 'Repository removed from the GitHub App installation.');
                            }
                            // New choices need a fresh user authorization. Never expose additional repositories using only an app token.
                            if ($payload['repositories_added'] ?? []) {
                                $this->queueAssets($connection->id);
                            }
                        } elseif ($receipt->event === 'push' && $connection->status === 'active') {
                            $repository = $payload['repository'] ?? [];
                            if (! is_int($repository['id'] ?? null) || ! is_string($repository['default_branch'] ?? null)) {
                                throw new RuntimeException('Invalid pushed repository identity.');
                            }
                            if (($payload['ref'] ?? null) !== 'refs/heads/'.$repository['default_branch']) {
                                return;
                            }
                            if (! $this->lockfilesChanged($payload)) {
                                return;
                            }
                            $this->queueAssets($connection->id, $repository['id']);
                        }
                    });
                }
                $receipt->update(['status' => 'processed', 'processed_at' => now(), 'error' => null]);
            } catch (RuntimeException $error) {
                $receipt->update(['status' => 'failed', 'error' => 'GitHub webhook could not be processed. Daily scans remain the fallback.']);
            }
        });
    }

    private function lockfilesChanged(array $payload): bool
    {
        $commits = $payload['commits'] ?? null;
        if (! is_array($commits) || $commits === [] || count($commits) >= 2048 || ($payload['forced'] ?? false)
            || (isset($payload['size']) && $payload['size'] > count($commits))) {
            return true;
        }
        foreach ($commits as $commit) {
            foreach (['added', 'removed', 'modified'] as $field) {
                if (! is_array($commit[$field] ?? null)) {
                    return true;
                }
                if (array_intersect(['composer.lock', 'package-lock.json'], $commit[$field])) {
                    return true;
                }
            }
        }

        return false;
    }

    private function queueAssets(int $connection, ?int $repository = null): void
    {
        foreach (Asset::where('github_connection_id', $connection)->when($repository, fn ($q) => $q->where('github_repo_id', $repository))->get() as $asset) {
            app(Inventory::class)->locked($asset->id, fn ($current) => app(Inventory::class)->pending($current));
        }
    }

    private function unavailable(int $connection, ?int $repository, string $reason): void
    {
        foreach (Asset::where('github_connection_id', $connection)->when($repository, fn ($q) => $q->where('github_repo_id', $repository))->get() as $asset) {
            app(Inventory::class)->locked($asset->id, function ($current) use ($reason) {
                $current->increment('inventory_revision');
                foreach ($current->activeComponents()->get() as $component) {
                    app(FindingReconciler::class)->error($component, $reason);
                }
                $current->update(['last_scan_status' => 'error', 'last_scan_error' => $reason]);
            });
        }
    }
}
