<?php

namespace Tests\Feature\Feeds;

use App\Feeds\CloudFeedProgress;
use App\Feeds\FeedDiskUsage;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class FeedDiskUsageTest extends TestCase
{
    public function test_diagnostic_copy_preserves_bytes_and_stops_at_the_extra_byte_limit(): void
    {
        config(['candler.feed_disk_diagnostics' => true]);
        Log::shouldReceive('build')->andReturnSelf();
        Log::shouldReceive('info')->twice();
        $input = tmpfile();
        $output = tmpfile();
        ftruncate($input, 67108874);
        try {
            $copied = (new \ReflectionMethod(CloudFeedProgress::class, 'copySnapshot'))
                ->invoke(new CloudFeedProgress, $input, $output, 67108865, 123);

            self::assertSame(67108865, $copied);
            self::assertSame(67108865, fstat($output)['size']);
            self::assertSame(67108865, ftell($input));
        } finally {
            fclose($input);
            fclose($output);
        }
    }

    public function test_disabled_diagnostics_do_not_resolve_a_logger(): void
    {
        config(['candler.feed_disk_diagnostics' => false]);
        Log::shouldReceive('build')->never();

        FeedDiskUsage::record('test', 123);
    }

    public function test_unlinked_open_file_is_reported_without_its_name_or_contents(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'candler-diagnostic-');
        $stream = fopen($path, 'w+b');
        fwrite($stream, str_repeat('private-content', 10000));
        fflush($stream);
        unlink($path);
        try {
            $usage = FeedDiskUsage::snapshot();

            self::assertContains(['bytes' => 150000, 'allocated' => (fstat($stream)['blocks'] ?? 0) * 512, 'links' => 0], $usage['largest_open_files']);
            self::assertStringNotContainsString($path, json_encode($usage));
            self::assertStringNotContainsString('private-content', json_encode($usage));
        } finally {
            fclose($stream);
        }
    }

    public function test_logger_failure_does_not_interrupt_feed_processing(): void
    {
        config(['candler.feed_disk_diagnostics' => true]);
        Log::shouldReceive('build')->once()->andThrow(new \RuntimeException('logger unavailable'));

        FeedDiskUsage::record('test', 123);
    }

    public function test_enabled_diagnostics_keep_working_when_normal_logs_require_warning(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'candler-diagnostic-log-');
        config(['candler.feed_disk_diagnostics' => true, 'logging.channels.stderr.level' => 'warning',
            'logging.channels.stderr.handler_with.stream' => $path]);

        try {
            FeedDiskUsage::record('test', 123);

            $text = file_get_contents($path);
            self::assertStringContainsString('Candler feed disk usage', $text);
            self::assertStringContainsString('"work_id":123', $text);
            self::assertSame('warning', config('logging.channels.stderr.level'));
        } finally {
            unlink($path);
        }
    }
}
