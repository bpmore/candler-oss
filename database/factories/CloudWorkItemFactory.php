<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class CloudWorkItemFactory extends Factory
{
    public function definition(): array
    {
        return ['kind' => 'feed', 'identity' => hash('sha256', fake()->uuid()),
            'payload' => ['source' => 'kev', 'refresh' => false, 'force' => false], 'progress' => []];
    }
}
