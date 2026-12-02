<?php

namespace App\Dependabot;

use App\GitHub\GitHubClient;
use RuntimeException;

/** Queued callers only. Never follows a provider URL with a credential. */
class DependabotClient extends GitHubClient
{
    public function token(int $installation, int $repository): string
    {
        if (! config('candler.dependabot.enabled') || $installation < 1 || $repository < 1) {
            throw new RuntimeException('Dependabot preview is unavailable.');
        }
        $data = $this->request('POST', "/app/installations/$installation/access_tokens", $this->jwt(), [
            'permissions' => ['vulnerability_alerts' => 'read', 'metadata' => 'read'], 'repository_ids' => [$repository],
        ])->json();
        if (! is_string($data['token'] ?? null) || $data['token'] === '') {
            throw new RuntimeException('Dependabot access was not granted.');
        }

        return $data['token'];
    }

    public function alerts(string $repository, string $token): array
    {
        if (! preg_match('~^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$~D', $repository)) {
            throw new RuntimeException('Invalid repository identity.');
        }
        $path = '/repos/'.$repository.'/dependabot/alerts';
        $base = ['state' => 'open,fixed,dismissed,auto_dismissed', 'sort' => 'updated', 'direction' => 'asc', 'per_page' => 100];
        $query = $base;
        $seen = [];
        $all = [];
        $bytes = 0;
        $deadline = microtime(true) + 480;
        for ($page = 0; $page < 100; $page++) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Dependabot import deadline reached.');
            }
            $key = json_encode($query, JSON_THROW_ON_ERROR);
            if (isset($seen[$key])) {
                throw new RuntimeException('Dependabot pagination repeated.');
            }
            $seen[$key] = true;
            $response = $this->request('GET', $path, $token, $query);
            $bytes += strlen($response->body());
            if ($bytes > 16 * 1024 * 1024 || strlen($response->body()) > 2 * 1024 * 1024) {
                throw new RuntimeException('Dependabot response exceeds preview limits.');
            }
            $rows = $response->json();
            if (! is_array($rows) || ! array_is_list($rows)) {
                throw new RuntimeException('Invalid Dependabot alert list.');
            }
            array_push($all, ...$rows);
            if (count($all) > 10000) {
                throw new RuntimeException('Dependabot list exceeds preview limits.');
            }
            $link = $response->header('Link') ?? '';
            if (! preg_match('/<([^>]+)>;\s*rel="next"/', $link, $match)) {
                if (str_contains($link, 'next')) {
                    throw new RuntimeException('Invalid Dependabot pagination.');
                }

                return $all;
            }
            $url = parse_url($match[1]);
            if (! $url || ($url['scheme'] ?? '') !== 'https' || ($url['host'] ?? '') !== 'api.github.com' || ($url['path'] ?? '') !== $path
                || isset($url['user']) || isset($url['pass']) || isset($url['port']) || isset($url['fragment'])) {
                throw new RuntimeException('Invalid Dependabot pagination destination.');
            }
            parse_str($url['query'] ?? '', $next);
            foreach ($next as $name => $value) {
                if (! in_array($name, ['state', 'sort', 'direction', 'per_page', 'page', 'after', 'before'], true) || ! is_string($value) || strlen($value) > 2048) {
                    throw new RuntimeException('Invalid Dependabot pagination parameters.');
                }
                if (isset($base[$name]) && (string) $base[$name] !== $value) {
                    throw new RuntimeException('Dependabot pagination changed filters.');
                }
            }
            if (! isset($next['page']) && ! isset($next['after']) && ! isset($next['before'])) {
                throw new RuntimeException('Dependabot pagination has no cursor.');
            }
            $query = $next + $base;
        }
        throw new RuntimeException('Dependabot pagination limit reached.');
    }

    /** One bounded page for durable callers. Tokens and provider URLs never become checkpoints.
     * @return array{body:string,bytes:int,next:array|null}
     */
    public function page(string $repository, string $token, array $query = []): array
    {
        if (! preg_match('~^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$~D', $repository)) {
            throw new RuntimeException('Invalid repository identity.');
        }
        $path = '/repos/'.$repository.'/dependabot/alerts';
        $base = ['state' => 'open,fixed,dismissed,auto_dismissed', 'sort' => 'updated', 'direction' => 'asc', 'per_page' => 100];
        $this->assertCursor($query, $base);
        $response = $this->request('GET', $path, $token, $query + $base);
        $body = $response->body();
        if (strlen($body) > 2 * 1024 * 1024) {
            throw new RuntimeException('Dependabot response exceeds preview limits.');
        }
        $link = $response->header('Link') ?? '';
        $next = null;
        if (preg_match('/<([^>]+)>;\s*rel="next"/', $link, $match)) {
            $url = parse_url($match[1]);
            if (! $url || ($url['scheme'] ?? '') !== 'https' || ($url['host'] ?? '') !== 'api.github.com'
                || ($url['path'] ?? '') !== $path || isset($url['user']) || isset($url['pass'])
                || isset($url['port']) || isset($url['fragment'])) {
                throw new RuntimeException('Invalid Dependabot pagination destination.');
            }
            parse_str($url['query'] ?? '', $next);
            $this->assertCursor($next, $base);
            if (! isset($next['page']) && ! isset($next['after']) && ! isset($next['before'])) {
                throw new RuntimeException('Dependabot pagination has no cursor.');
            }
            $next += $base;
        } elseif (str_contains($link, 'next')) {
            throw new RuntimeException('Invalid Dependabot pagination.');
        }

        return ['body' => $body, 'bytes' => strlen($body), 'next' => $next];
    }

    private function assertCursor(array $query, array $base): void
    {
        foreach ($query as $name => $value) {
            if (! in_array($name, ['state', 'sort', 'direction', 'per_page', 'page', 'after', 'before'], true)
                || (! is_string($value) && ! is_int($value)) || strlen((string) $value) > 2048
                || (isset($base[$name]) && (string) $base[$name] !== (string) $value)) {
                throw new RuntimeException('Invalid Dependabot pagination parameters.');
            }
        }
    }
}
