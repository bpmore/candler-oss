<?php

namespace Tests\Feature;

use App\Actions\CloudJobAdmission;
use App\Events\KevCatalogChanged;
use App\Feeds\SyncFeeds;
use App\Jobs\RecoverAlerts;
use App\Jobs\SendDigests;
use App\Jobs\SweepDependabotPreviews;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CloudHourlyQueueCapacityTest extends TestCase
{
    private const URL = 'https://candler-production-test.laravel.cloud';

    private float $clock = 100;

    private ?string $feedPath = null;

    protected function tearDown(): void
    {
        DB::purge('hourly-isolated');
        if ($this->feedPath !== null) {
            File::deleteDirectory($this->feedPath);
        }
        parent::tearDown();
    }

    public static function teamCounts(): array
    {
        return ['empty site' => [0, false], 'two teams' => [2, false], 'multi-stage cached feed' => [0, true]];
    }

    #[DataProvider('teamCounts')]
    public function test_hourly_housekeeping_finishes_without_a_growing_idle_site_backlog(int $teams, bool $withFeed): void
    {
        config([
            'database.connections.hourly-isolated' => array_replace(config('database.connections.sqlite'), ['database' => ':memory:', 'url' => null]),
            'database.default' => 'hourly-isolated',
            'queue.default' => 'database',
            'queue.connections.database' => ['driver' => 'cloud-database', 'connection' => 'hourly-isolated', 'table' => 'jobs',
                'queue' => 'candler-cloud', 'retry_after' => 2100, 'after_commit' => false],
            'cloud-trial.durable_work' => true,
            'cloud-trial.job_admission_enabled' => true,
            'cloud-trial.cloud_url' => self::URL,
            'cloud-trial.scope' => 'candler:hourly-capacity:test',
            'cloud-trial.queue_database' => ':memory:',
            'cloud-trial.sleep_seconds' => 420,
            'cloud-trial.maximum_job_seconds' => 330,
            'candler.dependabot.enabled' => true,
            'app.key' => 'base64:'.base64_encode(str_repeat('a', 32)),
        ]);
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $this->freezeTime();
        User::factory()->count($teams)->create();
        Mail::fake();
        Http::preventStrayRequests();
        $this->app->instance(CloudJobAdmission::class, new CloudJobAdmission(fn (): float => $this->clock));
        Http::fake([self::URL.'/api/cloud-job-admission' => function (Request $request) {
            $challenge = $request->data();
            $this->clock += 0.01;

            return Http::response(['challenge' => $challenge,
                'proof' => app(CloudJobAdmission::class)->signature($challenge, 'response')]);
        }]);
        $queues = ['candler-cloud', 'alerts', 'inventory', 'feeds'];
        Event::dispatch(new WorkerStarting('database', implode(',', $queues), new WorkerOptions(maxTries: 1)));
        $queue = $this->app['queue']->connection('database');

        if ($withFeed) {
            Storage::fake('local');
            Event::fake([KevCatalogChanged::class]);
            $this->feedPath = sys_get_temp_dir().'/candler-hourly-'.bin2hex(random_bytes(6));
            config(['candler.feeds_path' => $this->feedPath, 'candler.persist_feeds' => true,
                'cloud-trial.durable_batch_records' => 1]);
            File::makeDirectory($this->feedPath, 0700, true);
            $entries = array_map(fn (int $id): array => ['cveID' => 'CVE-2026-'.(1000 + $id),
                'dateAdded' => '2026-01-01', 'dueDate' => '2026-01-20',
                'knownRansomwareCampaignUse' => 'Unknown'], range(1, 7));
            File::put($this->feedPath.'/cisa-kev.json', json_encode(['count' => 7, 'vulnerabilities' => $entries]));
            $sync = (new SyncFeeds)->run('kev');
        }

        foreach (range(1, 3) as $hour) {
            SendDigests::dispatch();
            RecoverAlerts::dispatch();
            SweepDependabotPreviews::dispatch();
            for ($turn = 0; $turn < 100; $turn++) {
                $job = null;
                foreach ($queues as $name) {
                    if ($job = $queue->pop($name)) {
                        break;
                    }
                }
                if ($job === null) {
                    break;
                }
                $job->fire();
            }

            $this->assertDatabaseCount('jobs', 0);
            $this->assertDatabaseCount('failed_jobs', 0);
            $this->assertDatabaseCount('cloud_queue_holds', 0);
            $this->assertDatabaseHas('cloud_work_items', ['kind' => 'digest-fanout', 'state' => 'done']);
            $this->assertDatabaseHas('cloud_work_items', ['kind' => 'recover-fanout', 'state' => 'done']);
            $this->assertSame(0, DB::table('cloud_work_items')->where('state', '!=', 'done')->count());
            if ($withFeed) {
                $this->assertSame('success', $sync->fresh()->status);
                $this->assertDatabaseCount('kev_entries', 7);
                Event::assertDispatchedTimes(KevCatalogChanged::class, 1);
            }
            $this->travel(1)->hours();
            $this->clock += 3600;
        }
        Mail::assertNothingSent();
        if ($teams === 0 && ! $withFeed) {
            Http::assertSentCount(18);
        } else {
            Http::assertSent(fn (Request $request) => $request->url() === self::URL.'/api/cloud-job-admission');
        }
    }
}
