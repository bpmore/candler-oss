<?php

namespace App\Events;

final readonly class KevCatalogChanged
{
    public function __construct(public int $syncId, public array $added, public array $removed, public bool $durable = false) {}
}
