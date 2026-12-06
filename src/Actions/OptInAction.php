<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Actions;

use Mozex\Campaigns\Campaigns;
use Mozex\Campaigns\Enums\ConsentAction;
use Mozex\Campaigns\Enums\ConsentBasis;
use Mozex\Campaigns\Models\ConsentRecord;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Support\ConsentContext;

/**
 * Clears an earlier opt-out. Only a deliberate act of the person may do so
 * (subscribing again, turning the switch on, confirming a double opt-in,
 * signing up with the box ticked), never a sync or an import. A block is
 * never cleared here. The act counts as the person's activity whether or not
 * they had opted out.
 */
class OptInAction
{
    /**
     * Returns false when the person hadn't opted out.
     *
     * @param  ?ConsentBasis  $basis  The basis to record, such as a sign-up's; otherwise the context's, or consent, since the person asked.
     */
    public function execute(Subscriber $subscriber, ConsentContext $context, ?ConsentBasis $basis = null): bool
    {
        return $subscriber->getConnection()->transaction(function () use ($subscriber, $context, $basis): bool {
            // The person's own act is activity, as recordActivity() records
            // it: someone who just subscribed or confirmed is never left
            // sunset by an old first email, an imported one included.
            app(Campaigns::class)->recordActivity($subscriber);

            $changed = Subscriber::query()
                ->whereKey($subscriber->id)
                ->whereNotNull('opted_out_at')
                ->update(['opted_out_at' => null, 'updated_at' => now()]);

            if ($changed === 0) {
                return false;
            }

            $subscriber->opted_out_at = null;
            $subscriber->syncOriginalAttribute('opted_out_at');

            ConsentRecord::record($subscriber, ConsentAction::OptIn, $context, basis: $basis ?? $context->basis ?? ConsentBasis::Consent);

            return true;
        });
    }
}
