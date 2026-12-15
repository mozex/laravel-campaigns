<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Actions;

use Illuminate\Database\Eloquent\Collection;
use Mozex\Campaigns\Models\Domain;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Support\Stubs;

/**
 * Deletes the domains no subscriber's address is on any more: a family's
 * or a one-person company's domain names its person, so it must not outlive
 * their address here. The subscribers are looked up with plain reads, a
 * block at a time, never in the delete itself: MySQL would hold shared
 * locks on them and keep a sign-up at one of those domains waiting. Someone
 * signing up in between gets the domain's row back at the next check.
 *
 * Nothing is deleted while a subscriber no check has read has no domain in
 * its row yet (one from before the 1.1 migration), since its domain would
 * look like nobody's and lose what two days of lookups told.
 */
class PruneDomainsAction
{
    protected const CHUNK = 500;

    /**
     * Returns how many were deleted.
     */
    public function execute(): int
    {
        if (! Stubs::ran('1.1') || Subscriber::query()->whereNull('domain')->whereNull('address_rules')->exists()) {
            return 0;
        }

        $deleted = 0;

        Domain::query()->select(['id', 'domain'])->chunkById(static::CHUNK, function (Collection $domains) use (&$deleted): void {
            $used = Subscriber::query()->toBase()->distinct()->whereIn('domain', $domains->pluck('domain'))->pluck('domain')->flip();
            $gone = $domains->reject(fn (Domain $domain): bool => $used->has($domain->domain));

            if ($gone->isNotEmpty()) {
                $deleted += Domain::query()->whereKey($gone->modelKeys())->delete();
            }
        });

        return $deleted;
    }
}
