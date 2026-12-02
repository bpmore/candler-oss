<?php

namespace Tests\Feature\Feeds;

use App\Feeds\SyncFeeds;
use App\Feeds\WordfenceImporter;
use App\Jobs\ProcessWordfenceWebhook;
use App\Models\Advisory;
use App\Models\AdvisoryRange;
use App\Models\FeedSync;
use App\Models\WordfenceWebhook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WordfenceWebhookTest extends TestCase
{
    use RefreshDatabase;

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        $this->secret = bin2hex(random_bytes(24));
        config(['candler.wordfence_webhook_secret' => $this->secret]);
        Queue::fake();
        Http::preventStrayRequests();
    }

    public function test_unsigned_and_mismatched_requests_are_rejected_before_storage(): void
    {
        $this->postJson('/api/webhooks/wordfence', ['vulnerabilities' => []])->assertUnauthorized();
        $this->withHeader('X-Wordfence-Signature', str_repeat('0', 64))
            ->postJson('/api/webhooks/wordfence', ['vulnerabilities' => []])->assertUnauthorized();
        self::assertSame(0, WordfenceWebhook::count());
        self::assertSame(0, Advisory::count());
        Queue::assertNothingPushed();
    }

    public function test_valid_signature_queues_and_processes_changes_once(): void
    {
        $record = FeedSyncTest::record();
        $payload = ['vulnerabilities' => ['created' => [$record], 'replaced' => [], 'deleted' => []]];
        $this->send($payload)->assertStatus(202);
        Queue::assertPushed(ProcessWordfenceWebhook::class);
        self::assertSame(0, Advisory::count());
        $receipt = WordfenceWebhook::firstOrFail();
        self::assertStringNotContainsString('affected_versions', DB::table('wordfence_webhooks')->value('payload'));
        $job = new ProcessWordfenceWebhook($receipt->id);
        $job->handle(app(WordfenceImporter::class));
        self::assertSame('processed', $receipt->fresh()->status);
        self::assertSame(1, Advisory::count());
        self::assertSame(1, AdvisoryRange::count());
        $job->handle(app(WordfenceImporter::class));
        $this->send($payload)->assertOk()->assertJson(['status' => 'duplicate']);
        self::assertSame(1, WordfenceWebhook::count());
        self::assertSame(1, FeedSync::where('mode', 'webhook')->count());
        Http::assertNothingSent();
    }

    public function test_newer_replace_wins_over_a_late_older_replace_even_within_one_second(): void
    {
        $new = FeedSyncTest::record();
        $new['updated'] = '2026-10-01T12:00:00.000002Z';
        $new['title'] = 'New title';
        $this->process(['created' => [$new]]);
        $old = $new;
        $old['updated'] = '2026-10-01T12:00:00.000001Z';
        $old['title'] = 'Old title';
        $this->process(['replaced' => [$old]]);
        self::assertSame('New title', Advisory::first()->title);
        self::assertSame('000002', Advisory::first()->source_updated_at->format('u'));
    }

    public function test_deletion_cannot_be_undone_by_an_older_disk_snapshot(): void
    {
        $dir = sys_get_temp_dir().'/candler-old-snapshot-'.bin2hex(random_bytes(5));
        mkdir($dir);
        config(['candler.feeds_path' => $dir]);
        $path = $dir.'/wordfence-production.json';
        file_put_contents($path, json_encode(['one' => FeedSyncTest::record()]));
        touch($path, now()->subDay()->getTimestamp());
        try {
            app(SyncFeeds::class)->run('wordfence');
            $this->process(['deleted' => ['one']]);
            self::assertNotNull(Advisory::first()->withdrawn_at);
            app(SyncFeeds::class)->run('wordfence');
            self::assertNotNull(Advisory::first()->withdrawn_at);
            $this->process(['replaced' => [FeedSyncTest::record()]]);
            self::assertNotNull(Advisory::first()->withdrawn_at);
            Http::assertNothingSent();
        } finally {
            unlink($path);
            rmdir($dir);
        }
    }

    public function test_invalid_signed_range_leaves_all_advisories_unchanged_and_records_failure(): void
    {
        $good = FeedSyncTest::record('good');
        $bad = FeedSyncTest::record('bad');
        $bad['software'][0]['affected_versions']['* - 2.0']['to_inclusive'] = 'yes';
        $this->send(['vulnerabilities' => ['created' => [$good, $bad]]])->assertStatus(202);
        try {
            (new ProcessWordfenceWebhook(WordfenceWebhook::first()->id))->handle(app(WordfenceImporter::class));
            self::fail('Malformed signed payload must fail.');
        } catch (\RuntimeException) {
            self::assertSame(0, Advisory::count());
            self::assertSame('failed', WordfenceWebhook::first()->status);
            self::assertSame('failed', FeedSync::first()->status);
        }
    }

    public function test_missing_secret_disables_the_endpoint(): void
    {
        config(['candler.wordfence_webhook_secret' => null]);
        $this->postJson('/api/webhooks/wordfence', ['vulnerabilities' => []])->assertStatus(503);
        Queue::assertNothingPushed();
    }

    private function process(array $changes): void
    {
        $this->send(['vulnerabilities' => $changes])->assertStatus(202);
        $receipt = WordfenceWebhook::latest('id')->firstOrFail();
        (new ProcessWordfenceWebhook($receipt->id))->handle(app(WordfenceImporter::class));
    }

    private function send(array $payload): \Illuminate\Testing\TestResponse
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);

        return $this->call('POST', '/api/webhooks/wordfence', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_WORDFENCE_SIGNATURE' => hash_hmac('sha256', $body, $this->secret),
        ], $body);
    }
}
