<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Actions;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Mozex\Campaigns\Addresses\Address;
use Mozex\Campaigns\Addresses\GmailInboxes;
use Mozex\Campaigns\Campaigns;
use Mozex\Campaigns\Enums\ConsentAction;
use Mozex\Campaigns\Enums\ConsentBasis;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\ConsentRecord;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Support\ConsentContext;

/**
 * Clears an earlier opt-out. Only a deliberate act of the person may do so
 * (subscribing again, turning the switch on, confirming a double opt-in,
 * signing up with the box ticked), never a sync or an import. A block is
 * never cleared here. The act counts as the person's activity whether or not
 * they had opted out.
 *
 * It is the person's whole Gmail inbox that opts in, since one opt-out stops
 * every spelling of it (GmailInboxes): each other row opted out is cleared
 * too, with a consent record of its own naming the row they acted on. But
 * anyone can sign up with another spelling of somebody's address, so a
 * choice made with an address nobody has proved yet (UNPROVEN) clears its
 * own row alone, and the others once the record joins its list (joined()).
 */
class OptInAction
{
    /**
     * Set in a context's meta when the address the person gave isn't proved
     * to be theirs yet, and so kept with the records written under it.
     */
    public const UNPROVEN = 'address_unproven';

    /**
     * Tries at an opt-in another one of the same inbox got in the way of,
     * for the actions that clear an opt-out in a transaction of their own.
     */
    public const ATTEMPTS = 3;

    /**
     * Returns false when neither the person's row nor another of their
     * inbox was opted out.
     *
     * @param  ?ConsentBasis  $basis  The basis to record, such as a sign-up's; otherwise the context's, or consent, since the person asked.
     */
    public function execute(Subscriber $subscriber, ConsentContext $context, ?ConsentBasis $basis = null): bool
    {
        $basis ??= $context->basis ?? ConsentBasis::Consent;

        return $subscriber->getConnection()->transaction(function () use ($subscriber, $context, $basis): bool {
            // The person's own act is activity, as recordActivity() records
            // it: someone who just subscribed or confirmed is never left
            // sunset by an old first email, an imported one included.
            app(Campaigns::class)->recordActivity($subscriber);

            $cleared = $this->clear($subscriber, $context, $basis);

            return (($context->meta[static::UNPROVEN] ?? false) !== true && $this->clearInbox($subscriber, $context, $basis)) || $cleared;
        }, static::ATTEMPTS);
    }

    /**
     * Clears the rest of the inbox for a choice that waited for its address
     * to be proved, now that the person's record joins the list they chose
     * it for: only opt-outs from before the choice, and nothing once they
     * have opted out of it since.
     */
    public function joined(Subscriber $subscriber, CampaignList $list): void
    {
        if ($subscriber->opted_out_at !== null || static::inbox($subscriber) === null) {
            return;
        }

        $choice = static::unproven($subscriber, $list);

        if ($choice === null) {
            return;
        }

        $context = new ConsentContext($choice->source ?? 'sync', noticeVersion: $choice->notice_version);

        $subscriber->getConnection()->transaction(fn (): bool => $this->clearInbox($subscriber, $context, $choice->basis ?? ConsentBasis::Consent, $choice->occurred_at));
    }

    /**
     * The record of the person's latest choice made with an address nobody
     * had proved, for the list given or any, or null when they made none.
     */
    public static function unproven(Subscriber $subscriber, ?CampaignList $list = null): ?ConsentRecord
    {
        // Read in PHP: a person has a handful, and their meta is the app's
        // JSON too.
        return ConsentRecord::query()
            ->where('subscriber_id', $subscriber->id)
            ->where('action', ConsentAction::Subscribe)
            ->when($list !== null, fn (Builder $query): Builder => $query->where('list_id', $list?->id))
            ->orderByDesc('id')
            ->get()
            ->first(fn (ConsentRecord $record): bool => ($record->meta[static::UNPROVEN] ?? false) === true);
    }

    protected function clear(Subscriber $subscriber, ConsentContext $context, ConsentBasis $basis, ?CarbonInterface $before = null): bool
    {
        $changed = Subscriber::query()
            ->whereKey($subscriber->id)
            ->whereNotNull('opted_out_at')
            ->when($before !== null, fn (Builder $query): Builder => $query->where('opted_out_at', '<=', $before))
            ->update(['opted_out_at' => null, 'updated_at' => now()]);

        if ($changed === 0) {
            return false;
        }

        $subscriber->opted_out_at = null;
        $subscriber->syncOriginalAttribute('opted_out_at');

        ConsentRecord::record($subscriber, ConsentAction::OptIn, $context, basis: $basis);

        return true;
    }

    /**
     * Found by a plain read and cleared one by one by id: an update or a
     * locking read by inbox would wait on every row of it another sign-up
     * or a freeze holds, opted out or not. Two people's opt-ins can still
     * meet over two rows both opted out, and the database ends one of them,
     * which is tried again (ATTEMPTS).
     */
    protected function clearInbox(Subscriber $subscriber, ConsentContext $context, ConsentBasis $basis, ?CarbonInterface $before = null): bool
    {
        $inbox = static::inbox($subscriber);

        if ($inbox === null) {
            return false;
        }

        $others = Subscriber::query()
            ->where('inbox', $inbox)
            ->whereKeyNot($subscriber->id)
            ->whereNotNull('opted_out_at')
            ->orderBy('id')
            ->get();

        // The row they acted on holds what they acted from.
        $context = new ConsentContext($context->source, $context->basis, $context->noticeVersion, meta: ['through' => $subscriber->id]);
        $cleared = false;

        foreach ($others as $other) {
            if (! $this->clear($other, $context, $basis, $before)) {
                continue;
            }

            $cleared = true;

            // Kept for its opt-out alone, so nothing keeps the address now.
            if (ForgetSubscriberAction::isKeptOnly($other)) {
                app(ForgetSubscriberAction::class)->execute($other);
            }
        }

        return $cleared;
    }

    /**
     * Read from the address, since a row from before the 1.1 migration
     * holds no inbox until a check reads it.
     */
    protected static function inbox(Subscriber $subscriber): ?string
    {
        return GmailInboxes::known() ? Address::parse($subscriber->email)->inbox() : null;
    }
}
