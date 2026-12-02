<?php

namespace Tests\Feature\Security;

use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Http, Queue};
use Tests\TestCase;

class HttpBoundaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_private_pages_reject_browser_and_shared_cache_storage(): void
    {
        $owner = User::factory()->withTwoFactor()->create();
        $this->actingAs($owner);
        foreach (['dashboard', 'assets.index', 'findings.index', 'audit.index', 'alerts.index', 'github.index'] as $route) {
            $response = $this->get(route($route))->assertOk();
            self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            $response->assertHeader('Referrer-Policy', 'same-origin')
                ->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertHeader('X-Frame-Options', 'DENY');
            self::assertNull(app(TenantContext::class)->id());
        }
        $this->get('/settings/profile')->assertOk()->assertHeader('Referrer-Policy', 'same-origin');
    }

    public function test_forms_reject_missing_or_wrong_csrf_tokens_before_writing(): void
    {
        // Laravel normally skips CSRF during tests. Enable its real check for these requests.
        $this->app->bind(PreventRequestForgery::class, EnforcedRequestForgery::class);
        $owner = User::factory()->withTwoFactor()->create();
        $this->actingAs($owner)->withSession(['_token' => 'expected-session-token']);
        $url = route('assets.store');
        $data = ['name' => 'CSRF test', 'url' => 'https://example.com'];
        $this->post($url, $data)->assertStatus(419);
        $this->post($url, $data + ['_token' => 'wrong-token'])->assertStatus(419);
        self::assertSame(0, DB::table('assets')->count());
        $this->post($url, $data + ['_token' => 'expected-session-token'])->assertRedirect();
        self::assertSame(1, DB::table('assets')->count());
    }

    public function test_webhook_routes_require_provider_signatures_even_without_csrf(): void
    {
        Queue::fake();
        Http::preventStrayRequests();
        $this->app->bind(PreventRequestForgery::class, EnforcedRequestForgery::class);
        config(['candler.github.webhook_secret' => str_repeat('s', 40)]);
        $this->postJson('/api/webhooks/github', ['installation' => ['id' => 123]])->assertUnauthorized();
        self::assertSame(0, DB::table('github_webhooks')->count());
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_keyboard_skip_link_points_to_a_focusable_main_landmark(): void
    {
        $owner = User::factory()->withTwoFactor()->create();
        $html = $this->actingAs($owner)->get(route('dashboard'))->assertOk()->getContent();
        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);
        self::assertSame(1, $xpath->query('//a[@href="#main-content"]')->length);
        self::assertSame(1, $xpath->query('//*[@role="main" and @id="main-content" and @tabindex="-1"]')->length);
    }
}

class EnforcedRequestForgery extends PreventRequestForgery
{
    protected function runningUnitTests(): bool
    {
        return false;
    }
}
