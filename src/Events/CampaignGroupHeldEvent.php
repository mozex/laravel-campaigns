<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Mozex\Campaigns\Models\Campaign;

/**
 * A running campaign held the rest of a risk group that bounced well above
 * its estimate (Actions\HoldGroupsAction): `held` emails to it wait until
 * someone releases the group, while the campaign keeps sending to everyone
 * else. Fired once the hold commits.
 */
class CampaignGroupHeldEvent
{
    use Dispatchable;

    public function __construct(
        public Campaign $campaign,
        public string $group,
        public int $held,
        public string $reason,
    ) {}
}
