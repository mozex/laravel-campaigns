<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Actions;

use Mozex\Campaigns\Enums\MessageStatus;
use Mozex\Campaigns\Models\CampaignMessage;
use Mozex\Campaigns\Models\ConsentRecord;
use Mozex\Campaigns\Models\ProviderEvent;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Models\Subscription;
use Mozex\Campaigns\Support\Stubs;

/**
 * Forgets the person behind a subscriber, for a deleted account or an
 * address the person has left. Their lists, details, IP addresses, browsers
 * and the addresses on their sent mail go, and mail still waiting is never
 * sent. The consent records and the campaigns' numbers stay.
 *
 * A blocked or opted-out address keeps its row, stripped to the address and
 * that state, so a later import of the same address can't mail it again,
 * with the consent records that prove it. Its sent mail no longer points at
 * it, as a deleted row's doesn't: only those records name the email that
 * led to the opt-out or block, and what showed the address reached them
 * goes too. Any other address is deleted.
 */
class ForgetSubscriberAction
{
    /**
     * A row's details about the person, as a forgotten one has them.
     */
    protected const FORGOTTEN = [
        'name' => null,
        'first_name' => null,
        'locale' => null,
        'timezone' => null,
        'country' => null,
        'custom_fields' => null,
        'last_opened_at' => null,
        'last_clicked_at' => null,
        'last_active_at' => null,
        'first_mailed_at' => null,
        'confirmation_sent_at' => null,
    ];

    /**
     * Whether the row is there only to keep an opt-out or a block, as
     * forgetting its person leaves one and an import of an address with no
     * list makes one: no app record, no list and nothing about a person.
     */
    public static function isKeptOnly(Subscriber $subscriber): bool
    {
        return $subscriber->subscribable_type === null
            && array_filter(array_intersect_key($subscriber->getAttributes(), static::FORGOTTEN), fn (mixed $detail): bool => $detail !== null) === []
            && ! Subscription::query()->where('subscriber_id', $subscriber->id)->exists();
    }

    public function execute(Subscriber $subscriber): void
    {
        $subscriber->getConnection()->transaction(function () use ($subscriber): void {
            $fresh = Subscriber::query()->lockForUpdate()->find($subscriber->id);

            if ($fresh === null) {
                return;
            }

            $now = now();
            $messages = CampaignMessage::query()->where('subscriber_id', $fresh->id);

            // In this order: the last update unlinks the messages, leaving
            // nothing to find them by.
            (clone $messages)->whereIn('status', [MessageStatus::Pending, MessageStatus::Held])->update(['status' => MessageStatus::Skipped, 'updated_at' => $now]);
            ProviderEvent::query()->whereIn('message_id', (clone $messages)->select('id'))->update(['payload' => null]);
            (clone $messages)->update(['email' => null, 'subscriber_id' => null, 'updated_at' => $now]);

            ConsentRecord::query()->where('subscriber_id', $fresh->id)->update(['ip_address' => null, 'user_agent' => null]);
            Subscription::query()->where('subscriber_id', $fresh->id)->delete();

            if (! $fresh->isSuppressed()) {
                $fresh->delete();

                return;
            }

            $fresh->subscribable()->dissociate();
            $fresh->forceFill([
                ...static::FORGOTTEN,
                // What showed a person read it is about the person who left.
                ...Stubs::ran('1.1', $fresh->getConnection()) ? Subscriber::UNPROVEN : [],
                ...Stubs::ran('1.2', $fresh->getConnection()) ? Subscriber::UNVALIDATED : [],
            ])->save();
        });
    }
}
