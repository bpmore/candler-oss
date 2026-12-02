<?php

namespace App\Feeds;

use Carbon\CarbonImmutable;

class FeedRefused extends \RuntimeException
{
    public function __construct(string $message, public ?CarbonImmutable $retryAt = null, public bool $rateLimited = false)
    {
        parent::__construct($message);
    }
}
