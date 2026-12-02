<?php

namespace Tests\Feature;

use App\Mail\FeedRateLimited;
use App\Models\TeamInvitation;
use App\Notifications\QueuedResetPassword;
use App\Notifications\QueuedVerifyEmail;
use App\Notifications\Teams\TeamInvitation as InvitationNotification;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\DatabaseQueue;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Tests\TestCase;

class CloudSimpleMessageBudgetTest extends TestCase
{
    use RefreshDatabase;

    private function messages(): array
    {
        return [new QueuedResetPassword('disposable-token'), new QueuedVerifyEmail,
            new InvitationNotification(TeamInvitation::factory()->create()), new FeedRateLimited('wordfence', '2026-11-02T00:00:00Z')];
    }

    private function wrapper(object $message): SendQueuedNotifications|SendQueuedMailable
    {
        return $message instanceof FeedRateLimited
            ? new SendQueuedMailable($message) : new SendQueuedNotifications([], $message, ['mail']);
    }

    public function test_disabled_constructor_preserves_all_legacy_wrapper_defaults(): void
    {
        config(['cloud-trial.job_admission_enabled' => false]);
        foreach ($this->messages() as $message) {
            $job = $this->wrapper($message);
            $this->assertNull($job->timeout);
            $this->assertNull($job->tries);
            $this->assertNull($job->maxExceptions);
            $this->assertNull($job->retryUntil());
            $this->assertFalse(method_exists($message, 'retryUntil'));
        }
    }

    public function test_opted_in_exact_messages_capture_one_attempt_and_sixty_second_budget(): void
    {
        config(['cloud-trial.job_admission_enabled' => true]);
        $messages = $this->messages();
        config(['cloud-trial.job_admission_enabled' => false]);
        foreach ($messages as $message) {
            $job = $this->wrapper($message);
            $this->assertSame(60, $job->timeout);
            $this->assertSame(1, $job->tries);
            $this->assertSame(1, $job->maxExceptions);
            $queue = new class(new SQLiteConnection(new \PDO('sqlite::memory:')), 'jobs') extends DatabaseQueue
            {
                public function fixturePayload(object $job): string
                {
                    return $this->createPayload($job, 'candler-cloud');
                }
            };
            $queue->setContainer($this->app);
            $payload = json_decode($queue->fixturePayload($job), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame(60, $payload['timeout']);
            $this->assertSame(1, $payload['maxTries']);
            $this->assertSame(1, $payload['maxExceptions']);
            $this->assertNull($payload['retryUntil']);
            $this->assertStringNotContainsString('disposable-token', $payload['data']['command']);
            $this->assertNull($job->retryUntil());
            $this->assertInstanceOf(ShouldBeEncrypted::class, $message);
            $this->assertSame(60, $this->wrapper(unserialize(serialize($message)))->timeout);
        }
        $this->assertSame('disposable-token', $messages[0]->token);
        $this->assertSame(['mail'], $messages[0]->via(new \stdClass));
        $this->assertSame(['mail'], $messages[1]->via(new \stdClass));
        $this->assertSame(['mail'], $messages[2]->via(new \stdClass));
        $this->assertSame('wordfence', $messages[3]->source);
        $this->assertSame('2026-11-02T00:00:00Z', $messages[3]->retryAt);
    }

    public function test_old_serialized_objects_do_not_acquire_new_retry_or_timeout_on_wake(): void
    {
        config(['cloud-trial.job_admission_enabled' => false]);
        $messages = $this->messages();
        foreach ($messages as $message) {
            unset($message->timeout, $message->tries, $message->maxExceptions);
            $oldWire = serialize($message);
            config(['cloud-trial.job_admission_enabled' => true]);
            $job = $this->wrapper(unserialize($oldWire));
            $this->assertNull($job->timeout);
            $this->assertNull($job->tries);
            $this->assertNull($job->maxExceptions);
            $this->assertNull($job->retryUntil());
        }
    }

    public function test_smtp_transport_constructs_without_network_with_a_bounded_stream_timeout(): void
    {
        config(['mail.mailers.smtp.url' => null, 'mail.mailers.smtp.host' => 'smtp.example.test',
            'mail.mailers.smtp.port' => 465, 'mail.mailers.smtp.scheme' => 'smtps',
            'mail.mailers.smtp.username' => 'disposable', 'mail.mailers.smtp.password' => 'disposable']);
        $this->assertSame(30, config('mail.mailers.smtp.timeout'));
        $transport = app('mail.manager')->mailer('smtp')->getSymfonyTransport();
        $this->assertInstanceOf(EsmtpTransport::class, $transport);
        $this->assertSame(30.0, $transport->getStream()->getTimeout());
        $this->assertTrue($transport->getStream()->isTLS());
    }
}
