<?php

namespace App\Jobs;

use App\Dependabot\CloudDependabotProgress;
use App\Dependabot\DependabotClient;
use App\Dependabot\ReportNormalizer;
use App\GitHub\GitHubApiException;
use App\Models\Asset;
use App\Models\DependabotImport;
use App\Models\DependabotReport;
use App\Models\DependabotRepository;
use App\Models\GitHubConnection;
use App\Models\GitHubRepository;
use App\Models\Team;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Preview only: never edits inventory/findings or dispatches customer notifications. */
class ImportDependabotPreview implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    private ?int $importId = null;

    // Old queued payloads have no origin; never relabel them as known manual runs.
    public string $origin = 'legacy';

    public bool $cloudDurable = false;

    public int $tries = 1;

    public int $timeout = 600;

    public int $uniqueFor = 900;

    public function __construct(public int $teamId, public int $repositoryId, public int $revision, string $origin = 'manual', bool $durable = false)
    {
        if (! in_array($origin, ['manual', 'automatic'], true)) {
            throw new \InvalidArgumentException('Invalid import origin.');
        }
        $this->origin = $origin;
        if ($durable || config('cloud-trial.durable_work')) {
            $this->cloudDurable = true;
            $this->timeout = 25;
        }
        $this->onQueue('inventory');
    }

    public function uniqueId(): string
    {
        return 'dependabot:'.$this->teamId.':'.$this->repositoryId.':'.$this->revision;
    }

    public function handle(TenantContext $context, DependabotClient $client, ReportNormalizer $normalizer): void
    {
        if (($this->cloudDurable ?? false) || config('cloud-trial.durable_work')) {
            app(CloudDependabotProgress::class)->start($this->teamId, $this->repositoryId, $this->revision, $this->origin);

            return;
        }
        if (! config('candler.dependabot.enabled') || ! Team::find($this->teamId)) {
            return;
        }
        $context->run($this->teamId, function () use ($client, $normalizer) {
            Cache::lock('candler:dependabot:'.$this->teamId.':'.$this->repositoryId, 660)->block(3, function () use ($client, $normalizer) {
                $repo = DependabotRepository::find($this->repositoryId);
                if (! $repo || ! $repo->enabled || $repo->revision !== $this->revision) {
                    return;
                }
                $run = DependabotImport::create(['dependabot_repository_id' => $repo->id, 'started_at' => now(),
                    'origin' => in_array($this->origin, ['manual', 'automatic'], true) ? $this->origin : 'legacy', 'requested_revision' => $this->revision]);
                $this->importId = $run->id;
                $repo->update(['status' => 'importing', 'last_attempt_at' => now(), 'last_error' => null]);
                try {
                    [$asset,$connection,$mapping] = $this->access($repo);
                    $token = $client->token((int) $connection->installation_id, (int) $mapping->repository_id);
                    $reports = [];
                    foreach ($client->alerts($mapping->full_name, $token) as $raw) {
                        $data = $normalizer->normalize($raw, $mapping->full_name);
                        if (isset($reports[$data['alert_number']])) {
                            throw new RuntimeException('Duplicate report in snapshot.');
                        }
                        $reports[$data['alert_number']] = $data;
                    }
                    unset($token);
                    DB::transaction(function () use ($repo, $run, $reports, $asset) {
                        $current = DependabotRepository::lockForUpdate()->find($repo->id);
                        if (! $current || ! $current->enabled || $current->revision !== $this->revision || ! config('candler.dependabot.enabled')) {
                            $run->update(['status' => 'cancelled', 'finished_at' => now()]);

                            return;
                        }
                        [$fresh] = $this->access($current);
                        if ($fresh->github_connection_id !== $asset->github_connection_id || $fresh->github_repo_id !== $asset->github_repo_id) {
                            throw new RuntimeException('Repository selection changed.');
                        }
                        foreach ($reports as $data) {
                            $existing = DependabotReport::where('dependabot_repository_id', $repo->id)->where('alert_number', $data['alert_number'])->first();
                            if ($existing && ($existing->source_updated_at->gt($data['source_updated_at'])
                                || ($existing->source_updated_at->eq($data['source_updated_at']) && $existing->content_hash !== $data['content_hash']))) {
                                throw new RuntimeException('Stale or conflicting source report.');
                            }
                        }
                        DependabotReport::where('dependabot_repository_id', $repo->id)->update(['seen_in_latest' => false]);
                        foreach ($reports as $data) {
                            DependabotReport::updateOrCreate(
                                ['dependabot_repository_id' => $repo->id, 'alert_number' => $data['alert_number']], $data);
                        }
                        $run->update(['status' => 'success', 'records' => count($reports), 'finished_at' => now()]);
                        $current->update(['status' => 'success', 'last_success_at' => now(), 'last_error' => null]);
                    });
                } catch (\Throwable $error) {
                    // Do not print or persist provider bodies, raw reports, credentials, or exception text.
                    $run->update(['status' => 'failed', 'finished_at' => now()]);
                    $message = $error instanceof GitHubApiException ? match ($error->httpStatus) {
                        401,403,404 => 'GitHub denied access or could not find this repository. Check installation approval, repository access, and Dependabot availability. Prior reports were kept.',
                        429 => 'GitHub rate-limited the preview. Wait before retrying. Prior reports were kept.',
                        default => 'GitHub could not complete the preview. Prior reports were kept.',
                    } : 'Preview import failed or access is unavailable. Prior reports were kept. Check GitHub approval and retry.';
                    DependabotRepository::whereKey($repo->id)->where('revision', $this->revision)->where('enabled', true)->update([
                        'status' => 'error', 'last_error' => $message,
                    ]);
                }
            });
        });
    }

    private function access(DependabotRepository $repo): array
    {
        $asset = Asset::findOrFail($repo->asset_id);
        if ($asset->type !== 'github_repo') {
            throw new RuntimeException('Not a selected repository.');
        }
        $connection = GitHubConnection::whereKey($asset->github_connection_id)->where('status', 'active')->firstOrFail();
        $mapping = GitHubRepository::where('github_connection_id', $connection->id)->where('repository_id', $asset->github_repo_id)->where('available', true)->firstOrFail();

        return [$asset, $connection, $mapping];
    }

    public function failed(?\Throwable $error): void
    {
        if ($this->cloudDurable ?? false) {
            return;
        }
        app(TenantContext::class)->run($this->teamId, function () {
            DependabotRepository::whereKey($this->repositoryId)->where('revision', $this->revision)->where('enabled', true)
                ->update(['status' => 'error', 'last_error' => 'Preview job did not finish. Prior reports were kept. Retry after checking access.']);
            DependabotImport::whereKey($this->importId ?? 0)->where('dependabot_repository_id', $this->repositoryId)->where('status', 'running')
                ->update(['status' => 'failed', 'finished_at' => now()]);
        });
    }
}
