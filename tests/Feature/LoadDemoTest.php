<?php

namespace Tests\Feature;

use App\Models\Advisory;
use App\Models\Asset;
use App\Models\Finding;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class LoadDemoTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_loads_a_fictional_finding_without_provider_access(): void
    {
        $this->app->instance('env', 'local');
        Http::preventStrayRequests();
        Queue::fake();

        $password = bin2hex(random_bytes(16));
        $this->artisan('candler:demo')
            ->expectsQuestion('Choose a password for demo@example.test', $password)
            ->expectsQuestion('Confirm your demo password', $password)
            ->assertSuccessful();

        $owner = User::where('email', 'demo@example.test')->firstOrFail();
        $this->assertTrue($owner->hasVerifiedEmail());
        $this->assertNull($owner->two_factor_secret);
        $this->assertSame(1, Advisory::count());

        app(TenantContext::class)->run($owner->current_team_id, function () {
            $this->assertSame('https://sample.example.test', Asset::sole()->url);
            $this->assertSame('open', Finding::sole()->status);
        });
        Http::assertNothingSent();

        $this->artisan('candler:demo')->assertFailed();
        $this->assertSame(1, User::count());
    }

    public function test_demo_refuses_outside_local_environment(): void
    {
        $this->artisan('candler:demo')->assertFailed();
        $this->assertSame(0, User::count());
    }
}
