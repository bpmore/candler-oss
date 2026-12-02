<?php

namespace App\GitHub;

use App\Inventory\Inventory;
use App\Jobs\ContinueCloudWork;
use App\Models\Asset;
use App\Models\CloudWorkItem;
use App\Models\GitHubConnection;
use App\Models\GitHubRepository;
use App\Models\GitHubWebhook;
use App\Models\Team;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use JsonMachine\Items;
use JsonMachine\JsonDecoder\PassThruDecoder;
use RuntimeException;
use Throwable;

/** Validate every removal before effects; each action/asset cursor and its queue insert share a transaction. */
final class CloudGitHubWebhook
{
    public function start(int $receipt): ?CloudWorkItem
    {
        CloudWorkItem::requireDatabaseQueue('inventory');

        return DB::transaction(function () use ($receipt): ?CloudWorkItem {
            $record = GitHubWebhook::lockForUpdate()->findOrFail($receipt);
            if ($record->status === 'processed') {
                return null;
            }
            $identity = hash('sha256', 'github-webhook:'.$receipt);
            if ($work = CloudWorkItem::where('identity', $identity)->first()) {
                return $work;
            }
            $work = CloudWorkItem::create(['identity' => $identity, 'kind' => 'github-webhook', 'phase' => 'validate',
                'payload' => ['receipt_id' => $receipt, 'payload_hash' => $record->payload_hash, 'connection_stop' => (int) DB::table('github_connections')->max('id'), 'asset_stop' => (int) DB::table('assets')->max('id')],
                'progress' => ['validation_cursor' => 0, 'connection_cursor' => 0, 'queue' => false]]);
            ContinueCloudWork::dispatch($work->id)->beforeCommit();

            return $work;
        });
    }

    private function fields(string $json): array
    {
        $values = [];
        foreach (Items::fromString($json, ['decoder' => new PassThruDecoder]) as $key => $raw) {
            $values[is_string($key) ? json_decode($key, true, 512, JSON_THROW_ON_ERROR) : $key] = $raw;
        }

        return $values;
    }

    private function value(?string $raw): mixed
    {
        if ($raw === null || in_array(substr(ltrim($raw), 0, 1), ['[', '{'], true)) {
            return null;
        }

        return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    }

    /** Only scalar metadata is decoded; large lists and nested commit file arrays remain streamed. */
    private function events(array $top, string $event): \Generator
    {
        if ($event === 'installation_repositories') {
            $raw = $top['repositories_removed'] ?? '[]';
            if (! str_starts_with(ltrim($raw), '[')) {
                throw new RuntimeException('Invalid removed repositories.');
            }
            $ordinal = 0;
            foreach (Items::fromString($raw, ['decoder' => new PassThruDecoder]) as $row) {
                $fields = $this->fields($row);
                $id = $this->value($fields['id'] ?? null);
                if (! is_int($id) || $id < 1) {
                    throw new RuntimeException('Invalid removed repository identity.');
                }
                yield ['ordinal' => ++$ordinal, 'repository_id' => $id];
            }

            return;
        }
        if ($event !== 'push') {
            return;
        }
        if ($this->value($top['forced'] ?? null)) {
            yield ['queue' => true];

            return;
        }
        $commits = $top['commits'] ?? 'null';
        if (! str_starts_with(ltrim($commits), '[')) {
            yield ['queue' => true];

            return;
        }
        $count = 0;
        foreach (Items::fromString($commits, ['decoder' => new PassThruDecoder]) as $commit) {
            if (++$count >= 2048) {
                yield ['queue' => true];

                return;
            }
            $fields = $this->fields($commit);
            foreach (['added', 'removed', 'modified'] as $key) {
                $list = $fields[$key] ?? 'null';
                if (! str_starts_with(ltrim($list), '[')) {
                    yield ['queue' => true];

                    return;
                }
                foreach (Items::fromString($list, ['decoder' => new PassThruDecoder]) as $file) {
                    $name = $this->value($file);
                    $changed = ! is_string($name) || in_array($name, ['composer.lock', 'package-lock.json'], true);
                    yield ['queue' => $changed];
                    if ($changed) {
                        return;
                    }
                }
            }
            yield ['queue' => false];
        }
        if ($count === 0 || (isset($top['size']) && $this->value($top['size']) > $count)) {
            yield ['queue' => true];
        }
    }

