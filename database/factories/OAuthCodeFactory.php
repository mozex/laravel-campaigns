<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Mozex\Campaigns\Models\OAuthClient;
use Mozex\Campaigns\Models\OAuthCode;

/**
 * @extends Factory<OAuthCode>
 */
class OAuthCodeFactory extends Factory
{
    protected $model = OAuthCode::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code_hash' => hash('sha256', $this->faker->unique()->uuid()),
            'client_id' => OAuthClient::factory(),
            'guard' => 'web',
            'user_type' => 'App\Models\User',
            'user_id' => (string) $this->faker->numberBetween(1, 1_000_000),
            'redirect_uri' => 'https://chat.example.com/oauth/callback',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $this->faker->uuid(), true)), '+/', '-_'), '='),
            'resource' => 'https://app.example.com/mcp/campaigns',
            'scope' => 'campaigns',
            'expires_at' => now()->addMinutes(5)->startOfSecond(),
            'used_at' => null,
            'connection_id' => null,
        ];
    }
}
