<?php

namespace App\Events;

final readonly class WordPressAdvisoriesChanged
{
    public function __construct(public int $syncId, public bool $durable = false) {}
}
