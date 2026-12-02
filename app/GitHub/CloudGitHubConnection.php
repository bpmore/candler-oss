<?php

namespace App\GitHub;

use App\Enums\TeamPermission;
use App\Enums\TeamRole;
use App\Jobs\ContinueCloudWork;
use App\Models\CloudWorkItem;
use App\Models\GitHubConnection;
use App\Models\GitHubConnectionAttempt;
use App\Models\Team;
use App\Models\User;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use JsonMachine\Items;
use JsonMachine\JsonDecoder\ExtJsonDecoder;
use JsonMachine\JsonDecoder\PassThruDecoder;
use RuntimeException;
use Throwable;

/** One-use exchange intent, encrypted transient proof, private pages, atomic legacy publication. */
final class CloudGitHubConnection
{
    public function __construct(private ?Closure $monotonicClock = null) {}

    private function seconds(): float
    {
        return $this->monotonicClock ? (float) ($this->monotonicClock)() : hrtime(true) / 1e9;
    }

    public function start(int $team, int $attempt): CloudWorkItem
    {
        CloudWorkItem::requireDatabaseQueue('inventory');

        return DB::transaction(function () use ($team, $attempt): CloudWorkItem {
            GitHubConnectionAttempt::withoutGlobalScope('tenant')->whereKey($attempt)->where('team_id', $team)->lockForUpdate()->firstOrFail();
            $identity = hash('sha256', 'github-connect:'.$team.':'.$attempt);
            if ($work = CloudWorkItem::where('identity', $identity)->first()) {
                return $work;
            }
            $work = CloudWorkItem::create(['identity' => $identity, 'kind' => 'github-connect', 'phase' => 'app',
                'payload' => ['team_id' => $team, 'attempt_id' => $attempt],
                'progress' => ['page' => 1, 'installation_cursor' => 0, 'installations' => 0, 'repositories' => 0, 'list_count' => 0]]);
            DB::table('cloud_github_authorizations')->insert(['cloud_work_item_id' => $work->id, 'attempt_id' => $attempt]);
            ContinueCloudWork::dispatch($work->id)->beforeCommit();

            return $work;
        });
    }

    private function authorized(CloudWorkItem $work, bool $lock = false): GitHubConnectionAttempt
    {
        $attempt = GitHubConnectionAttempt::withoutGlobalScope('tenant')->whereKey($work->payload['attempt_id'])
            ->where('team_id', $work->payload['team_id'])->when($lock, fn ($q) => $q->lockForUpdate())->firstOrFail();
        $user = User::whereKey($attempt->user_id)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        $team = Team::whereKey($attempt->team_id)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        $membership = DB::table('team_user')->where('user_id', $attempt->user_id)->where('team_id', $attempt->team_id)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        if ($attempt->status !== 'pending' || ! $attempt->expires_at->isFuture() || ! $user || ! $team || ! $user->hasTeamPermission($team, TeamPermission::ManageGitHub) || ! TeamRole::tryFrom($membership?->role ?? '')?->hasPermission(TeamPermission::ManageGitHub)) {
            throw new RuntimeException('GitHub connection expired or permission changed. Start Connect GitHub again.');
        }

        return $attempt;
    }

    public function step(CloudWorkItem $work, string $token): void
    {
        app(TenantContext::class)->run($work->payload['team_id'], fn () => $this->stepScoped($work, $token));
    }

