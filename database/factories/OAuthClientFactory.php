<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Mozex\Campaigns\Models\OAuthClient;

/**
 * @extends Factory<OAuthClient>
 */
class OAuthClientFactory extends Factory
{
    protected $model = OAuthClient::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'client_key' => Str::random(40),
            'registration_hash' => hash('sha256', $this->faker->unique()->uuid()),
            'name' => $this->faker->company(),
            'redirect_uris' => ['https://chat.example.com/oauth/callback'],
            'document_url' => null,
            'first_connected_at' => null,
        ];
    }

    /**
     * A client known by its metadata document at $url.
     */
    public function document(string $url = 'https://chat.example.com/oauth/client.json'): static
    {
        return $this->state([
            'client_key' => hash('sha256', $url),
            'registration_hash' => null,
            'document_url' => $url,
        ]);
    }
}
