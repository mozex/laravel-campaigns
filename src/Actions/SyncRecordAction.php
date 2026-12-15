<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Actions;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Mozex\Campaigns\Campaigns;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Contracts\ListSource;
use Mozex\Campaigns\Enums\ConsentBasis;
use Mozex\Campaigns\Enums\SubscriptionStatus;
use Mozex\Campaigns\Enums\SyncChange;
use Mozex\Campaigns\Lists\SyncResult;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\KeptConsent;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Models\Subscription;
use Mozex\Campaigns\Support\ConsentContext;
use Mozex\Campaigns\Support\EmailAddress;
use Mozex\Campaigns\Support\RecordTimestamps;
use Mozex\Campaigns\Support\Rows;
use Mozex\Campaigns\Support\SubscriberDetails;

/**
 * Brings one app record's subscriber and its place on a dynamic list in
 * step with the record: links or makes the subscriber, updates its details,
 * follows an address change, and takes the record off the list while it
 * isn't eligible or has no address of its own to sync.
 *
 * Joining the list goes through SubscribeAction, so a subscription that
 * exists is never changed and an opt-out or a block is never cleared,
 * except when the record is created with the person's own choice in its
 * consent context (a ticked or unticked sign-up box). Leaving and rejoining
 * for eligibility writes no consent records: it isn't a consent change.
 *
 * A record that can't join yet makes no subscriber unless its context holds
 * a choice, which a later sync couldn't record: until it is eligible its
 * address may not be its own (an account not confirmed yet), so it takes
 * over no row and collects nothing. A record created under a context of the
 * app's own with no choice has that context kept instead (KeptConsent, no
 * address), and joins under it when it becomes eligible without a context
 * of its own; a context the app gives around that save
 * (ListSourceObserver::updated()) wins, and either way the kept one goes.
 */
class SyncRecordAction
{
    /**
     * The subscriber fields a list source may return.
     */
    protected const FIELDS = ['email', 'name', 'first_name', 'locale', 'timezone', 'country', 'custom_fields'];

    public function __construct(
        protected Campaigns $campaigns,
        protected SubscribeAction $subscribe,
        protected DeclineAction $decline,
        protected ChangeEmailAction $changeEmail,
        protected OptInAction $optIn,
    ) {}

