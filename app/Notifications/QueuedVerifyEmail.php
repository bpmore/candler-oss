<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;

class QueuedVerifyEmail extends VerifyEmail implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public ?int $timeout = null;

    public ?int $tries = null;

    public ?int $maxExceptions = null;

    public function __construct()
    {
        if (config('cloud-trial.job_admission_enabled')) {
            $this->timeout = 60;
            $this->tries = 1;
            $this->maxExceptions = 1;
        }
    }
}