    private function stepScoped(CloudWorkItem $work, string $token): void
    {
        CloudWorkItem::requireDatabaseQueue('inventory');
        $started = $this->seconds();
        try {
            // Several quick checkpoints can finish before the five-turn sleep pause, without extending expiry.
            for ($steps = 0; $steps < 8 && ($this->seconds() - $started) < 180; $steps++) {
                $this->authorized($work);
                if ($work->phase === 'publish') {
                    $work->finish($token, 'done', fn () => $this->publish($work));

                    return;
                }
                if ($work->phase === 'validate') {
                    $this->validate($work, $token);

                    continue;
                }
                if ($work->phase === 'response') {
                    $this->stageResponse($work, $token);

                    continue;
                }
                $client = app(GitHubClient::class);
                $attempt = $this->authorized($work);
                $work->requested($token); // Committed before every outbound call; no transaction held across HTTP.
                if ($work->phase === 'app') {
                    $app = $client->app();
                    if (! is_string($app['slug'] ?? null) || mb_strlen($app['slug']) > 255) {
                        throw new RuntimeException('Invalid GitHub App slug.');
                    }
                    $this->save($work, $token, 'exchange', $work->progress + ['app_slug' => $app['slug']]);
                } elseif ($work->phase === 'exchange') {
                    $access = $client->userToken($attempt->code, $attempt->verifier);
                    $work->owned($token, function (CloudWorkItem $current) use ($access): void {
                        $attempt = $this->authorized($current, true);
                        DB::table('cloud_github_authorizations')->where('cloud_work_item_id', $current->id)->update(['token' => Crypt::encryptString($access)]);
                        $attempt->update(['code' => null, 'verifier' => null]);
                        $current->update(['phase' => 'installations', 'state' => 'claimed']);
                    });
                } elseif (in_array($work->phase, ['installations', 'repositories'], true)) {
                    $auth = DB::table('cloud_github_authorizations')->where('cloud_work_item_id', $work->id)->first();
                    if (! $auth?->token) {
                        throw new RuntimeException('Saved authorization is unavailable.');
                    }
                    $p = $work->progress;
                    $path = $work->phase === 'installations' ? '/user/installations' : '/user/installations/'.$p['installation_id'].'/repositories';
                    $response = $client->pageResponse($path, Crypt::decryptString($auth->token), $p['page']);
                    $p['response_kind'] = $work->phase;
                    $p['response_next'] = $response['next'];
                    $p['response_cursor'] = 0;
                    $work->owned($token, function (CloudWorkItem $current) use ($response, $p): void {
                        $this->authorized($current, true);
                        DB::table('cloud_github_authorizations')->where('cloud_work_item_id', $current->id)->update(['response' => Crypt::encryptString($response['body'])]);
                        $current->update(['phase' => 'response', 'progress' => $p, 'state' => 'claimed']);
                    });
                } else {
                    throw new RuntimeException('Unknown GitHub authorization phase.');
                }
            }
            $work->advance($token, $work->phase, $work->progress);
        } catch (Throwable $error) {
            self::purgeExpired();
            $work->refresh();
            if ($work->claim_token === $token && $work->lease_until?->isFuture()) {
                $work->finish($token, $work->state === 'requested' ? 'unknown' : 'failed', fn () => $this->purge($work));
            }
        }
    }

    private function save(CloudWorkItem $work, string $token, string $phase, array $progress): void
    {
        $work->owned($token, function (CloudWorkItem $current) use ($phase, $progress): void {
            $this->authorized($current, true);
            $current->update(['phase' => $phase, 'progress' => $progress, 'state' => 'claimed']);
        });
    }

    private function fields(string $json): array
    {
        $fields = [];
        foreach (Items::fromString($json, ['decoder' => new PassThruDecoder]) as $key => $raw) {
            $fields[is_string($key) ? json_decode($key, true, 512, JSON_THROW_ON_ERROR) : $key] = $raw;
        }

        return $fields;
    }