    /**
     * @param  ?ConsentContext  $context  The consent the record was created, or first made eligible, under; null for a sync of a record that already existed.
     * @param  bool  $keep  Whether the context is the app's own (withCampaignConsent()), kept for the join while the record can't join yet.
     */
    public function execute(string $listKey, Model $record, ?ConsentContext $context = null, bool $keep = false): SyncResult
    {
        $source = $this->campaigns->listSource($listKey);
        $record = RecordTimestamps::cast($record);
        $fields = $this->fields($source, $record);
        $eligible = ! $this->isTrashed($record) && $source->isEligible($record);
        $address = EmailAddress::normalize($fields['email'] ?? null);

        // A record created with the person's choice records it even when the
        // record can't join its list yet, so a later sync never subscribes
        // someone who left the box unticked.
        $choice = $context?->accepted !== null;

        return (new Subscriber)->getConnection()->transaction(function () use ($listKey, $record, $context, $keep, $fields, $eligible, $address, $choice): SyncResult {
            $list = $this->campaigns->list($listKey);
            $subscriber = Subscriber::findFor($record);
            $changes = [];
            $problem = $address === null ? 'It has no email address that can be mailed.' : null;

            if ($subscriber === null && ! $eligible && ! $choice) {
                if ($keep && $context !== null) {
                    KeptConsent::keep($record, $listKey, $context);
                }

                return new SyncResult;
            }

            // A record that can't join may hold an address it hasn't proved
            // (a change waiting for confirmation): it never moves onto a row
            // another subscriber holds, which would take that person's lists
            // and consent records over. It moves once it can join.
            if ($problem === null && $subscriber !== null && $subscriber->email !== $address && ! $eligible
                && Subscriber::query()->where('email', $address)->exists()) {
                $problem = 'Its new address is another subscriber\'s, so the change waits until the record can join its list.';
            }

            if ($problem === null && $subscriber !== null && $subscriber->email !== $address) {
                try {
                    $subscriber = $this->changeEmail->execute($subscriber, $address, $context ?? new ConsentContext('sync'));
                    $changes[] = SyncChange::EmailChanged;
                } catch (CampaignsException $exception) {
                    $problem = $exception->getMessage();
                }
            }

            if ($problem === null && $subscriber === null) {
                $subscriber = Rows::firstOrCreate(Subscriber::query(), ['email' => $address]);

                if ($subscriber->subscribable_type === null) {
                    $subscriber->subscribable()->associate($record);
                    $changes[] = $subscriber->wasRecentlyCreated ? SyncChange::Created : SyncChange::Linked;
                } elseif (! $this->linksTo($subscriber, $record)) {
                    $problem = CampaignsException::addressTaken()->getMessage();
                    $subscriber = null;
                }
            }

            // The subscriber still holds an address the record no longer
            // has, so it leaves the list until the record can be synced.
            if ($problem !== null) {
                if ($subscriber !== null && $this->takeOff($subscriber, $list)) {
                    $changes[] = SyncChange::Removed;
                }

                // A record created without an address it can join with (none
                // yet, or another record's) keeps its sign-up's context too.
                if ($keep && $context !== null && $subscriber === null && ! $choice) {
                    KeptConsent::keep($record, $listKey, $context);
                }

                return new SyncResult($changes, $problem, $subscriber?->isSuppressed() ?? false);
            }

            $details = $this->details($fields, $subscriber);
            $subscriber->fill($details);

            if (! $subscriber->wasRecentlyCreated && $subscriber->isDirty(array_keys($details))) {
                $changes[] = SyncChange::Updated;
            }

            $subscriber->save();

            // A contact who became a customer: the emails they ignored before
            // say nothing about the person who signed up since.
            if (in_array(SyncChange::Linked, $changes, true) && ($createdAt = static::createdAt($record)) instanceof CarbonInterface) {
                $this->campaigns->recordActivity($subscriber, $createdAt);
            }

            if (! $eligible && ! $choice) {
                if ($this->takeOff($subscriber, $list)) {
                    $changes[] = SyncChange::Removed;
                }

                // Created with a subscriber already, made for another list
                // it could join: this list's context is kept all the same.
                if ($keep && $context !== null) {
                    KeptConsent::keep($record, $listKey, $context);
                }

                return new SyncResult($changes, suppressed: $subscriber->isSuppressed());
            }

            if ($eligible && $this->putBack($subscriber, $list)) {
                $changes[] = SyncChange::Restored;
                // A choice made before the record could join waited for its
                // address to be the person's own.
                $this->optIn->joined($subscriber, $list);
            }

            // The context the record was signed up under, kept while it
            // couldn't join this list: the join's consent unless the app gave
            // one now, and gone once the record joins either way. Only a
            // record with no subscription to the list yet can have one, its
            // subscriber new or made for another list, so a save of a record
            // already on the list never reads the table.
            $joinsList = ! Subscription::query()->where('list_id', $list->id)->where('subscriber_id', $subscriber->id)->exists();

            if ($eligible && $joinsList && ($kept = KeptConsent::for($record, $listKey)) !== null) {
                $context ??= $kept->context();
                $kept->delete();
            }

            $context ??= new ConsentContext('sync', basis: $this->predatesList($record, $list) ? ConsentBasis::Legacy : null);

            $declined = $context->accepted === false;

            // Until then the address may be anyone's, so the choice opens no
            // other row of its inbox (OptInAction).
            if (! $eligible && $context->accepted === true) {
                $context = $context->withMeta([OptInAction::UNPROVEN => true]);
            }

            $joined = $declined
                ? $this->decline->execute($subscriber, $list, $context)
                : $this->subscribe->execute($subscriber, $list, $context);

            if ($joined->wasRecentlyCreated) {
                $changes[] = $declined ? SyncChange::Declined : SyncChange::Added;
            }

            // The choice is recorded; the record joins once it is eligible.
            if (! $eligible) {
                $this->takeOff($subscriber, $list);
            }

            return new SyncResult($changes, suppressed: $subscriber->isSuppressed());
        });
    }