    public function step(CloudWorkItem $work, string $token): void
    {
        CloudWorkItem::requireDatabaseQueue('inventory');
        try {
            $receipt = GitHubWebhook::findOrFail($work->payload['receipt_id']);
            if ($receipt->payload_hash !== $work->payload['payload_hash']) {
                throw new RuntimeException('Webhook receipt changed.');
            }
            if ($receipt->status === 'processed') {
                $work->finish($token);

                return;
            }
            if ($work->phase === 'validate') {
                $this->validate($work, $token, $receipt);

                return;
            }
            if ($work->phase === 'connections') {
                $this->connection($work, $token, $receipt);

                return;
            }
            $this->action($work, $token, $receipt);
        } catch (Throwable $error) {
            $work->refresh();
            if ($work->claim_token === $token && $work->lease_until?->isFuture()) {
                $work->finish($token, 'failed', fn () => GitHubWebhook::whereKey($work->payload['receipt_id'])->update(['status' => 'failed', 'error' => 'GitHub webhook could not be processed. Daily scans remain the fallback.']));
            }
        }
    }

    private function validate(CloudWorkItem $work, string $token, GitHubWebhook $receipt): void
    {
        $top = $this->fields(Crypt::decryptString($receipt->getRawOriginal('payload')));
        $installation = $this->fields($top['installation'] ?? '{}');
        $id = $this->value($installation['id'] ?? null);
        if (! is_int($id)) {
            throw new RuntimeException('Invalid installation identity.');
        }
        $p = $work->progress;
        $staged = [];
        $position = 0;
        $processed = 0;
        $exhausted = true;
        foreach ($this->events($top, $receipt->event) as $event) {
            if ($position++ < $p['validation_cursor']) {
                continue;
            }
            if (isset($event['repository_id'])) {
                $staged[] = ['cloud_work_item_id' => $work->id] + $event;
            }
            $p['queue'] = $p['queue'] || ($event['queue'] ?? false);
            $p['validation_cursor']++;
            if (++$processed === 1000) {
                $exhausted = false;
                break;
            }
        }
        $p['installation_id'] = $id;
        $p['action'] = $this->value($top['action'] ?? null);
        $added = trim($top['repositories_added'] ?? '[]');
        $p['has_added'] = ! in_array($added, ['[]', '{}', 'null', 'false', '0', '""', '"0"'], true);
        if ($receipt->event === 'push') {
            $repository = $this->fields($top['repository'] ?? '{}');
            $p['repository_id'] = $this->value($repository['id'] ?? null);
            $branch = $this->value($repository['default_branch'] ?? null);
            if (! is_int($p['repository_id']) || ! is_string($branch)) {
                throw new RuntimeException('Invalid pushed repository identity.');
            }
            $p['default_push'] = $this->value($top['ref'] ?? null) === 'refs/heads/'.$branch;
        }
        $work->advance($token, $exhausted ? 'connections' : 'validate', $p, function () use ($staged): void {
            foreach (array_chunk($staged, 500) as $batch) {
                DB::table('cloud_github_webhook_removals')->insert($batch);
            }
        });
    }

    private function connection(CloudWorkItem $work, string $token, GitHubWebhook $receipt): void
    {
        $p = $work->progress;
        $connection = GitHubConnection::withoutGlobalScope('tenant')->where('installation_id', $p['installation_id'])->whereIn('team_id', Team::select('id'))
            ->where('id', '>', $p['connection_cursor'])->where('id', '<=', $work->payload['connection_stop'])->orderBy('id')->first();
        if (! $connection) {
            $work->finish($token, 'done', fn () => $receipt->update(['status' => 'processed', 'processed_at' => now(), 'error' => null]));

            return;
        }
        $p['added'] = $p['has_added'];
        $p['connection_id'] = $connection->id;
        $p['team_id'] = $connection->team_id;
        $p['removal_cursor'] = 0;
        $p['asset_cursor'] = 0;
        $work->advance($token, 'action', $p);
    }

    /** Scope ownership is committed with every side effect; older receipts cannot undo newer accepted work. */
    private function fence(string $scope, int $receipt): bool
    {
        DB::table('cloud_github_event_fences')->insertOrIgnore(['scope' => $scope, 'receipt_id' => $receipt]);
        $row = DB::table('cloud_github_event_fences')->where('scope', $scope)->lockForUpdate()->first();
        if ((int) $row->receipt_id > $receipt) {
            return false;
        }
        DB::table('cloud_github_event_fences')->where('scope', $scope)->update(['receipt_id' => $receipt]);

        return true;
    }

    private function nextConnection(CloudWorkItem $work, string $token): void
    {
        $p = $work->progress;
        $p['connection_cursor'] = $p['connection_id'];
        $work->advance($token, 'connections', $p);
    }

