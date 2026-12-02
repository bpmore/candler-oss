<?php

declare(strict_types=1);

namespace App\GitHub;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** All callers run in queued jobs. Tokens live only in job memory. */
class GitHubClient
{
    public function jwt(): string
    {
        $pem = config('candler.github.private_key');
        if (! is_string($pem) || trim($pem) === '') {
            $path = config('candler.github.private_key_path');
            if (! is_string($path) || ! is_file($path) || ! is_readable($path)) {
                throw new RuntimeException('GitHub App private key file is not configured or readable.');
            }
            $pem = file_get_contents($path);
        }
        $key = openssl_pkey_get_private($pem);
        if (! $key) {
            throw new RuntimeException('GitHub App private key is invalid.');
        }
        $header = $this->base64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $claims = $this->base64(json_encode(['iat' => time() - 60, 'exp' => time() + 540, 'iss' => (string) config('candler.github.client_id')], JSON_THROW_ON_ERROR));
        if (! openssl_sign($header.'.'.$claims, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('GitHub App request could not be signed.');
        }

        return $header.'.'.$claims.'.'.$this->base64($signature);
    }

    public function app(): array
    {
        $app = $this->get('/app', $this->jwt());
        if ((string) ($app['id'] ?? '') !== (string) config('candler.github.app_id') || ! is_string($app['slug'] ?? null)
            || ! preg_match('/^[a-z0-9-]+$/D', $app['slug'])) {
            throw new RuntimeException('GitHub App identity is inconsistent.');
        }
        $this->permissions($app['permissions'] ?? []);

        return $app;
    }

    /** Same configured address in HTTP requests and queue workers. Never infer it from the current request host. */
    public function callbackUrl(): string
    {
        return rtrim(config('app.url'), '/').route('github.callback', absolute: false);
    }

    public function userToken(string $code, string $verifier): string
    {
        try {
            $response = Http::acceptJson()->asForm()->connectTimeout(10)->timeout(30)->withOptions(['allow_redirects' => false])
                ->post('https://github.com/login/oauth/access_token', [
                    'client_id' => config('candler.github.client_id'), 'client_secret' => config('candler.github.client_secret'),
                    'code' => $code, 'code_verifier' => $verifier, 'redirect_uri' => $this->callbackUrl(),
                ]);
        } catch (ConnectionException) {
            throw new RuntimeException('GitHub authorization could not be reached. Start Connect GitHub again.');
        }
        $data = $response->json();
        if (! $response->successful() || ! is_string($data['access_token'] ?? null) || isset($data['error'])) {
            // Never include provider descriptions or response bodies: they may echo secrets.
            $message = match ($data['error'] ?? null) {
                'redirect_uri_mismatch' => 'GitHub rejected the return address. The App callback must match Candler’s configured address.',
                'incorrect_client_credentials' => 'GitHub rejected the client credentials. Check the client ID and client secret, then restart the worker.',
                'bad_verification_code' => 'GitHub rejected the approval code. It may have expired or already been used. Start Connect GitHub again.',
                default => 'GitHub authorization failed (HTTP '.$response->status().'). Start Connect GitHub again.',
            };
            throw new RuntimeException($message);
        }

        return $data['access_token'];
    }

    public function installationToken(int $installation, ?int $repository = null): string
    {
        $body = ['permissions' => ['contents' => 'read', 'metadata' => 'read']];
        if ($repository !== null) {
            $body['repository_ids'] = [$repository];
        }
        $response = $this->request('POST', "/app/installations/$installation/access_tokens", $this->jwt(), $body);
        $data = $response->json();
        if (! is_string($data['token'] ?? null)) {
            throw new RuntimeException('GitHub installation access was not granted.');
        }

        return $data['token'];
    }

    public function get(string $path, string $token, array $query = []): array
    {
        $data = $this->request('GET', $path, $token, $query)->json();
        if (! is_array($data)) {
            throw new RuntimeException('GitHub returned invalid data.');
        }

        return $data;
    }

    public function pages(string $path, string $token, string $key): array
    {
        $all = [];
        for ($page = 1; $page <= 1000; $page++) {
            $response = $this->request('GET', $path, $token, ['per_page' => 100, 'page' => $page]);
            $data = $response->json();
            if (! is_array($data[$key] ?? null) || ! array_is_list($data[$key])) {
                throw new RuntimeException('GitHub returned an invalid paged list.');
            }
            array_push($all, ...$data[$key]);
            if (! preg_match('/rel="next"/', $response->header('Link') ?? '')) {
                if (isset($data['total_count']) && count($all) !== $data['total_count']) {
                    throw new RuntimeException('GitHub list changed during import. Try connecting again.');
                }

                return $all;
            }
        }
        throw new RuntimeException('GitHub list exceeded supported limits.');
    }

    /** A fixed-host GET response can be checkpointed before page validation. */
    public function pageResponse(string $path, string $token, int $page): array
    {
        if ($page < 1 || $page > 1000 || ! preg_match('~^/user/installations(?:/[1-9][0-9]*/repositories)?$~D', $path)) {
            throw new RuntimeException('Invalid GitHub authorization page.');
        }
        $response = $this->request('GET', $path, $token, ['per_page' => 100, 'page' => $page]);

        return ['body' => $response->body(), 'next' => (bool) preg_match('/rel="next"/', $response->header('Link') ?? '')];
    }

    /** Read a root file from a single immutable commit, never a provider-supplied URL. */
    public function file(string $repo, string $sha, string $file, string $token): ?string
    {
        $path = '/repos/'.$repo.'/contents/'.$file;
        $response = $this->request('GET', $path, $token, ['ref' => $sha], allowMissing: true);
        if ($response->status() === 404) {
            return null;
        }
        $metadata = $response->json();
        if (($metadata['type'] ?? null) !== 'file' || ($metadata['path'] ?? null) !== $file || ! is_int($metadata['size'] ?? null)
            || $metadata['size'] > 10 * 1024 * 1024) {
            throw new RuntimeException($file.' is not a supported root file or exceeds 10 MB. Existing inventory was kept.');
        }
        if (($metadata['encoding'] ?? null) === 'base64' && is_string($metadata['content'] ?? null)) {
            $decoded = base64_decode(preg_replace('/\s+/', '', $metadata['content']), true);
            if ($decoded === false || strlen($decoded) !== $metadata['size']) {
                throw new RuntimeException('GitHub file encoding is invalid. Existing inventory was kept.');
            }

            return $decoded;
        }
        // GitHub omits inline content above 1 MB. Raw content still comes from the same API host/ref.
        $raw = $this->request('GET', $path, $token, ['ref' => $sha], raw: true)->body();
        if (strlen($raw) !== $metadata['size'] || strlen($raw) > 10 * 1024 * 1024) {
            throw new RuntimeException('GitHub file length is inconsistent. Existing inventory was kept.');
        }

        return $raw;
    }

    public function permissions(array $permissions): void
    {
        // Turning the preview off must not break V1 after an owner approved the optional App permission.
        // V1 tokens still request only contents/metadata; the separate preview token is feature-gated.
        $allowed = ['contents', 'metadata', 'vulnerability_alerts'];
        foreach ($permissions as $name => $level) {
            if (! in_array($name, $allowed, true) || $level !== 'read') {
                throw new RuntimeException('GitHub App permissions exceed the configured read-only scope.');
            }
        }
        if (($permissions['contents'] ?? null) !== 'read') {
            throw new RuntimeException('GitHub App needs repository Contents read permission.');
        }
    }

    protected function request(string $method, string $path, string $token, array $data = [], bool $allowMissing = false, bool $raw = false): Response
    {
        $request = Http::withToken($token)->withHeaders(['Accept' => $raw ? 'application/vnd.github.raw+json' : 'application/vnd.github+json', 'X-GitHub-Api-Version' => '2026-03-10'])
            ->connectTimeout(10)->timeout(45)->withOptions(['allow_redirects' => false]);
        try {
            $response = $method === 'POST' ? $request->post('https://api.github.com'.$path, $data) : $request->get('https://api.github.com'.$path, $data);
        } catch (ConnectionException) {
            throw new RuntimeException('GitHub could not be reached. Existing inventory was kept.');
        }
        if (! $response->successful() && ! ($allowMissing && $response->status() === 404)) {
            throw new GitHubApiException($response->status());
        }

        return $response;
    }

    private function base64(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
