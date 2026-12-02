<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;

class FeedRateLimited extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public ?int $timeout = null;

    public ?int $tries = null;

    public ?int $maxExceptions = null;

    public function __construct(public string $source, public string $retryAt)
    {
        if (config('cloud-trial.job_admission_enabled')) {
            $this->timeout = 60;
            $this->tries = 1;
            $this->maxExceptions = 1;
        }
    }

    public function build(): static
    {
        return $this->subject('Candler operator: feed rate limit')->text('mail.feed-rate-limited');
    }
}
