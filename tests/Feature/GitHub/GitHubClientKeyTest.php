<?php

namespace Tests\Feature\GitHub;

use App\GitHub\GitHubClient;
use RuntimeException;
use Tests\TestCase;

class GitHubClientKeyTest extends TestCase
{
    public function test_signs_with_inline_key_without_a_key_file(): void
    {
        [$pem, $public] = $this->key();
        config(['candler.github.private_key' => $pem, 'candler.github.private_key_path' => null,
            'candler.github.client_id' => 'test-inline-client']);

        $token = app(GitHubClient::class)->jwt();

        [$header, $claims, $signature] = explode('.', $token);
        $this->assertSame(1, openssl_verify($header.'.'.$claims, base64_decode(strtr($signature, '-_', '+/')), $public, OPENSSL_ALGO_SHA256));
        $this->assertSame('test-inline-client', json_decode(base64_decode(strtr($claims, '-_', '+/')), true)['iss']);
    }

    public function test_keeps_existing_file_based_key_support(): void
    {
        [$pem, $public] = $this->key();
        $path = tempnam(sys_get_temp_dir(), 'candler-key-test-');
        file_put_contents($path, $pem);
        config(['candler.github.private_key' => null, 'candler.github.private_key_path' => $path]);

        try {
            $token = app(GitHubClient::class)->jwt();

            [$header, $claims, $signature] = explode('.', $token);
            $this->assertSame(1, openssl_verify($header.'.'.$claims, base64_decode(strtr($signature, '-_', '+/')), $public, OPENSSL_ALGO_SHA256));
        } finally {
            unlink($path);
        }
    }

    public function test_rejects_invalid_inline_key_instead_of_falling_back_to_a_file(): void
    {
        [$pem] = $this->key();
        $path = tempnam(sys_get_temp_dir(), 'candler-key-test-');
        file_put_contents($path, $pem);
        config(['candler.github.private_key' => 'invalid-inline-key', 'candler.github.private_key_path' => $path]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('GitHub App private key is invalid.');

        try {
            app(GitHubClient::class)->jwt();
        } finally {
            unlink($path);
        }
    }

    /** @return array{string, string} */
    private function key(): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);

        return [$pem, openssl_pkey_get_details($key)['key']];
    }
}