    private function action(CloudWorkItem $work, string $token, GitHubWebhook $receipt): void
    {
        app(TenantContext::class)->run($work->progress['team_id'], function () use ($work, $token, $receipt): void {
            $p = $work->progress;
            $connection = GitHubConnection::find($p['connection_id']);
            $newer = DB::table('cloud_github_event_fences')->where('scope', 'connection:'.$p['connection_id'])->value('receipt_id');
            if (! $connection || $connection->status === 'disconnected' || $connection->verified_at->isAfter($receipt->received_at) || (int) $newer > $receipt->id) {
                $this->nextConnection($work, $token);

                return;
            }
            if ($work->phase === 'action') {
                if ($receipt->event === 'installation_repositories') {
                    $removal = DB::table('cloud_github_webhook_removals')->where('cloud_work_item_id', $work->id)->where('id', '>', $p['removal_cursor'])->orderBy('id')->first();
                    if ($removal) {
                        $p['repository_id'] = (int) $removal->repository_id;
                        $p['removal_cursor'] = (int) $removal->id;
                        $p['effect'] = 'remove';
                    } elseif ($p['added']) {
                        $p['repository_id'] = null;
                        $p['effect'] = 'queue';
                        $p['added'] = false;
                    } else {
                        $this->nextConnection($work, $token);

                        return;
                    }
                } elseif ($receipt->event === 'installation' && in_array($p['action'], ['deleted', 'suspend', 'unsuspend'], true)) {
                    $p['repository_id'] = null;
                    $p['effect'] = $p['action'] === 'unsuspend' ? 'queue' : 'unavailable';
                } elseif ($receipt->event === 'push' && $connection->status === 'active' && $p['default_push'] && $p['queue']) {
                    $p['effect'] = 'queue';
                } else {
                    $this->nextConnection($work, $token);

                    return;
                }
                $p['asset_cursor'] = 0;
                $work->advance($token, 'assets', $p, function () use ($connection, $receipt, $p): void {
                    $fresh = GitHubConnection::lockForUpdate()->find($connection->id);
                    if (! $fresh || $fresh->status === 'disconnected' || $fresh->verified_at->isAfter($receipt->received_at) || ! $this->fence('connection:'.$connection->id, $receipt->id)) {
                        return;
                    }
                    if ($p['effect'] === 'remove') {
                        GitHubRepository::where('github_connection_id', $connection->id)->where('repository_id', $p['repository_id'])->update(['available' => false]);
                    } elseif ($receipt->event === 'installation') {
                        $connection->update(['status' => $p['effect'] === 'queue' ? 'active' : 'unavailable', 'last_error' => $p['effect'] === 'queue' ? null : 'GitHub installation deleted or suspended.']);
                    }
                });

                return;
            }
            $asset = Asset::where('github_connection_id', $connection->id)->when($p['repository_id'] !== null, fn ($q) => $q->where('github_repo_id', $p['repository_id']))
                ->where('id', '>', $p['asset_cursor'])->where('id', '<=', $work->payload['asset_stop'])->orderBy('id')->first(['id']);
            if (! $asset) {
                if ($receipt->event === 'installation_repositories') {
                    $work->advance($token, 'action', $p);
                } else {
                    $this->nextConnection($work, $token);
                }

                return;
            }
            $p['asset_cursor'] = $asset->id;
            $work->advance($token, 'assets', $p, function () use ($asset, $p, $receipt): void {
                app(Inventory::class)->locked($asset->id, function (Asset $current) use ($p, $receipt): void {
                    $connection = GitHubConnection::lockForUpdate()->find($current->github_connection_id);
                    if (! $connection || $connection->status === 'disconnected' || $connection->verified_at->isAfter($receipt->received_at) || ! $this->fence('connection:'.$connection->id, $receipt->id) || ! $this->fence('asset:'.$current->id, $receipt->id)) {
                        return;
                    }
                    if ($p['effect'] === 'queue') {
                        app(Inventory::class)->pending($current, true);

                        return;
                    }
                    $reason = $p['effect'] === 'remove' ? 'Repository removed from the GitHub App installation.' : 'GitHub installation deleted or suspended.';
                    $current->increment('inventory_revision');
                    DB::table('findings')->whereIn('component_id', $current->activeComponents()->select('id'))->where('affects_current_version', true)->update(['affects_current_version' => null, 'updated_at' => now()]);
                    $current->activeComponents()->update(['check_status' => 'error', 'check_error' => $reason, 'last_checked_at' => now()]);
                    $current->update(['last_scan_status' => 'error', 'last_scan_error' => $reason]);
                });
            });
        });
    }
}
