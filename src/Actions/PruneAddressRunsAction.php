<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Actions;

use Mozex\Campaigns\Models\AddressRun;
use Mozex\Campaigns\Support\Stubs;

/**
 * Forgets whom an address check was asked for once it can't run any more: a
 * request no scheduler took in a day goes, and a run that was killed, so
 * never cleared its audience (which may name people by id), loses it.
 */
class PruneAddressRunsAction
{
    public function execute(): void
    {
        if (! Stubs::ran('1.1')) {
            return;
        }

        AddressRun::query()->whereNull('started_at')->where('requested_at', '<', now()->subDay())->delete();
        AddressRun::query()->whereNotNull('audience')->where('started_at', '<', now()->subDay())->update(['audience' => null]);
    }
}
