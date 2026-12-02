<?php

namespace Tests\Feature;

use App\Feeds\CatalogReadContext;
use App\Feeds\CloudFeedProgress;
use App\Feeds\CloudOsvProgress;
use App\Feeds\CloudWordfenceDelta;
use App\Feeds\WordfenceImporter;
use App\Jobs\ContinueCloudWork;
use App\Jobs\ProcessWordfenceWebhook;
use App\Models\CatalogAdvisory as Advisory;
use App\Models\CatalogAdvisoryRange as AdvisoryRange;
use App\Models\CloudWorkItem;
use App\Models\FeedSync;
use App\Models\WordfenceWebhook;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CloudWordfenceDeltaTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cloud-trial.durable_work' => true, 'cloud-trial.durable_delta_batch_events' => 2,
            'queue.default' => 'database', 'queue.connections.database.connection' => null, 'queue.connections.database.retry_after' => 600]);
        $this->freezeTime();
        Http::preventStrayRequests();
    }

    private function record(string $id = 'one'): array
    {
        return ['id' => $id, 'title' => 'Disposable advisory', 'description' => 'Preserved detail', 'cve' => 'CVE-2020-10000',
            'updated' => '2026-10-01T12:00:00.123456789Z', 'published' => '2020-01-01T00:00:00Z',
            'cvss' => ['score' => 7.1, 'vector' => 'vector', 'rating' => 'High'],
            'software' => [['type' => 'plugin', 'slug' => 'test', 'affected_versions' => [
                'first' => ['from_version' => '0', 'from_inclusive' => true, 'to_version' => '1.0', 'to_inclusive' => false],
                'second' => ['from_version' => '2.0', 'from_inclusive' => false, 'to_version' => '3.0', 'to_inclusive' => true]]]]];
    }

    private function receipt(array $changes): WordfenceWebhook
    {
        $payload = ['vulnerabilities' => $changes];

        return WordfenceWebhook::create(['payload_hash' => hash('sha256', json_encode($payload)), 'payload' => $payload,
            'status' => 'pending', 'received_at' => now()]);
    }

    private function start(WordfenceWebhook $receipt): CloudWorkItem
    {
        $job = new ProcessWordfenceWebhook($receipt->id);
        $this->assertSame(25, $job->timeout);
        $job->handle(new WordfenceImporter);

        return CloudWorkItem::where('kind', 'wordfence-delta')->latest('id')->firstOrFail();
    }

    private function turn(CloudWorkItem $work): void
    {
        (new ContinueCloudWork($work->id))->handle(new CloudFeedProgress, new CloudOsvProgress);
        $this->app->forgetInstance(CatalogReadContext::class);
    }

    private function drain(CloudWorkItem $work): void
    {
        for ($i = 0; $i < 100; $i++) {
            if ($work->fresh()->state !== 'pending') {
                return;
            }
            $this->turn($work);
        }
        $this->fail('Disposable delta did not finish.');
    }

    public function test_record_ranges_resume_separately_and_all_delta_effects_publish_once(): void
    {
        $receipt = $this->receipt(['created' => [$this->record()], 'deleted' => ['withdrawn']]);
        $work = $this->start($receipt);
        $this->turn($work);
        $this->assertSame('pending', $work->fresh()->state, $receipt->fresh()->error ?? '');
        $this->assertSame(1, DB::table('cloud_wordfence_advisories')->count());
        $this->assertSame(1, DB::table('cloud_wordfence_ranges')->count());
        $this->assertSame(0, Advisory::count());
        $this->assertSame('pending', $receipt->fresh()->status);
        $this->drain($work);
        $this->assertSame('done', $work->fresh()->state, $receipt->fresh()->error ?? '');
        $this->assertSame('processed', $receipt->fresh()->status);
        $this->assertSame(2, Advisory::count());
        $this->assertSame(2, AdvisoryRange::count());
        $this->assertSame('2026-10-01 12:00:00.123456789', Advisory::where('source_id', 'one')->value('source_updated_key'));
        $this->assertSame($this->record(), Advisory::where('source_id', 'one')->first()->raw);
        $this->assertNotNull(Advisory::where('source_id', 'withdrawn')->first()->withdrawn_at);
        $before = DB::table('jobs')->count();
        $this->turn($work);
        (new ProcessWordfenceWebhook($receipt->id))->handle(new WordfenceImporter);
        $this->assertSame($before, DB::table('jobs')->count());
        $this->assertSame(1, FeedSync::where('mode', 'webhook')->count());
        Http::assertNothingSent();
    }

    public function test_late_duplicate_or_invalid_range_cannot_publish_earlier_valid_staging(): void
    {
        $bad = $this->record('two');
        $bad['software'][0]['affected_versions']['second']['to_inclusive'] = 'yes';
        $receipt = $this->receipt(['created' => [$this->record(), $bad]]);
        $work = $this->start($receipt);
        $this->drain($work);
        $this->assertSame('failed', $work->fresh()->state);
        $this->assertSame('failed', $receipt->fresh()->status);
        $this->assertSame(0, Advisory::count());
        $this->assertGreaterThan(0, DB::table('cloud_wordfence_advisories')->count());
        $duplicate = $this->receipt(['created' => [$this->record('duplicate')], 'deleted' => ['duplicate']]);
        $second = $this->start($duplicate);
        $this->drain($second);
        $this->assertSame('failed', $second->fresh()->state);
        $this->assertSame(0, Advisory::count());
        Http::assertNothingSent();
    }

    public function test_publication_rollback_keeps_prior_updates_deletions_ranges_and_receipt_atomic(): void
    {
        $baseline = $this->receipt(['created' => [$this->record(), $this->record('remove')]]);
        $this->drain($this->start($baseline));
        $replacement = $this->record();
        $replacement['title'] = 'New unpublished title';
        $replacement['updated'] = '2026-10-02T00:00:00Z';
        $receipt = $this->receipt(['created' => [$this->record('new')], 'replaced' => [$replacement], 'deleted' => ['remove']]);
        $work = $this->start($receipt);
        for ($i = 0; $i < 50 && $work->fresh()->phase === 'staging' && $work->fresh()->state === 'pending'; $i++) {
            $this->turn($work);
        }
        for ($i = 0; $i < 100; $i++) {
            if (DB::table('cloud_catalog_generations')->where('cloud_work_item_id', $work->id)->where('mode', 'delta')->where('phase', 'ready')->exists()) {
                break;
            }
            $this->turn($work);
        }
        $this->assertTrue(DB::table('cloud_catalog_generations')->where('cloud_work_item_id', $work->id)->where('phase', 'ready')->exists());
        $before = DB::table('jobs')->count();
        DB::listen(function (QueryExecuted $query): void {
            if (str_contains($query->sql, 'wordfence_webhooks') && ($query->bindings[0] ?? null) === 'processed') {
                throw new \RuntimeException('Disposable final receipt failure.');
            }
        });
        $this->turn($work);
        $this->assertSame('failed', $work->fresh()->state);
        $this->assertSame('failed', $receipt->fresh()->status);
        $this->assertNull($receipt->fresh()->processed_at);
        $this->assertSame(2, Advisory::count());
        $this->assertSame(4, AdvisoryRange::count());
        $this->assertSame('Disposable advisory', Advisory::where('source_id', 'one')->first()->title);
        $this->assertNull(Advisory::where('source_id', 'remove')->first()->withdrawn_at);
        $this->assertFalse(Advisory::where('source_id', 'new')->exists());
        $this->assertSame($before, DB::table('jobs')->count());
        Http::assertNothingSent();
    }

    public function test_older_source_record_cannot_replace_newer_microsecond_or_nanosecond_data(): void
    {
        $new = $this->record();
        $receipt = $this->receipt(['created' => [$new]]);
        $work = $this->start($receipt);
        $this->drain($work);
        $old = $new;
        $old['title'] = 'Stale';
        $old['updated'] = '2026-10-01T12:00:00.123456788Z';
        $later = $this->receipt(['replaced' => [$old]]);
        $second = $this->start($later);
        $this->drain($second);
        $this->assertSame('done', $second->fresh()->state);
        $this->assertSame('Disposable advisory', Advisory::first()->title);
        $this->assertSame(2, AdvisoryRange::count());
        $this->assertSame('2026-10-01 12:00:00.123456789', Advisory::first()->source_updated_key);
        Http::assertNothingSent();
    }

    public function test_later_receipt_waits_without_dropping_earlier_disjoint_delta(): void
    {
        $one = $this->receipt(['created' => [$this->record('first')]]);
        $first = $this->start($one);
        $two = $this->receipt(['created' => [$this->record('second')]]);
        $second = $this->start($two);
        for ($i = 0; $i < 50 && $second->fresh()->phase === 'staging' && $second->fresh()->state === 'pending'; $i++) {
            $this->turn($second);
        }
        $this->turn($second);
        $this->assertSame('pending', $second->fresh()->state);
        $this->assertSame(0, Advisory::count());
        $this->drain($first);
        $this->drain($second);
        $this->assertSame(['first', 'second'], Advisory::orderBy('source_id')->pluck('source_id')->all());
        Http::assertNothingSent();
    }

    public function test_streamed_normalization_matches_existing_importer_and_preserves_extra_raw_fields(): void
    {
        $record = $this->record();
        $record['unused'] = ['value' => 'Preserved'];
        $events = iterator_to_array((new CloudWordfenceDelta)->events(json_encode(['vulnerabilities' => ['created' => [$record]]])), false);
        $expected = (new WordfenceImporter)->normalize($record);
        $actual = $events[0]['data'];
        $actual['raw'] = json_encode(json_decode($actual['raw'], true), JSON_UNESCAPED_SLASHES);
        unset($expected['advisory']['source'],$expected['advisory']['source_id']);
        $this->assertSame($expected['advisory'], $actual);
        $this->assertSame($expected['ranges'], [$events[1]['data'], $events[2]['data']]);
        $this->assertSame('end', $events[3]['type']);
    }

    public function test_withdrawal_and_missing_precision_key_follow_the_existing_importer_guards(): void
    {
        $first = $this->receipt(['created' => [$this->record()]]);
        $this->drain($this->start($first));
        DB::table('cloud_advisory_revisions')->where('advisory_id', Advisory::where('source_id', 'one')->value('id'))->update(['source_updated_key' => null]);
        $stale = $this->record();
        $stale['updated'] = '2026-10-01T12:00:00.123455999Z';
        $stale['title'] = 'Older fallback';
        $second = $this->receipt(['replaced' => [$stale]]);
        $this->drain($this->start($second));
        $this->assertSame('Disposable advisory', Advisory::first()->title);
        $deleted = $this->receipt(['deleted' => ['one']]);
        $this->drain($this->start($deleted));
        $old = $this->receipt(['replaced' => [$this->record()]]);
        $this->drain($this->start($old));
        $this->assertNotNull(Advisory::first()->withdrawn_at);
        $fresh = $this->record();
        $fresh['updated'] = now()->addMinute()->format('Y-m-d\TH:i:s.u').'000Z';
        $fresh['title'] = 'Newer resurrection';
        $last = $this->receipt(['replaced' => [$fresh]]);
        $lastWork = $this->start($last);
        $this->drain($lastWork);
        $this->assertSame('done', $lastWork->fresh()->state, $last->fresh()->error ?? '');
        $this->assertNull(Advisory::first()->withdrawn_at);
        $this->assertSame('Newer resurrection', Advisory::first()->title);
        $this->assertSame(2, AdvisoryRange::count());
        Http::assertNothingSent();
    }

    public function test_failed_attempt_replay_does_not_duplicate_but_a_new_receipt_job_can_retry_safely(): void
    {
        $receipt = $this->receipt(['created' => [$this->record()]]);
        $producer = new ProcessWordfenceWebhook($receipt->id);
        $producer->handle(new WordfenceImporter);
        $work = CloudWorkItem::where('kind', 'wordfence-delta')->firstOrFail();
        $failed = false;
        CloudWorkItem::updating(function (CloudWorkItem $current) use (&$failed): void {
            if (! $failed && $current->kind === 'wordfence-delta' && ($current->progress['cursor'] ?? 0) > 0) {
                $failed = true;
                throw new \RuntimeException('Disposable stage checkpoint failure.');
            }
        });
        $this->turn($work);
        $this->assertSame('failed', $work->fresh()->state);
        $this->assertSame(0, Advisory::count());
        $producer->handle(new WordfenceImporter);
        $this->assertSame(1, CloudWorkItem::where('kind', 'wordfence-delta')->count());
        $this->assertSame(1, FeedSync::count());
        $retry = $this->start($receipt);
        $this->assertNotSame($work->id, $retry->id);
        $this->drain($retry);
        $this->assertSame('done', $retry->fresh()->state);
        $this->assertSame('processed', $receipt->fresh()->status);
        $this->assertSame(1, Advisory::count());
        $this->assertSame(2, AdvisoryRange::count());
        Http::assertNothingSent();
    }
}
