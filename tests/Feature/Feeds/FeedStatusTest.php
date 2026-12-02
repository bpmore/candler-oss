<?php

namespace Tests\Feature\Feeds;

use App\Models\FeedSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FeedStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_no_sync_is_reported_as_missing_instead_of_clean(): void
    {
        Http::preventStrayRequests();
        $this->artisan('candler:feed-status')->expectsOutputToContain('not synced')->assertExitCode(0);
        Http::assertNothingSent();
    }

    public function test_failed_attempt_does_not_replace_last_complete_data_time(): void
    {
        Http::preventStrayRequests();
        FeedSync::create([
            'source' => 'wordfence', 'mode' => 'cache', 'status' => 'success', 'records' => 12,
            'started_at' => now(), 'finished_at' => now(), 'data_as_of' => '2026-01-01 12:00:00',
        ]);
        FeedSync::create([
            'source' => 'wordfence', 'mode' => 'download', 'status' => 'failed',
            'started_at' => now(), 'finished_at' => now(), 'error' => 'Feed server unavailable.',
        ]);
        FeedSync::create([
            'source' => 'wordfence', 'mode' => 'cache', 'status' => 'success', 'records' => 12,
            'started_at' => now(), 'finished_at' => now(), 'data_as_of' => '2026-01-01 12:00:00',
        ]);
        self::assertSame(0, \Illuminate\Support\Facades\Artisan::call('candler:feed-status'));
        $output = \Illuminate\Support\Facades\Artisan::output();
        self::assertStringContainsString('2026-01-01 12:00:00 UTC', $output);
        self::assertStringContainsString('failed', $output);
        self::assertStringContainsString('Feed server unavailable.', $output);
        self::assertStringContainsString('last download attempt failed', $output);
        Http::assertNothingSent();
    }
}
