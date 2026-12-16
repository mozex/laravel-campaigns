<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Actions;

use Illuminate\Database\Eloquent\Builder;
use Mozex\Campaigns\Addresses\Address;
use Mozex\Campaigns\Addresses\GmailInboxes;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Enums\ConsentAction;
use Mozex\Campaigns\Enums\MessageStatus;
use Mozex\Campaigns\Enums\SubscriptionStatus;
use Mozex\Campaigns\Models\CampaignMessage;
use Mozex\Campaigns\Models\ConsentRecord;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Models\Subscription;
use Mozex\Campaigns\Support\ConsentContext;
use Mozex\Campaigns\Support\EmailAddress;
use Mozex\Campaigns\Support\Engagement;
use Mozex\Campaigns\Support\Rows;

/**
 * Moves a person to a new address. Their choices go with them (their lists,
 * an opt-out, their details and consent records); a block stays with the
 * address it belongs to. Mail already frozen for the old address in a
 * running campaign is skipped.
 *
 * An opt-out that stops them through another spelling of their Gmail inbox
 * is theirs as well, so the row they end up on is opted out too: the new
 * address would otherwise be mailed with no consent since.
 *
 * When the old row holds nothing that must stay with the old address, the
 * address simply changes. Otherwise the person moves to the row of the new
 * address, a new one or one that exists already, where the stricter of the
 * two states wins, and the old row is forgotten (ForgetSubscriberAction): kept,
 * stripped, when it is blocked or opted out, deleted when not.
 */
class ChangeEmailAction
{
    /**
     * How strict each list status is, for when both rows are on one list.
     */
    protected const STRICTNESS = [
        'subscribed' => 0,
        'pending' => 1,
        'unsubscribed' => 2,
    ];

    public function __construct(protected ForgetSubscriberAction $forget, protected OptOutAction $optOut) {}

    /**
     * Returns the row that now holds the person.
     *
     * @throws CampaignsException when the address isn't valid, or belongs to another record
     */
    public function execute(Subscriber $subscriber, string $email, ConsentContext $context): Subscriber
    {
        $address = EmailAddress::normalize($email) ?? throw CampaignsException::invalidEmail();

        if ($address === $subscriber->email) {
            return $subscriber;
        }

        return $subscriber->getConnection()->transaction(function () use ($subscriber, $address, $context): Subscriber {
            // Whether the address can simply change depends on a block or an
            // opt-out landing at this moment, so read them under a lock.
            $current = Subscriber::query()->lockForUpdate()->find($subscriber->id) ?? throw CampaignsException::subscriberGone();
            $subscriber->setRawAttributes($current->getAttributes(), true);

            // Another request moved it there a moment ago.
            if ($subscriber->email === $address) {
                return $subscriber;
            }

            $existing = Subscriber::query()->where('email', $address)->lockForUpdate()->first();

            if ($existing?->subscribable_type !== null) {
                throw CampaignsException::addressTaken();
            }

            CampaignMessage::query()
                ->where('subscriber_id', $subscriber->id)
                ->whereIn('status', [MessageStatus::Pending, MessageStatus::Held])
                ->update(['status' => MessageStatus::Skipped, 'updated_at' => now()]);

            $optedOut = $this->leavesInboxOptedOut($subscriber, $address);

            if ($existing === null && ! $subscriber->isSuppressed()) {
                // Soft bounces are the old address's, like a block: the new
                // one starts with none.
                // The new address may be asked to confirm today, whatever the
                // old one was sent.
                $subscriber->update(['email' => $address, 'soft_bounces' => 0, 'confirmation_sent_at' => null]);
                $this->voidConfirmations($subscriber);

                return $optedOut ? $this->optedOut($subscriber, $context) : $subscriber;
            }

            $target = $existing ?? Rows::firstOrCreate(Subscriber::query(), ['email' => $address]);

            if ($target->subscribable_type !== null) {
                throw CampaignsException::addressTaken();
            }

            $this->movePerson($subscriber, $target);
            // The old row's links only: the address's own row may hold a
            // link sent to the address the person now has.
            $this->voidConfirmations($subscriber);
            $this->moveSubscriptions($subscriber, $target);
            $this->moveMessages($subscriber, $target);

            // The person's consent history follows them; a block's stays with
            // the address it was about.
            ConsentRecord::query()
                ->where('subscriber_id', $subscriber->id)
                ->whereNotIn('action', [ConsentAction::Block, ConsentAction::Unblock])
                ->update(['subscriber_id' => $target->id]);

            // The old address stays opted out, so it isn't mailed if it comes
            // back through an import; this entry is its record of why. It
            // names no row of the person's. (The person's sent mail does keep
            // the old address, so its unsubscribe link still reaches them.)
            if ($subscriber->opted_out_at !== null) {
                ConsentRecord::record($subscriber, ConsentAction::OptOut, $context, meta: ['address_changed' => true]);
            }

            $this->forget->execute($subscriber);

            return $optedOut ? $this->optedOut($target, $context) : $target;
        });
    }

