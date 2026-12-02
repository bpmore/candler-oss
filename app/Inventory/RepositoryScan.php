<?php

declare(strict_types=1);
namespace App\Inventory;

use App\GitHub\GitHubClient;
use App\Inventory\Lockfiles\LockfileParser;
use App\Jobs\MatchOsvComponents;
use App\Models\{Asset,Component,GitHubConnection};
use RuntimeException;

final class RepositoryScan
{
    public function run(Asset $snapshot): void
    {
        $connection=GitHubConnection::find($snapshot->github_connection_id);
        if (!$connection || $connection->status!=='active') throw new RuntimeException('GitHub is disconnected or unavailable. Existing inventory was kept.');
        $client=app(GitHubClient::class);
        $token=$client->installationToken((int)$connection->installation_id,(int)$snapshot->github_repo_id);
        $repo=$snapshot->github_repo_full_name;
        if (!is_string($repo) || !preg_match('~^[a-zA-Z0-9_.-]+/[a-zA-Z0-9_.-]+$~D',$repo)) throw new RuntimeException('Repository identity is invalid. Reconnect GitHub.');
        $metadata=$client->get('/repos/'.$repo,$token);
        if (($metadata['id']??null)!==$snapshot->github_repo_id || !is_string($metadata['default_branch']??null) || $metadata['default_branch']==='') {
            throw new RuntimeException('Repository identity or default branch changed. Reconnect GitHub. Existing inventory was kept.');
        }
        $branch=$metadata['default_branch'];
        try {
            $commit=$client->get('/repos/'.$repo.'/commits/'.rawurlencode($branch),$token);
        } catch (\App\GitHub\GitHubApiException $error) {
            // An authenticated, empty branch list proves no root lockfile can exist.
            if ($error->httpStatus!==409 || $client->get('/repos/'.$repo.'/branches',$token)!==[]) throw $error;
            $this->apply($snapshot,['has_lockfile'=>false,'components'=>[]],$branch,null);
            return;
        }
        $sha=$commit['sha']??null;
        if (!is_string($sha) || !preg_match('/^[a-f0-9]{40,64}$/D',$sha)) throw new RuntimeException('GitHub did not return a valid commit. Existing inventory was kept.');
        $composer=$client->file($repo,$sha,'composer.lock',$token);
        $npm=$client->file($repo,$sha,'package-lock.json',$token);
        // Recheck contents access: a missing file and revoked access can both appear as HTTP 404.
        $client->get('/repos/'.$repo.'/commits/'.$sha,$token);
        $parsed=app(LockfileParser::class)->parse($composer,$npm);
        $this->apply($snapshot,$parsed,$branch,$sha);
    }

    public function apply(Asset $snapshot, array $parsed, string $branch, ?string $sha): void
    {
        app(Inventory::class)->locked($snapshot->id,function (Asset $asset) use ($snapshot,$parsed,$branch,$sha) {
            if ((int)$asset->inventory_revision !== (int)$snapshot->inventory_revision) return;
            $connection=GitHubConnection::find($asset->github_connection_id);
            if (!$connection || $connection->status!=='active') throw new RuntimeException('GitHub connection is no longer active. Existing inventory was kept.');
            $existing=$asset->components()->get(); $used=[];
            $incoming=collect($parsed['components'])->groupBy(fn ($c)=>$c['ecosystem'].'|'.$c['name']);
            foreach ($parsed['components'] as $item) {
                $same=$existing->where('ecosystem',$item['ecosystem'])->where('name',$item['name']);
                $component=$same->firstWhere('version',$item['version']);
                // Preserve identity on an unambiguous single-version upgrade.
                $active=$same->whereNull('removed_at');
                if (!$component && $active->count()===1 && $incoming[$item['ecosystem'].'|'.$item['name']]->count()===1) $component=$active->first();
                $component ??= new Component(['asset_id'=>$asset->id]);
                $component->fill($item+['removed_at'=>null,'check_status'=>$item['status']==='matchable'?'pending':'not_checked','check_error'=>$item['unmatchable_reason']]);
                $component->save(); $used[]=$component->id;
                $component->findings()->where('affects_current_version',true)->update(['affects_current_version'=>null]);
            }
            foreach ($asset->activeComponents()->whereNotIn('id',$used)->get() as $removed) {
                $removed->update(['removed_at'=>now()]); app(FindingReconciler::class)->retire($removed);
            }
            $empty=$parsed['components']===[];
            $asset->update(['default_branch'=>$branch,'github_head_sha'=>$sha,
                'last_scan_status'=>$empty?'not_checked':'pending','last_scan_error'=>null,
                'last_scan_reason'=>$empty ? ($parsed['has_lockfile']?'lockfile has no dependencies':'no lockfile') : 'OSV matching queued',
                'last_scanned_at'=>$empty?now():$asset->last_scanned_at]);
            if (!$empty) MatchOsvComponents::dispatch((int)$asset->team_id,(int)$asset->id,(int)$asset->inventory_revision)->afterCommit();
        });
    }
}
