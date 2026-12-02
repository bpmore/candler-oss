<?php

namespace App\Dependabot;

use App\Jobs\ContinueCloudWork;
use App\Models\CloudWorkItem;
use App\Models\DependabotRepository;
use App\Models\Team;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Preserve the original at-most200 due choices while committing one candidate at a time. */
final class CloudDependabotSweep
{
    public function start(?string $operation): CloudWorkItem
    {
        CloudWorkItem::requireDatabaseQueue('inventory');

        return DB::transaction(function () use ($operation): CloudWorkItem {
            $identity = hash('sha256', 'dependabot-sweep:'.($operation ?? Str::uuid()));
            if ($work = CloudWorkItem::where('identity', $identity)->first()) {
                return $work;
            }
            $candidates = config('candler.dependabot.enabled') ? DependabotRepository::withoutGlobalScope('tenant')
                ->where('enabled', true)->where('automatic_refresh', true)->where('status', 'success')->whereNotNull('last_success_at')
                ->where('last_attempt_at', '<=', now()->utc()->subHours(6))->whereIn('team_id', Team::select('id'))
                ->orderBy('last_attempt_at')->orderBy('id')->limit(200)->get(['id', 'team_id'])->map(fn ($row): array => ['id' => (int) $row->id, 'team_id' => (int) $row->team_id])->all() : [];
            $work = CloudWorkItem::create(['identity' => $identity, 'kind' => 'dependabot-sweep', 'payload' => ['candidates' => $candidates], 'progress' => ['cursor' => 0]]);
            ContinueCloudWork::dispatch($work->id)->beforeCommit();

            return $work;
        });
    }

    public function step(CloudWorkItem $work, string $token): void
    {
        CloudWorkItem::requireDatabaseQueue('inventory');
        $cursor = $work->progress['cursor'];
        $candidate = $work->payload['candidates'][$cursor] ?? null;
        if ($candidate === null || ! config('candler.dependabot.enabled')) {
            $work->finish($token);

            return;
        }
        $progress = $work->progress;
        $progress['cursor']++;
        $work->advance($token, 'start', $progress, function () use ($candidate): void {
            app(TenantContext::class)->run($candidate['team_id'], function () use ($candidate): void {
                if ($preview = DependabotRepository::find($candidate['id'])) {
                    // Captured durable lineage keeps the queue insert in this transaction after flag rollback.
                    app(PreviewRefresh::class)->request($preview, automatic: true, durable: true);
                }
            });
        });
    }
}