    /**
     * Whether the new address takes the person out of a Gmail inbox another
     * row of it opted out of, their own not being opted out, which would go
     * with them anyway. A block stays behind with its address. One from
     * before a sign-up's choice that still waits for its address to be
     * proved stays behind too: that choice was to lift it
     * (OptInAction::joined()).
     */
    protected function leavesInboxOptedOut(Subscriber $subscriber, string $address): bool
    {
        if ($subscriber->opted_out_at !== null || ! GmailInboxes::known()
            || $subscriber->inbox === null || Address::parse($address)->inbox() === $subscriber->inbox) {
            return false;
        }

        $choice = OptInAction::unproven($subscriber);

        return Subscriber::query()
            ->where('inbox', $subscriber->inbox)
            ->whereKeyNot($subscriber->id)
            ->whereNotNull('opted_out_at')
            ->when($choice !== null, fn (Builder $query): Builder => $query->where('opted_out_at', '>', $choice?->occurred_at))
            ->exists();
    }

    /**
     * Opts the person out on the row that holds them now, so its record and
     * its event name that one.
     */
    protected function optedOut(Subscriber $subscriber, ConsentContext $context): Subscriber
    {
        $this->optOut->execute($subscriber, new ConsentContext($context->source, meta: ['shared_inbox' => true]));

        return $subscriber;
    }

    /**
     * Mail sent to the old address stays the person's, keeping that address,
     * so its unsubscribe link still reaches them once the old row is
     * forgotten. A campaign that reached both rows keeps the old row's email
     * where it is, since a campaign holds one email per subscriber, and
     * forgetting the old row takes its address and its link.
     */
    protected function moveMessages(Subscriber $from, Subscriber $to): void
    {
        // Locked, so a campaign frozen a moment ago is seen inside the app's
        // transaction too, rather than failing the move on the unique pair.
        $reachedBoth = CampaignMessage::query()->where('subscriber_id', $to->id)->lockForUpdate()->pluck('campaign_id');

        CampaignMessage::query()
            ->where('subscriber_id', $from->id)
            ->whereNotIn('campaign_id', $reachedBoth)
            ->update(['subscriber_id' => $to->id, 'updated_at' => now()]);
    }

    /**
     * The record link, the details the new row lacks, the engagement dates
     * and an opt-out. The link goes first: one record links to one row.
     */
    protected function movePerson(Subscriber $from, Subscriber $to): void
    {
        if ($from->subscribable_type !== null) {
            $link = ['subscribable_type' => $from->subscribable_type, 'subscribable_id' => $from->subscribable_id];

            $from->forceFill(['subscribable_type' => null, 'subscribable_id' => null])->save();
            $to->forceFill($link);
        }

        foreach (['name', 'first_name', 'locale', 'timezone', 'country'] as $field) {
            $to->setAttribute($field, $to->getAttribute($field) ?? $from->getAttribute($field));
        }

        if ($from->custom_fields !== null) {
            $to->custom_fields = [...$from->custom_fields, ...$to->custom_fields ?? []];
        }

        // The latest engagement and the earliest campaign email, so moving
        // neither makes a reader look silent nor restarts a sunset.
        foreach (Engagement::SIGNALS as $column) {
            $theirs = $from->getAttribute($column);
            $ours = $to->getAttribute($column);

            if ($theirs !== null && ($ours === null || $theirs->isAfter($ours))) {
                $to->setAttribute($column, $theirs);
            }
        }

        if ($from->first_mailed_at !== null && ($to->first_mailed_at === null || $from->first_mailed_at->isBefore($to->first_mailed_at))) {
            $to->first_mailed_at = $from->first_mailed_at;
        }

        $to->opted_out_at ??= $from->opted_out_at;

        $to->save();
    }

    protected function moveSubscriptions(Subscriber $from, Subscriber $to): void
    {
        // Locking reads: a plain read inside an app's MySQL transaction can miss
        // a subscription made after its snapshot, and moving onto it would
        // break the unique pair.
        $theirs = Subscription::query()->where('subscriber_id', $to->id)->lockForUpdate()->get()->keyBy('list_id');

        foreach (Subscription::query()->where('subscriber_id', $from->id)->lockForUpdate()->get() as $subscription) {
            $existing = $theirs->get($subscription->list_id);

            if ($existing === null) {
                $subscription->update(['subscriber_id' => $to->id]);

                continue;
            }

            $subscription->delete();

            // The stricter row's state wins, except a waiting confirmation:
            // its link went to the old address (voidConfirmations()), so it
            // proves nothing against the address's own subscription.
            if ($subscription->status !== SubscriptionStatus::Pending
                && static::STRICTNESS[$subscription->status->value] > static::STRICTNESS[$existing->status->value]) {
                $existing->update($subscription->only(['status', 'subscribed_at', 'confirmed_at', 'unsubscribed_at']));
            }
        }
    }

    /**
     * A confirmation link already sent went to the old address, so it proves
     * nothing about the one the person holds now: their waiting double
     * opt-ins lose it, and SendConfirmationAction asks the new address.
     */
    protected function voidConfirmations(Subscriber $holder): void
    {
        Subscription::query()
            ->where('subscriber_id', $holder->id)
            ->where('status', SubscriptionStatus::Pending)
            ->whereNotNull('confirm_token_hash')
            ->update(['confirm_token_hash' => null, 'updated_at' => now()]);
    }
}
