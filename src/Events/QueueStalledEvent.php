<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Events;

use Carbon\CarbonInterface;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * The oldest job on the campaigns queue has waited longer than
 * campaigns.alerts.queue_minutes, as when no worker runs the queue: double
 * opt-in emails, the sending service's feedback and campaign starts all
 * wait behind it, whether sending is on or off. Fired on every pump run
 * (each minute) while it lasts; a listener that alerts someone decides how
 * often.
 */
class QueueStalledEvent
{
    use Dispatchable;

    public function __construct(
        public string $connection,
        public string $queue,
        // An interface, since an app may make its dates immutable.
        public CarbonInterface $oldestJobAt,
    ) {}
}