    /**
     * Takes the subscriber off a dynamic list while its record can't be on
     * it. Not a consent change, so no consent record.
     */
    protected function takeOff(Subscriber $subscriber, CampaignList $list): bool
    {
        return Subscription::query()
            ->where('list_id', $list->id)
            ->where('subscriber_id', $subscriber->id)
            ->where('status', '!=', SubscriptionStatus::Unsubscribed)
            ->update(['status' => SubscriptionStatus::Unsubscribed, 'unsubscribed_at' => now(), 'updated_at' => now()]) > 0;
    }

    protected function putBack(Subscriber $subscriber, CampaignList $list): bool
    {
        return Subscription::query()
            ->where('list_id', $list->id)
            ->where('subscriber_id', $subscriber->id)
            ->where('status', SubscriptionStatus::Unsubscribed)
            ->update(['status' => SubscriptionStatus::Subscribed, 'unsubscribed_at' => null, 'updated_at' => now()]) > 0;
    }

    /**
     * @return array<string, mixed>
     */
    protected function fields(ListSource $source, Model $record): array
    {
        $fields = $source->fields($record);

        foreach (array_keys($fields) as $field) {
            if (! in_array($field, static::FIELDS, true)) {
                throw CampaignsException::unknownField($source::class, (string) $field);
            }
        }

        // The rules custom fields meet however they arrive, so a filter can
        // find them and an answer showing the person stays under its limit.
        // A source's mistake is reported and its custom fields left out,
        // never stopping its records' eligibility and addresses syncing.
        if (is_array($fields['custom_fields'] ?? null) && $fields['custom_fields'] !== []) {
            try {
                SetCustomFieldsAction::check($fields['custom_fields']);
            } catch (CampaignsException $exception) {
                report(CampaignsException::refusedSourceFields($source::class, $exception->getMessage()));
                unset($fields['custom_fields']);
            }
        }

        return $fields;
    }

    /**
     * The details the source maps, cut to their columns. custom_fields is
     * merged into what the subscriber has, so data an import added stays.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    protected function details(array $fields, Subscriber $subscriber): array
    {
        $details = SubscriberDetails::clean($fields);

        if (is_array($fields['custom_fields'] ?? null)) {
            $merged = [...$subscriber->custom_fields ?? [], ...$fields['custom_fields']];

            // Past the limit together with the fields the subscriber has, the
            // source's fields are left as they were, never the record's sync.
            if (count($merged) > SetCustomFieldsAction::MAX_FIELDS) {
                report(CampaignsException::invalidValue('custom fields', 'may number at most '.SetCustomFieldsAction::MAX_FIELDS.' per subscriber, the list source\'s and those set on the subscriber together'));
            } else {
                $details['custom_fields'] = $merged;
            }
        }

        return $details;
    }

    /**
     * Whether the subscriber is already the record's own, linked a moment ago
     * by another request syncing the same record.
     */
    protected function linksTo(Subscriber $subscriber, Model $record): bool
    {
        return $subscriber->subscribable_type === $record->getMorphClass()
            && (string) $subscriber->subscribable_id === (string) $record->getKey();
    }

    protected function isTrashed(Model $record): bool
    {
        return method_exists($record, 'trashed') && $record->trashed();
    }

    /**
     * When the record was made, as its class casts it; null without
     * timestamps.
     */
    protected static function createdAt(Model $record): mixed
    {
        return RecordTimestamps::declared($record) ? $record->getAttribute($record->getCreatedAtColumn()) : null;
    }

    /**
     * A record older than its list existed before the app recorded consent,
     * so it was never offered a way to opt out. The list's date is read as a
     * date too: Model::withoutTimestamps() on the base class turns every
     * model's off, the package's own included.
     */
    protected function predatesList(Model $record, CampaignList $list): bool
    {
        $createdAt = static::createdAt($record);
        $listCreatedAt = RecordTimestamps::cast($list)->created_at;

        return $createdAt === null || $listCreatedAt === null || $createdAt < $listCreatedAt;
    }
}
