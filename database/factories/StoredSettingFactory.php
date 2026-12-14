<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Mozex\Campaigns\Models\StoredSetting;

/**
 * @extends Factory<StoredSetting>
 */
class StoredSettingFactory extends Factory
{
    protected $model = StoredSetting::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'key' => 'pace.first_day',
            'value' => ['value' => $this->faker->numberBetween(1, 1000)],
            'version' => 1,
            'changed_by' => $this->faker->name(),
        ];
    }
}
