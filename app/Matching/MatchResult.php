<?php

declare(strict_types=1);

namespace App\Matching;

final readonly class MatchResult
{
    public function __construct(
        public string $status,
        public array $matches = [],
        public array $decisions = [],
        public array $errors = [],
    ) {}
}
