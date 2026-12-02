<?php

use App\Feeds\FeedScheduler;
use App\GitHub\CloudGitHubConnection;
use App\Jobs\ProcessGitHubWebhook;
use App\Jobs\RecoverAlerts;
use App\Jobs\SendDigests;
use App\Jobs\SweepDependabotPreviews;
use App\Jobs\SweepRepositories;
use App\Models\GitHubConnectionAttempt;
use App\Models\GitHubWebhook;
use App\Models\TeamInvitation;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// Eligibility is checked hourly; a source is downloaded at most once per rolling 24 hours.
Schedule::call(fn () => app(FeedScheduler::class)->dispatchDue())
    ->name('candler-feed-eligibility')->hourly()->withoutOverlapping()->description('Queue due daily advisory feed work');

Schedule::call(function () {
    TeamInvitation::whereNotNull('expires_at')->where('expires_at', '<', now())->delete();
})->daily()->description('Delete expired team invitations');

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::job(new SweepRepositories)->daily()->name('candler-daily-repositories')->withoutOverlapping();
Schedule::call(function () {
    CloudGitHubConnection::purgeExpired();
    GitHubConnectionAttempt::withoutGlobalScope('tenant')->whereIn('status', ['authorizing', 'pending'])->where('expires_at', '<', now())->update(['status' => 'expired', 'code' => null, 'verifier' => null, 'error' => 'Authorization expired. Start Connect GitHub again.']);
    GitHubWebhook::where('status', 'pending')->select('id')->chunkById(100, function ($receipts) {
        foreach ($receipts as $receipt) {
            ProcessGitHubWebhook::dispatch($receipt->id);
        }
    });
})->hourly()->name('candler-github-recovery')->withoutOverlapping();

Schedule::job(new SendDigests)->hourly()->name('candler-team-digests')->withoutOverlapping();
Schedule::job(new RecoverAlerts)->hourly()->name('candler-alert-recovery')->withoutOverlapping();

Schedule::job(new SweepDependabotPreviews)->hourly()->name('candler-dependabot-previews')
    ->withoutOverlapping()->when(fn () => (bool) config('candler.dependabot.enabled'));
