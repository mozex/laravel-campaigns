<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Mozex\Campaigns\Enums\ConsentBasis;
use Mozex\Campaigns\Models\KeptConsent;

/**
 * @extends Factory<KeptConsent>
 */
class KeptConsentFactory extends Factory
{
    protected $model = KeptConsent::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'subscribable_type' => 'users',
            'subscribable_id' => fake()->unique()->numberBetween(1, 1_000_000),
            'list_key' => 'accounts',
            'source' => 'registration',
            'basis' => ConsentBasis::SoftOptIn,
            'notice_version' => null,
            'ip_address' => null,
            'user_agent' => null,
            'meta' => null,
            'created_at' => now(),
        ];
    }
}
