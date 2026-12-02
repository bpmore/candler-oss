<?php

namespace Tests\Feature;

use App\Actions\CloudJobAdmission;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class CloudJobAdmissionTest extends TestCase
{
    private const URL = 'https://candler-production-test.laravel.cloud';

    protected function setUp(): void
    {
        parent::setUp();
        config(['cloud-trial.job_admission_enabled' => true,
            'cloud-trial.cloud_url' => self::URL,
            'cloud-trial.scope' => 'candler:test-environment:reviewed-deployment',
            'cloud-trial.sleep_seconds' => 60, 'cloud-trial.safety_seconds' => 20,
            'cloud-trial.maximum_job_seconds' => 30, 'app.key' => 'base64:'.base64_encode(str_repeat('a', 32))]);
    }

    public function test_disabled_endpoint_is_absent_and_invalid_auth_cannot_consume_nonce(): void
    {
        $this->freezeTime();
        $challenge = $this->challenge();
        config(['cloud-trial.job_admission_enabled' => false]);
        $this->postJson(self::URL.'/api/cloud-job-admission', $challenge)->assertNotFound();
        config(['cloud-trial.job_admission_enabled' => true]);
        $this->postJson(self::URL.'/api/cloud-job-admission', $challenge)->assertUnauthorized();
        $this->postJson(self::URL.'/api/cloud-job-admission', $challenge, $this->headers($challenge))->assertOk();
    }

    public function test_valid_proof_is_private_direction_bound_and_not_replayable(): void
    {
        $this->freezeTime();
        $challenge = $this->challenge();
        $response = $this->postJson(self::URL.'/api/cloud-job-admission', $challenge, $this->headers($challenge))
            ->assertOk()->assertHeader('Cache-Control', 'max-age=0, no-store, private')
            ->assertJsonPath('challenge', $challenge);
        $this->assertNotSame(app(CloudJobAdmission::class)->signature($challenge, 'request'), $response->json('proof'));
        $this->postJson(self::URL.'/api/cloud-job-admission', $challenge, $this->headers($challenge))->assertConflict();
    }

    public function test_host_scope_time_nonce_and_job_budget_must_match(): void
    {
        $this->freezeTime();
        $challenge = $this->challenge();
        $this->postJson('https://another-production-test.laravel.cloud/api/cloud-job-admission', $challenge, $this->headers($challenge))->assertNotFound();
        foreach ([['scope', 'another:test-environment'], ['timestamp', now()->subSeconds(31)->timestamp],
            ['timestamp', now()->addSeconds(6)->timestamp], ['nonce', 'short'], ['job_seconds', 31],
            ['job_seconds', 0], ['job_seconds', '20']] as [$field, $value]) {
            $tampered = array_replace($challenge, [$field => $value]);
            $this->postJson(self::URL.'/api/cloud-job-admission', $tampered, $this->headers($challenge))->assertUnauthorized();
        }
        $this->postJson(self::URL.'/api/cloud-job-admission', [], $this->headers($challenge))->assertUnauthorized();
    }

    public function test_client_proof_subtracts_ingress_time_before_admitting_work(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        $times = [100.0, 105.0];
        $admission = new CloudJobAdmission(function () use (&$times): float { return array_shift($times); });
        Http::fake([self::URL.'/api/cloud-job-admission' => function (Request $request) use ($admission) {
            $challenge = $request->data();
            return Http::response(['challenge' => $challenge, 'proof' => $admission->signature($challenge, 'response')]);
        }]);
        $this->assertSame(140.0, $admission->deadline(30));
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->hasHeader('Authorization') && $request->url() === self::URL.'/api/cloud-job-admission');
    }

    public function test_slow_ingress_cannot_create_a_fresh_deadline_after_the_reply(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        $times = [100.0, 111.0];
        $admission = new CloudJobAdmission(function () use (&$times): float { return array_shift($times); });
        Http::fake([self::URL.'/api/cloud-job-admission' => function (Request $request) use ($admission) {
            $challenge = $request->data();
            return Http::response(['challenge' => $challenge, 'proof' => $admission->signature($challenge, 'response')]);
        }]);
        $this->expectExceptionMessage('Too little confirmed awake time remains for this job.');
        $admission->deadline(30);
    }

    public function test_fresh_ingress_cannot_extend_an_existing_burst_deadline(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        $times = [100.0, 101.0];
        $admission = new CloudJobAdmission(function () use (&$times): float { return array_shift($times); });
        Http::fake([self::URL.'/api/cloud-job-admission' => function (Request $request) use ($admission) {
            $challenge = $request->data();

            return Http::response(['challenge' => $challenge, 'proof' => $admission->signature($challenge, 'response')]);
        }]);

        $this->assertSame(125.0, $admission->deadline(20, 125.0));
        Http::assertSentCount(1);
    }

    public function test_expired_or_nonfinite_burst_deadlines_do_not_send_ingress(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        Http::fake();
        $admission = new CloudJobAdmission(fn (): float => 100.0);

        foreach ([120.0, INF, NAN] as $deadline) {
            try {
                $admission->deadline(20, $deadline);
                $this->fail('Unsafe burst deadline admitted work.');
            } catch (RuntimeException $error) {
                $this->assertContains($error->getMessage(), ['Invalid Cloud burst deadline.',
                    'Too little confirmed awake time remains for this job.']);
            }
        }
        Http::assertNothingSent();
    }

    public function test_redirect_wrong_proof_and_connection_failure_never_admit_work(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        foreach ([Http::response([], 302, ['Location' => 'https://attacker.test']),
            Http::response(['challenge' => $this->challenge(), 'proof' => str_repeat('0', 64)]),
            Http::failedConnection()] as $result) {
            Http::fake([self::URL.'/api/cloud-job-admission' => $result]);
            try {
                (new CloudJobAdmission)->deadline(20);
                $this->fail('An unverified ingress response admitted a job.');
            } catch (RuntimeException $error) {
                $this->assertSame('Cloud did not confirm awake time.', $error->getMessage());
            }
        }
    }

    public function test_bad_destination_or_time_budget_causes_no_outbound_request(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        foreach (['http://candler-production-test.laravel.cloud', self::URL.'/',
            self::URL.'@attacker.test', 'https://127.0.0.1', self::URL.':443', self::URL.'/path'] as $url) {
            config(['cloud-trial.cloud_url' => $url]);
            try {
                (new CloudJobAdmission)->deadline(20);
                $this->fail('An unsafe destination was accepted.');
            } catch (RuntimeException $error) {
                $this->assertSame('Cloud job admission is not configured.', $error->getMessage());
            }
        }
        config(['cloud-trial.cloud_url' => self::URL, 'cloud-trial.maximum_job_seconds' => 40]);
        $this->expectExceptionMessage('Cloud job admission has an unsafe time budget.');
        try {
            (new CloudJobAdmission)->deadline(20);
        } finally {
            Http::assertNothingSent();
        }
    }

    private function challenge(): array
    {
        return ['scope' => config('cloud-trial.scope'), 'timestamp' => now()->timestamp,
            'nonce' => str_repeat('n', 32), 'job_seconds' => 20];
    }

    private function headers(array $challenge): array
    {
        return ['Authorization' => 'Bearer '.app(CloudJobAdmission::class)->signature($challenge, 'request')];
    }
}
