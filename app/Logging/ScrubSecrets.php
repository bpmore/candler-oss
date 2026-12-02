<?php

namespace App\Logging;

use Illuminate\Log\Logger;

class ScrubSecrets
{
    public function __invoke(Logger $logger): void
    {
        $logger->pushProcessor(new RedactSecrets(self::knownSecrets()));
    }

    public static function knownSecrets(): array
    {
        return [
            config('mail.mailers.smtp.password'), config('services.resend.key'),
            config('app.key'), config('candler.wordfence_api_key'), config('candler.wordfence_webhook_secret'),
            config('candler.github.client_secret'), config('candler.github.webhook_secret'),
        ];
    }
}
