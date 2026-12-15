<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Mozex\Campaigns\Models\AddressRun;

/**
 * @extends Factory<AddressRun>
 */
class AddressRunFactory extends Factory
{
    protected $model = AddressRun::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'by_hand' => true,
            'scope' => AddressRun::EVERYONE,
            'addresses' => $this->faker->numberBetween(0, 5000),
            'domains' => $this->faker->numberBetween(0, 500),
            'domains_left' => 0,
            'canary_failed' => false,
            'started_at' => now()->subMinutes(5),
            'finished_at' => now(),
        ];
    }
}
