<?php

namespace App\Jobs;

use App\Enums\TeamPermission;
use App\GitHub\CloudGitHubConnection;
use App\GitHub\GitHubApiException;
use App\GitHub\GitHubClient;
use App\Models\AuditLog;
use App\Models\GitHubConnection;
use App\Models\GitHubConnectionAttempt;
use App\Models\GitHubRepository;
use App\Models\Team;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class CompleteGitHubConnection implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 240;

    public bool $cloudDurable = false;

    public function __construct(public int $teamId, public int $attemptId)
    {
        if (config('cloud-trial.durable_work')) {
            $this->cloudDurable = true;
            $this->timeout = 25;
        }
        $this->onQueue('inventory');
    }

    public function handle(TenantContext $context, GitHubClient $client): void
    {
        if (($this->cloudDurable ?? false) || config('cloud-trial.durable_work')
            || (Schema::hasTable('cloud_github_authorizations') && DB::table('cloud_github_authorizations')->where('attempt_id', $this->attemptId)->exists())) {
            app(CloudGitHubConnection::class)->start($this->teamId, $this->attemptId);

            return;
        }
        $context->run($this->teamId, function () use ($client) {
            Cache::lock('candler:github-attempt:'.$this->attemptId, 300)->block(5, function () use ($client) {
                $attempt = GitHubConnectionAttempt::find($this->attemptId);
                if (! $attempt || $attempt->status !== 'pending') {
                    return;
                }
                try {
                    $this->authorize($attempt);
                    $app = $client->app();
                    $token = $client->userToken($attempt->code, $attempt->verifier);
                    $installations = $client->pages('/user/installations', $token, 'installations');
                    $verified = [];
                    foreach ($installations as $installation) {
                        if ((string) ($installation['app_id'] ?? '') !== (string) config('candler.github.app_id')) {
                            continue;
                        }
                        if (! is_int($installation['id'] ?? null) || ! is_string($installation['account']['login'] ?? null)) {
                            throw new RuntimeException('GitHub installation identity is invalid.');
                        }
                        if ($installation['suspended_at'] ?? null) {
                            continue;
                        }
                        $client->permissions($installation['permissions'] ?? []);
                        // A user token proves access; knowing an installation ID is never sufficient.
                        $repositories = $client->pages('/user/installations/'.$installation['id'].'/repositories', $token, 'repositories');
                        foreach ($repositories as $repo) {
                            if (! is_int($repo['id'] ?? null) || ! is_string($repo['full_name'] ?? null)
                                || ! preg_match('~^[a-zA-Z0-9_.-]+/[a-zA-Z0-9_.-]+$~D', $repo['full_name'])
                                || ! is_string($repo['default_branch'] ?? null) || $repo['default_branch'] === '') {
                                throw new RuntimeException('GitHub returned an invalid repository identity.');
                            }
                        }
                        $verified[] = [$installation, $repositories];
                    }
                    DB::transaction(function () use ($attempt, $verified, $app) {
                        $attempt = GitHubConnectionAttempt::lockForUpdate()->findOrFail($attempt->id);
                        $this->authorize($attempt);
                        foreach ($verified as [$installation,$repositories]) {
                            $connection = GitHubConnection::updateOrCreate(['installation_id' => $installation['id']], ['account_login' => $installation['account']['login'], 'app_slug' => $app['slug'], 'status' => 'active', 'verified_at' => now(), 'last_error' => null]);
                            foreach ($repositories as $repo) {
                                GitHubRepository::updateOrCreate(['github_connection_id' => $connection->id, 'repository_id' => $repo['id']], ['full_name' => $repo['full_name'], 'default_branch' => $repo['default_branch'], 'available' => true]);
                            }
                            AuditLog::create(['team_id' => $this->teamId, 'user_id' => $attempt->user_id, 'action' => 'github.connected', 'subject_type' => GitHubConnection::class, 'subject_id' => $connection->id, 'details' => ['installation_id' => $connection->installation_id]]);
                        }
                        $attempt->update(['status' => $verified ? 'complete' : 'needs_install', 'app_slug' => $app['slug'], 'code' => null, 'verifier' => null]);
                    });
                } catch (RuntimeException $error) {
                    $message = (get_class($error) === RuntimeException::class || $error instanceof GitHubApiException) ? $error->getMessage() : 'GitHub connection failed. Start Connect GitHub again.';
                    $attempt->update(['status' => 'error', 'error' => $message, 'code' => null, 'verifier' => null]);
                }
            });
        });
    }

    private function authorize(GitHubConnectionAttempt $attempt): void
    {
        $user = User::find($attempt->user_id);
        $team = Team::find($this->teamId);
        if (! $user || ! $team || ! $user->hasTeamPermission($team, TeamPermission::ManageGitHub) || $attempt->expires_at->isPast()) {
            throw new RuntimeException('GitHub connection expired or team permission changed. Start Connect GitHub again.');
        }
    }

    public function failed(?\Throwable $error): void
    {
        app(TenantContext::class)->run($this->teamId, fn () => GitHubConnectionAttempt::whereKey($this->attemptId)->where('status', 'pending')->update(['status' => 'error', 'error' => 'GitHub connection failed. Start Connect GitHub again.', 'code' => null, 'verifier' => null]));
    }
}
