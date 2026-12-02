<?php

namespace Tests\Feature;

use App\Logging\ScrubSecrets;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class SecretLoggingTest extends TestCase
{
    public function test_real_log_channel_scrubs_secrets_before_writing(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'candler-log-');
        config(['candler.wordfence_api_key' => 'test-wordfence-secret']);
        config(['logging.channels.scrub-test' => ['driver' => 'single', 'path' => $path, 'tap' => [ScrubSecrets::class]]]);
        try {
            $logger = Log::channel('scrub-test');
            $logger->error('Request failed with test-wordfence-secret', ['token' => 'private-token']);
            $text = file_get_contents($path);
            self::assertStringNotContainsString('test-wordfence-secret', $text);
            self::assertStringNotContainsString('private-token', $text);
            self::assertStringContainsString('[REDACTED]', $text);
        } finally {
            unlink($path);
        }
    }
}
