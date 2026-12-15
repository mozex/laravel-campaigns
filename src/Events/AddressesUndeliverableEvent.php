<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Mozex\Campaigns\Models\AddressRun;

/**
 * A run of the address check found far more people than usual whom no mail
 * can reach (over 100, and over 1% of everyone not opted out, blocked or
 * sunset), fired once it ends, an error ending it included. Campaigns leave
 * them out unless the app's setting says otherwise, so a resolver answering
 * wrongly must be seen at once.
 */
class AddressesUndeliverableEvent
{
    use Dispatchable;

    /**
     * @param  int  $people  how many the run made undeliverable
     * @param  array<string, int>  $reasons  them by why, the most first: the address check that failed the address, or why its domain takes no mail
     * @param  int  $among  everyone not opted out, blocked or sunset
     */
    public function __construct(
        public AddressRun $run,
        public int $people,
        public array $reasons,
        public int $among,
    ) {}
}
