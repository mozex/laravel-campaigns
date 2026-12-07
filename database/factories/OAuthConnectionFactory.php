<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Mozex\Campaigns\Models\OAuthClient;
use Mozex\Campaigns\Models\OAuthConnection;

/**
 * @extends Factory<OAuthConnection>
 */
class OAuthConnectionFactory extends Factory
{
    protected $model = OAuthConnection::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'client_id' => OAuthClient::factory(),
            'guard' => 'web',
            'user_type' => 'App\Models\User',
            'user_id' => (string) $this->faker->unique()->numberBetween(1, 1_000_000),
            'scope' => 'campaigns',
            'last_used_at' => null,
            'revoked_at' => null,
        ];
    }
}
