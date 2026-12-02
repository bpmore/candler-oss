<?php

namespace Tests\Unit;

use App\Logging\RedactSecrets;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;

class RedactSecretsTest extends TestCase
{
    public function test_unconfigured_keys_and_session_headers_are_redacted(): void
    {
        $record = new LogRecord(new \DateTimeImmutable, 'test', Level::Error,
            'https://provider.example/callback?api_key=key-in-url&sig=signed-url&safe=visible', [
                'headers' => ['X-API-Key' => 'key-in-header', 'Cookie' => 'session-cookie', 'Set-Cookie' => 'new-session-cookie'],
                'nested' => ['api_key' => 'key-in-context', 'recovery_codes' => ['recovery-code']],
                'safe' => 'visible',
            ]);
        $result = (new RedactSecrets)($record);
        $text = json_encode([$result->message, $result->context]);
        foreach (['key-in-url', 'signed-url', 'key-in-header', 'session-cookie', 'key-in-context', 'recovery-code'] as $secret) {
            self::assertStringNotContainsString($secret, $text);
        }
        self::assertSame('visible', $result->context['safe']);
        self::assertStringContainsString('safe=visible', $result->message);
    }

    public function test_redacts_messages_nested_context_and_exceptions_before_formatting(): void
    {
        $message = 'key-value https://hooks.slack.com/services/private/path https://tenant.logic.azure.com/workflows/private Bearer abc123 /reset-password/reset123?token=token123&invitation=invite123&signature=sig123';
        $record = new LogRecord(new \DateTimeImmutable, 'test', Level::Error, $message, [
            'nested' => ['two_factor_secret' => 'seed123', 'token' => 'raw-token'],
            'exception' => new \RuntimeException('failed with key-value'),
        ]);
        $result = (new RedactSecrets(['key-value']))($record);
        $text = json_encode([$result->message, $result->context]);
        foreach (['key-value', 'private/path', 'workflows/private', 'abc123', 'reset123', 'token123', 'invite123', 'sig123', 'seed123', 'raw-token'] as $secret) {
            self::assertStringNotContainsString($secret, $text);
        }
        self::assertStringContainsString('[REDACTED]', $text);
    }
}
