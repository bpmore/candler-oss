<?php

namespace App\Dependabot;

use App\Jobs\ContinueCloudWork;
use App\Models\Asset;
use App\Models\CloudWorkItem;
use App\Models\DependabotImport;
use App\Models\DependabotReport;
use App\Models\DependabotRepository;
use App\Models\GitHubConnection;
use App\Models\GitHubRepository;
use App\Models\Team;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/** Complete snapshots only. Pauses do not consume the 480-second active-fetch budget. */
class CloudDependabotProgress
{
    private Closure $clock;

    public function __construct(?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): float => hrtime(true) / 1_000_000_000;
    }

    public function start(int $teamId, int $repositoryId, int $revision, string $origin): ?CloudWorkItem
    {
        if (! config('candler.dependabot.enabled') || ! Team::find($teamId)) {
            return null;
        }
        CloudWorkItem::requireDatabaseQueue();

        return app(TenantContext::class)->run($teamId, function () use ($teamId, $repositoryId, $revision, $origin): ?CloudWorkItem {
            return DB::transaction(function () use ($teamId, $repositoryId, $revision, $origin): ?CloudWorkItem {
                $repo = DependabotRepository::lockForUpdate()->find($repositoryId);
                if (! $repo || ! $repo->enabled || $repo->revision !== $revision) {
                    return null;
                }
                $identity = hash('sha256', 'dependabot:'.$teamId.':'.$repositoryId.':'.$revision);
                if ($existing = CloudWorkItem::where('identity', $identity)->first()) {
                    return $existing;
                }
                $access = $this->access($repo);
                $run = DependabotImport::create(['dependabot_repository_id' => $repositoryId, 'started_at' => now(),
                    'origin' => in_array($origin, ['manual', 'automatic'], true) ? $origin : 'legacy', 'requested_revision' => $revision]);
                $repo->update(['status' => 'importing', 'last_attempt_at' => now(), 'last_error' => null]);
                $work = CloudWorkItem::create(['identity' => $identity, 'kind' => 'dependabot', 'phase' => 'fetch',
                    'payload' => ['team_id' => $teamId, 'repository_id' => $repositoryId, 'revision' => $revision, 'import_id' => $run->id, 'access' => $access],
                    'progress' => ['query' => [], 'seen' => [], 'pages' => 0, 'bytes' => 0, 'records' => 0, 'active_seconds' => 0]]);
                ContinueCloudWork::dispatch($work->id)->beforeCommit();

                return $work;
            });
        });
    }

    public function step(CloudWorkItem $work, string $token): void
    {
        app(TenantContext::class)->run($work->payload['team_id'], function () use ($work, $token): void {
            try {
                if (! $this->current($work)) {
                    $work->finish($token, 'superseded', function () use ($work): void {
                        DependabotImport::whereKey($work->payload['import_id'])->where('status', 'running')->update(['status' => 'cancelled', 'finished_at' => now()]);
                        DependabotRepository::whereKey($work->payload['repository_id'])->where('revision', $work->payload['revision'])->where('enabled', true)
                            ->update(['status' => 'error', 'last_error' => 'Repository access or selection changed. Prior reports were kept. Check access before retrying.']);
                    });

                    return;
                }
                match ($work->phase) {
                    'fetch' => $this->fetch($work, $token),
                    'validate-page' => $this->validatePage($work, $token),
                    'publish' => $this->publish($work, $token),
                    default => throw new RuntimeException('Unknown Dependabot checkpoint.'),
                };
            } catch (Throwable) {
                $work->refresh();
                if ($work->claim_token !== $token || ! $work->lease_until?->isFuture()) {
                    return;
                }
                $state = $work->state === 'requested' ? 'unknown' : 'failed';
                $work->finish($token, $state, fn () => $this->markError($work, $state));
            }
        });
    }

    public function markUncertain(CloudWorkItem $work): void
    {
        app(TenantContext::class)->run($work->payload['team_id'], function () use ($work): void {
            DB::transaction(function () use ($work): void {
                $current = CloudWorkItem::lockForUpdate()->find($work->id);
                if ($current?->state === 'unknown') {
                    $this->markError($current, 'unknown');
                }
            });
        });
    }

    private function fetch(CloudWorkItem $work, string $token): void
    {
        $progress = $work->progress;
        if ($progress['pages'] >= 100 || $progress['active_seconds'] >= 480) {
            throw new RuntimeException('Dependabot fetch budget exhausted.');
        }
        $hash = hash('sha256', json_encode($progress['query'], JSON_THROW_ON_ERROR));
        if (in_array($hash, $progress['seen'], true)) {
            throw new RuntimeException('Repeated Dependabot cursor.');
        }
        $work->requested($token);
        $started = ($this->clock)();
        $client = app(DependabotClient::class);
        $access = $work->payload['access'];
        $credential = $client->token($access['installation_id'], $access['provider_repository_id']);
        try {
            $page = $client->page($access['full_name'], $credential, $progress['query']);
        } finally {
            unset($credential);
        }
        $elapsed = ($this->clock)() - $started;
        if ($elapsed < 0 || ! is_finite($elapsed)) {
            throw new RuntimeException('Invalid Dependabot fetch clock.');
        }
        $progress['active_seconds'] += $elapsed;
        $progress['pages']++;
        $progress['bytes'] += $page['bytes'];
        $progress['seen'][] = $hash;
        $progress['page_body'] = $page['body'];
        $progress['next_query'] = $page['next'];
        // Save a received page before parsing. A lost response checkpoint stays unknown.
        $work->advance($token, 'validate-page', $progress);
    }

    private function validatePage(CloudWorkItem $work, string $token): void
    {
        $progress = $work->progress;
        if ($progress['active_seconds'] > 480 || $progress['bytes'] > 16 * 1024 * 1024
            || $progress['pages'] > 100 || strlen($progress['page_body']) > 2 * 1024 * 1024) {
            throw new RuntimeException('Dependabot snapshot exceeds preview limits.');
        }
        $rows = json_decode($progress['page_body'], true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($rows) || ! array_is_list($rows) || $progress['records'] + count($rows) > 10000) {
            throw new RuntimeException('Invalid Dependabot snapshot page.');
        }
        $records = [];
        $normalizer = app(ReportNormalizer::class);
        foreach ($rows as $i => $row) {
            $normalized = $normalizer->normalize($row, $work->payload['access']['full_name']);
            $records[] = ['cloud_work_item_id' => $work->id, 'position' => $progress['records'] + $i,
                'record_key' => (string) $normalized['alert_number'], 'record' => json_encode($normalized, JSON_THROW_ON_ERROR)];
        }
        $progress['records'] += count($records);
        $next = $progress['next_query'];
        unset($progress['page_body'], $progress['next_query']);
        $progress['query'] = $next;
        $work->advance($token, $next === null ? 'publish' : 'fetch', $progress, function () use ($records): void {
            if ($records !== []) {
                DB::table('cloud_feed_records')->insert($records);
            }
        });
    }

    private function publish(CloudWorkItem $work, string $token): void
    {
        $work->finish($token, 'done', function () use ($work): void {
            $repo = DependabotRepository::lockForUpdate()->find($work->payload['repository_id']);
            if (! $repo || ! $this->current($work)) {
                throw new RuntimeException('Dependabot access changed before publication.');
            }
            $records = DB::table('cloud_feed_records')->where('cloud_work_item_id', $work->id);
            if ($records->count() !== $work->progress['records']) {
                throw new RuntimeException('Incomplete Dependabot staging.');
            }
            $records->orderBy('id')->chunkById(100, function ($rows) use ($repo): void {
                foreach ($rows as $record) {
                    $data = json_decode($record->record, true, 512, JSON_THROW_ON_ERROR);
                    $existing = DependabotReport::where('dependabot_repository_id', $repo->id)->where('alert_number', $data['alert_number'])->first();
                    $updated = CarbonImmutable::parse($data['source_updated_at']);
                    if ($existing && ($existing->source_updated_at->gt($updated)
                        || ($existing->source_updated_at->eq($updated) && $existing->content_hash !== $data['content_hash']))) {
                        throw new RuntimeException('Stale or conflicting source report.');
                    }
                }
            });
            DependabotReport::where('dependabot_repository_id', $repo->id)->update(['seen_in_latest' => false]);
            $records->orderBy('id')->chunkById(100, function ($rows) use ($repo): void {
                foreach ($rows as $record) {
                    $data = json_decode($record->record, true, 512, JSON_THROW_ON_ERROR);
                    DependabotReport::updateOrCreate(['dependabot_repository_id' => $repo->id, 'alert_number' => $data['alert_number']], $data);
                }
            });
            DependabotImport::whereKey($work->payload['import_id'])->update(['status' => 'success', 'records' => $work->progress['records'], 'finished_at' => now()]);
            $repo->update(['status' => 'success', 'last_success_at' => now(), 'last_error' => null]);
        });
    }

    private function current(CloudWorkItem $work): bool
    {
        if (! config('candler.dependabot.enabled') || ! Team::find($work->payload['team_id'])) {
            return false;
        }
        $repo = DependabotRepository::find($work->payload['repository_id']);

        return $repo && $repo->enabled && $repo->revision === $work->payload['revision'] && $this->access($repo) === $work->payload['access'];
    }

    private function access(DependabotRepository $repo): array
    {
        $asset = Asset::where('type', 'github_repo')->findOrFail($repo->asset_id);
        $connection = GitHubConnection::where('status', 'active')->findOrFail($asset->github_connection_id);
        $mapping = GitHubRepository::where('github_connection_id', $connection->id)->where('repository_id', $asset->github_repo_id)
            ->where('available', true)->firstOrFail();

        return ['asset_id' => (int) $asset->id, 'connection_id' => (int) $connection->id, 'installation_id' => (int) $connection->installation_id,
            'provider_repository_id' => (int) $mapping->repository_id, 'full_name' => $mapping->full_name];
    }

    private function markError(CloudWorkItem $work, string $state): void
    {
        DependabotImport::whereKey($work->payload['import_id'])->where('status', 'running')->update(['status' => 'failed', 'finished_at' => now()]);
        DependabotRepository::whereKey($work->payload['repository_id'])->where('revision', $work->payload['revision'])->where('enabled', true)
            ->update(['status' => 'error', 'last_error' => $state === 'unknown'
                ? 'Preview request stopped before its saved response. Prior reports were kept. Review before starting a new import.'
                : 'Preview import failed or access changed. Prior reports were kept. Check GitHub approval and retry.']);
    }
}
