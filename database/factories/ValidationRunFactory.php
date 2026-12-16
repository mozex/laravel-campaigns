<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Mozex\Campaigns\Models\ValidationRun;

/**
 * @extends Factory<ValidationRun>
 */
class ValidationRunFactory extends Factory
{
    protected $model = ValidationRun::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'by' => 'Agent token',
            'audience' => ['lists' => [], 'audience' => null, 'saved_filters' => null],
            'people' => 0,
            'cost' => 0,
            'max_id' => 0,
        ];
    }
}
