<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Mozex\Campaigns\Models\TestAddress;

/**
 * @extends Factory<TestAddress>
 */
class TestAddressFactory extends Factory
{
    protected $model = TestAddress::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'email' => mb_strtolower($this->faker->unique()->safeEmail()),
            'added_by' => $this->faker->name(),
        ];
    }
}