    private function stageResponse(CloudWorkItem $work, string $token): void
    {
        $p = $work->progress;
        $auth = DB::table('cloud_github_authorizations')->where('cloud_work_item_id', $work->id)->first();
        $raw = Crypt::decryptString($auth->response);
        $key = $p['response_kind'] === 'installations' ? 'installations' : 'repositories';
        $top = $this->fields($raw);
        if (! isset($top[$key]) || ! str_starts_with(ltrim($top[$key]), '[')) {
            throw new RuntimeException('Invalid GitHub paged list.');
        }
        $rows = [];
        $cursor = 0;
        $exhausted = true;
        foreach (Items::fromString($top[$key], ['decoder' => new ExtJsonDecoder(true)]) as $row) {
            if ($cursor++ < $p['response_cursor']) {
                continue;
            }
            if (! is_array($row)) {
                throw new RuntimeException('Invalid GitHub page entry.');
            }
            if ($key === 'installations') {
                if ((string) ($row['app_id'] ?? '') === (string) config('candler.github.app_id')) {
                    if (! is_int($row['id'] ?? null) || $row['id'] < 1 || ! is_string($row['account']['login'] ?? null) || mb_strlen($row['account']['login']) > 255) {
                        throw new RuntimeException('Invalid installation identity.');
                    }
                    if (! ($row['suspended_at'] ?? null)) {
                        app(GitHubClient::class)->permissions($row['permissions'] ?? []);
                        $rows[] = ['cloud_work_item_id' => $work->id, 'installation_id' => $row['id'], 'account_login' => $row['account']['login']];
                    }
                }
            } else {
                if (! is_int($row['id'] ?? null) || $row['id'] < 1 || ! is_string($row['full_name'] ?? null)
                    || ! preg_match('~^[a-zA-Z0-9_.-]+/[a-zA-Z0-9_.-]+$~D', $row['full_name']) || strlen($row['full_name']) > 255 || ! is_string($row['default_branch'] ?? null) || $row['default_branch'] === '' || mb_strlen($row['default_branch']) > 255) {
                    throw new RuntimeException('Invalid repository identity.');
                }
                $rows[] = ['cloud_work_item_id' => $work->id, 'installation_id' => $p['installation_id'], 'repository_id' => $row['id'], 'full_name' => $row['full_name'], 'default_branch' => $row['default_branch']];
            }
            $p['response_cursor']++;
            $p['list_count']++;
            if ($p['response_cursor'] % 100 === 0) {
                $exhausted = false;
                break;
            }
        }
        $work->owned($token, function (CloudWorkItem $current) use ($p, $rows, $key, $exhausted, $top): void {
            $this->authorized($current, true);
            $table = $key === 'installations' ? 'cloud_github_installations' : 'cloud_github_repositories';
            foreach (array_chunk($rows, 100) as $batch) {
                DB::table($table)->insert($batch);
            }
            $p[$key] += count($rows);
            $phase = 'response';
            if ($exhausted) {
                if (! $p['response_next'] && isset($top['total_count']) && json_decode($top['total_count'], true, 512, JSON_THROW_ON_ERROR) !== $p['list_count']) {
                    throw new RuntimeException('GitHub list changed during import.');
                }
                if ($p['response_next']) {
                    if (++$p['page'] > 1000) {
                        throw new RuntimeException('GitHub list exceeded supported limits.');
                    }
                    $phase = $p['response_kind'];
                } else {
                    $p['page'] = 1;
                    $p['list_count'] = 0;
                    $next = DB::table('cloud_github_installations')->where('cloud_work_item_id', $current->id)->where('id', '>', $p['installation_cursor'])->orderBy('id')->first();
                    if ($next) {
                        $p['installation_cursor'] = (int) $next->id;
                        $p['installation_id'] = (int) $next->installation_id;
                        $phase = 'repositories';
                    } else {
                        $phase = 'validate';
                        $p['validate_cursor'] = 0;
                        $p['validated_repositories'] = 0;
                        $p['validated_installations'] = 0;
                        $p['validate_kind'] = 'installations';
                    }
                }
                DB::table('cloud_github_authorizations')->where('cloud_work_item_id', $current->id)->update(['response' => null]);
            }
            $current->update(['phase' => $phase, 'progress' => $p, 'state' => 'claimed']);
        });
    }

