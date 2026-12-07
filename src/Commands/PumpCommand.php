<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Commands;

use Illuminate\Console\Command;
use Mozex\Campaigns\Actions\PumpCampaignsAction;

class PumpCommand extends Command
{
    protected $signature = 'campaigns:pump';

    protected $description = 'Start scheduled campaigns and hand each sending campaign\'s next messages to the queue, at its pace';

    public function handle(PumpCampaignsAction $pump): int
    {
        $result = $pump->execute();

        if ($result->queueStalledSince !== null) {
            $this->warn('The oldest job on the campaigns queue has waited since '.$result->queueStalledSince->format('Y-m-d H:i T').': check that a worker runs that queue.');
        }

        if (! $result->enabled) {
            $this->info('Sending is switched off (campaigns.enabled), so no campaign was started or sent.');

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'Started %d scheduled, handed back %d lost starts, queued %d messages for %d campaigns, %d stalled, %d completed.',
            count($result->started),
            count($result->handedBack),
            array_sum($result->claimed),
            count($result->claimed),
            count($result->stalled),
            count($result->completed),
        ));

        return self::SUCCESS;
    }
}
