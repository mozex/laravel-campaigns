<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Actions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Mozex\Campaigns\Models\KeptConsent;
use Throwable;

/**
 * Deletes the sign-up contexts kept for records that are gone
 * (KeptConsent::forgetOrphans()), for every model they were kept for,
 * whichever list they wait on, its source still configured or not: an app
 * that prunes unconfirmed accounts in bulk fires no model event, and the
 * kept IP and browser must not outlive the account. A soft-deleted record
 * keeps its context here, since it can come back; the sync command's orphan
 * pass, run by a person, drops it with the subscriber. A type that names no
 * model any more is skipped, its rows left; a failure is reported.
 */
class PruneKeptConsentsAction
{
    /**
     * Returns how many were deleted.
     */
    public function execute(): int
    {
        $deleted = 0;

        foreach (KeptConsent::query()->distinct()->pluck('subscribable_type') as $type) {
            try {
                $class = Relation::getMorphedModel((string) $type) ?? (string) $type;

                if (! is_subclass_of($class, Model::class)) {
                    continue;
                }

                $deleted += KeptConsent::forgetOrphans(new $class, trashedAreGone: false);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $deleted;
    }
}
