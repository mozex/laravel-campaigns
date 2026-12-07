<?php

declare(strict_types=1);

use Mozex\Campaigns\Support\CampaignsQueue;

it('names a failover connection and the first connection whose retry_after it reads', function (): void {
    config([
        'campaigns.queue.connection' => 'failover',
        'queue.connections.failover' => ['driver' => 'failover', 'connections' => ['redis', 'database']],
        'queue.connections.redis' => ['driver' => 'redis', 'retry_after' => 90],
        'queue.connections.database' => ['driver' => 'database', 'retry_after' => 400],
    ]);

    expect(CampaignsQueue::through())->toBe('redis')
        ->and(CampaignsQueue::retryAfter())->toBe(90)
        ->and(CampaignsQueue::note())->toContain('The campaigns queue\'s connection (failover, through redis) hands a job to another worker after 90 seconds');

    config(['campaigns.queue.connection' => 'redis']);

    expect(CampaignsQueue::through())->toBe('redis')
        ->and(CampaignsQueue::note())->toContain('The campaigns queue\'s connection (redis) hands');
});
