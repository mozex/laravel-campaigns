<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\CampaignPause;

/**
 * @extends Factory<CampaignPause>
 */
class CampaignPauseFactory extends Factory
{
    protected $model = CampaignPause::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'campaign_id' => Campaign::factory(),
            'paused_at' => now()->startOfSecond(),
            'reason' => $this->faker->sentence(),
            'automatic' => false,
            'paused_by' => $this->faker->name(),
            'resumed_at' => null,
            'resumed_by' => null,
        ];
    }
}
