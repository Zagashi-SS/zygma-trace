<?php

declare(strict_types=1);

namespace Zygma\Trace\Database\Factories;

use Zygma\Trace\Models\Activity;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Activity>
 */
class ActivityFactory extends Factory
{
    protected $model = Activity::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => fake()->numberBetween(1, 100),
            'user_name' => fake()->name(),
            'event' => 'login',
            'ip' => fake()->ipv4(),
            'user_agent' => fake()->userAgent(),
            'session_hash' => hash('sha256', fake()->uuid()),
            'occurred_at' => now(),
        ];
    }
}
