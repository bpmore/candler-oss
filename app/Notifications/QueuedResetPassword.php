<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;

class QueuedResetPassword extends ResetPassword implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public ?int $timeout = null;

    public ?int $tries = null;

    public ?int $maxExceptions = null;

    public function __construct(#[\SensitiveParameter] $token)
    {
        parent::__construct($token);

        if (config('cloud-trial.job_admission_enabled')) {
            $this->timeout = 60;
            $this->tries = 1;
            $this->maxExceptions = 1;
        }
    }
}
