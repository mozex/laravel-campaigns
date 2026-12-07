<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Actions;

use Mozex\Campaigns\Campaigns;
use Mozex\Campaigns\Models\KeptConsent;
use Throwable;

/**
 * Deletes the sign-up contexts kept for records that are gone, for each
 * list source configured (KeptConsent::forgetOrphans()). An app that prunes
 * unconfirmed accounts in bulk fires no model event, and the kept IP and
 * browser must not outlive the account. A source that can't be resolved is
 * reported and skipped; one no longer configured keeps its rows, since
 * nothing says which model they belonged to.
 */
class PruneKeptConsentsAction
{
    public function __construct(protected Campaigns $campaigns) {}

    /**
     * Returns how many were deleted.
     */
    public function execute(): int
    {
        $deleted = 0;

        /** @var array<string, mixed> $sources */
        $sources = (array) config('campaigns.list_sources', []);

        foreach (array_keys($sources) as $key) {
            try {
                $deleted += KeptConsent::forgetOrphans($this->campaigns->listSource((string) $key)->query()->getModel(), (string) $key);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $deleted;
    }
}
