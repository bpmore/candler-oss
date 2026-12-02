<?php

namespace App\Dependabot;

use App\Jobs\ImportDependabotPreview;
use App\Models\Asset;
use App\Models\CloudWorkItem;
use App\Models\DependabotRepository;
use App\Models\GitHubConnection;
use App\Models\GitHubRepository;
use Illuminate\Support\Facades\DB;

/** Shared locking and eligibility for explicit and opted-in scheduled refreshes. */
final class PreviewRefresh
{
    public function request(DependabotRepository $preview, bool $automatic = false, bool $durable = false): bool
    {
        if (! config('candler.dependabot.enabled')) {
            return false;
        }

        return DB::transaction(function () use ($preview, $automatic, $durable) {
            $asset = Asset::whereKey($preview->asset_id)->where('type', 'github_repo')->lockForUpdate()->first();
            if (! $asset) {
                return false;
            }
            $current = DependabotRepository::whereKey($preview->id)->where('asset_id', $asset->id)->lockForUpdate()->first();
            if (! $current || ! $current->enabled) {
                return false;
            }
            if ($automatic && (! $current->automatic_refresh || $current->status !== 'success' || ! $current->last_success_at
                || ! $current->last_attempt_at || $current->last_attempt_at->isAfter(now()->utc()->subHours(6)))) {
                return false;
            }
            if ($current->enabled && in_array($current->status, ['queued', 'importing'], true) && $current->updated_at->isAfter(now()->subMinutes(15))) {
                return false;
            }
            if (! GitHubConnection::whereKey($asset->github_connection_id)->where('status', 'active')->exists()
                || ! GitHubRepository::where('github_connection_id', $asset->github_connection_id)->where('repository_id', $asset->github_repo_id)->where('available', true)->exists()) {
                return false;
            }
            $current->update(['revision' => $current->revision + 1, 'status' => 'queued', 'last_error' => null]);
            $job = ImportDependabotPreview::dispatch((int) $current->team_id, (int) $current->id, $current->revision, $automatic ? 'automatic' : 'manual', $durable);
            if ($durable || config('cloud-trial.durable_work')) {
                CloudWorkItem::requireDatabaseQueue();
                $job->beforeCommit();
            } else {
                $job->afterCommit();
            }

            return true;
        });
    }
}
