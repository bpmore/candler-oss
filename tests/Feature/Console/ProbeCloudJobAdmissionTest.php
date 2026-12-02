<?php

namespace Tests\Feature\Console;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class ProbeCloudJobAdmissionTest extends TestCase
{
    public function test_disabled_command_outputs_only_safe_state_and_fails_without_waiting(): void
    {
        config(['cloud-admission-fixture.enabled' => false]);
        Sleep::fake();
        Http::preventStrayRequests();

        $this->artisan('candler:probe-cloud-admission', ['--mode' => 'extension', '--run-id' => 'disabled-command-001'])
            ->expectsOutputToContain('"phase":"disabled"')->assertFailed();

        Sleep::assertNeverSlept();
        Http::assertNothingSent();
    }

    public function test_command_rejects_invalid_options_before_any_work(): void
    {
        config(['cloud-admission-fixture.enabled' => true]);
        Sleep::fake();
        Http::preventStrayRequests();

        $this->artisan('candler:probe-cloud-admission', ['--mode' => 'other', '--run-id' => 'valid-command-001'])
            ->expectsOutputToContain('"phase":"invalid_options"')->assertFailed();

        Sleep::assertNeverSlept();
        Http::assertNothingSent();
    }
}
