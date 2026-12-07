<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Mozex\Campaigns\Enums\OAuthTokenKind;
use Mozex\Campaigns\Models\OAuthConnection;
use Mozex\Campaigns\Models\OAuthToken;

/**
 * @extends Factory<OAuthToken>
 */
class OAuthTokenFactory extends Factory
{
    protected $model = OAuthToken::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'connection_id' => OAuthConnection::factory(),
            'kind' => OAuthTokenKind::Access,
            'token_hash' => hash('sha256', $this->faker->unique()->uuid()),
            'expires_at' => now()->addHour()->startOfSecond(),
            'consumed_at' => null,
        ];
    }
}