    private function validate(CloudWorkItem $work, string $token): void
    {
        $p = $work->progress;
        $rows = DB::table('cloud_github_'.$p['validate_kind'])->where('cloud_work_item_id', $work->id)->where('id', '>', $p['validate_cursor'])->orderBy('id')->limit(100)->get();
        foreach ($rows as $row) {
            if ($p['validate_kind'] === 'repositories' && ! DB::table('cloud_github_installations')->where('cloud_work_item_id', $work->id)->where('installation_id', $row->installation_id)->exists()) {
                throw new RuntimeException('Orphaned authorization staging.');
            }
            $p['validated_'.$p['validate_kind']]++;
            $p['validate_cursor'] = (int) $row->id;
        }
        $phase = 'validate';
        if ($rows->isEmpty()) {
            if ($p['validated_'.$p['validate_kind']] !== $p[$p['validate_kind']]) {
                throw new RuntimeException('Authorization staging coverage mismatch.');
            }
            if ($p['validate_kind'] === 'installations') {
                $p['validate_kind'] = 'repositories';
                $p['validate_cursor'] = 0;
            } else {
                $phase = 'publish';
            }
        }
        $this->save($work, $token, $phase, $p);
    }

    /** This final transaction is intentionally whole-attempt atomic; dataset-sized SQL can still time out. */
    private function publish(CloudWorkItem $work): void
    {
        $attempt = $this->authorized($work, true);
        Team::whereKey($attempt->team_id)->lockForUpdate()->firstOrFail();
        $id = (int) $work->id;
        $team = (int) $attempt->team_id;
        $timestamp = now()->format('Y-m-d H:i:s');
        $slug = $work->progress['app_slug'];
        $installations = DB::table('cloud_github_installations as s')->where('s.cloud_work_item_id', $id);
        DB::table('github_connections')->insertOrIgnoreUsing(['team_id', 'installation_id', 'account_login', 'app_slug', 'status', 'verified_at', 'created_at', 'updated_at'],
            (clone $installations)->selectRaw('? as team_id, s.installation_id, s.account_login, ? as app_slug, ? as status, ? as verified_at, ? as created_at, ? as updated_at', [$team, $slug, 'active', $timestamp, $timestamp, $timestamp]));
        $mysql = DB::connection()->getDriverName() === 'mysql';
        if ($mysql) {
            DB::update('UPDATE github_connections c JOIN cloud_github_installations s ON s.installation_id=c.installation_id AND s.cloud_work_item_id=? SET c.account_login=s.account_login,c.app_slug=?,c.status=?,c.last_error=NULL,c.verified_at=?,c.updated_at=? WHERE c.team_id=?', [$id, $slug, 'active', $timestamp, $timestamp, $team]);
        } else {
            DB::update('UPDATE github_connections SET account_login=(SELECT s.account_login FROM cloud_github_installations s WHERE s.cloud_work_item_id=? AND s.installation_id=github_connections.installation_id),app_slug=?,status=?,last_error=NULL,verified_at=?,updated_at=? WHERE team_id=? AND installation_id IN(SELECT installation_id FROM cloud_github_installations WHERE cloud_work_item_id=?)', [$id, $slug, 'active', $timestamp, $timestamp, $team, $id]);
        }
        $repos = DB::table('cloud_github_repositories as s')->join('github_connections as c', fn ($join) => $join->on('c.installation_id', '=', 's.installation_id')->where('c.team_id', $team))->where('s.cloud_work_item_id', $id);
        DB::table('github_repositories')->insertOrIgnoreUsing(['team_id', 'github_connection_id', 'repository_id', 'full_name', 'default_branch', 'available', 'created_at', 'updated_at'],
            (clone $repos)->selectRaw('c.team_id,c.id,s.repository_id,s.full_name,s.default_branch,1,?,?', [$timestamp, $timestamp]));
        if ($mysql) {
            DB::update('UPDATE github_repositories r JOIN github_connections c ON c.id=r.github_connection_id JOIN cloud_github_repositories s ON s.repository_id=r.repository_id AND s.installation_id=c.installation_id AND s.cloud_work_item_id=? SET r.full_name=s.full_name,r.default_branch=s.default_branch,r.available=1,r.updated_at=? WHERE c.team_id=?', [$id, $timestamp, $team]);
        } else {
            $match = 'SELECT s.%s FROM cloud_github_repositories s JOIN github_connections c ON c.installation_id=s.installation_id AND c.team_id=github_repositories.team_id WHERE s.cloud_work_item_id=? AND c.id=github_repositories.github_connection_id AND s.repository_id=github_repositories.repository_id';
            DB::update('UPDATE github_repositories SET full_name=('.sprintf($match, 'full_name').'),default_branch=('.sprintf($match, 'default_branch').'),available=1,updated_at=? WHERE team_id=? AND EXISTS('.sprintf($match, 'repository_id').')', [$id, $id, $timestamp, $team, $id]);
        }
        // Models have only tenant assignment/casts, no custom observer side effects. Explicit team keys preserve that invariant.
        $audit = (clone $installations)->join('github_connections as c', fn ($join) => $join->on('c.installation_id', '=', 's.installation_id')->where('c.team_id', $team));
        DB::table('audit_log')->insertUsing(['team_id', 'user_id', 'action', 'subject_type', 'subject_id', 'details', 'created_at', 'updated_at'],
            $audit->selectRaw('c.team_id,?,?,?,c.id,JSON_OBJECT(?,c.installation_id),?,?', [$attempt->user_id, 'github.connected', GitHubConnection::class, 'installation_id', $timestamp, $timestamp]));
        $publishedRepos = (clone $repos)->join('github_repositories as r', fn ($join) => $join->on('r.github_connection_id', '=', 'c.id')->on('r.repository_id', '=', 's.repository_id')->on('r.team_id', '=', 'c.team_id'))
            ->whereRaw($mysql ? 'BINARY r.full_name = BINARY s.full_name AND BINARY r.default_branch = BINARY s.default_branch' : 'r.full_name COLLATE BINARY = s.full_name COLLATE BINARY AND r.default_branch COLLATE BINARY = s.default_branch COLLATE BINARY')->where('r.available', true);
        $publishedInstallations = (clone $installations)->join('github_connections as c', fn ($join) => $join->on('c.installation_id', '=', 's.installation_id')->where('c.team_id', $team))
            ->whereRaw($mysql ? 'BINARY c.account_login = BINARY s.account_login' : 'c.account_login COLLATE BINARY = s.account_login COLLATE BINARY')->where('c.app_slug', $slug)->where('c.status', 'active')->whereNull('c.last_error');
        if ($publishedRepos->count() !== $work->progress['repositories'] || $publishedInstallations->count() !== $work->progress['installations']) {
            throw new RuntimeException('Authorization published coverage mismatch.');
        }
        $this->authorized($work, true); // A slow final publication cannot waive expiry or a permission change.
        $attempt->update(['status' => $work->progress['installations'] ? 'complete' : 'needs_install', 'app_slug' => $slug, 'code' => null, 'verifier' => null]);
        DB::table('cloud_github_authorizations')->where('cloud_work_item_id', $id)->update(['token' => null, 'response' => null]);
    }

    public function purge(CloudWorkItem $work): void
    {
        DB::table('cloud_github_authorizations')->where('cloud_work_item_id', $work->id)->update(['token' => null, 'response' => null]);
        GitHubConnectionAttempt::withoutGlobalScope('tenant')->whereKey($work->payload['attempt_id'])->where('team_id', $work->payload['team_id'])->where('status', 'pending')
            ->update(['status' => 'error', 'error' => 'GitHub connection failed or expired. Start Connect GitHub again.', 'code' => null, 'verifier' => null]);
    }

    public static function purgeExpired(): void
    {
        if (! Schema::hasTable('cloud_github_authorizations')) {
            return;
        }
        DB::table('cloud_github_authorizations')->whereIn('attempt_id', DB::table('github_connection_attempts')->select('id')->where('expires_at', '<=', now()))->update(['token' => null, 'response' => null]);
    }
}
