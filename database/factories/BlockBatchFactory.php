<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Mozex\Campaigns\Models\BlockBatch;

/**
 * @extends Factory<BlockBatch>
 */
class BlockBatchFactory extends Factory
{
    protected $model = BlockBatch::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'by' => 'Agent token',
            'audience' => ['lists' => [], 'audience' => ['filters' => ['verdicts' => ['undeliverable']]], 'saved_filters' => null],
            'people' => 0,
            'max_id' => 0,
        ];
    }
}
