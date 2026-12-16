<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Actions;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Mozex\Campaigns\Addresses\Address;
use Mozex\Campaigns\Addresses\DomainCheck;
use Mozex\Campaigns\Enums\BlockReason;
use Mozex\Campaigns\Enums\DeliveryFailure;
use Mozex\Campaigns\Enums\DomainState;
use Mozex\Campaigns\Enums\FeedbackType;
use Mozex\Campaigns\Enums\MessageStatus;
use Mozex\Campaigns\Enums\ProofSource;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\CampaignMessage;
use Mozex\Campaigns\Models\Domain;
use Mozex\Campaigns\Models\ProviderEvent;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Sending\AppliedFeedback;
use Mozex\Campaigns\Support\ConsentContext;
use Mozex\Campaigns\Support\Engagement;
use Mozex\Campaigns\Support\HitClassifier;
use Mozex\Campaigns\Support\Rows;
use Mozex\Campaigns\Support\Stubs;

/**
 * What one stored provider event means for the campaign message it is about,
 * its address and the person: a message delivered or failed, an address
 * blocked or a soft bounce counted, a person opted out by a spam report or
 * the provider's own unsubscribe, a human open or click counted as
 * engagement. A test email's events change nothing.
 *
 * It runs inside ProcessFeedbackJob's transaction with the event's row
 * locked, so it applies once, and it reads only the stored event, since
 * events read back from the provider's logs come the same way. Events
 * arrive late and out of order, so every write is conditional and moves
 * forward only. The message's own dates and the person's engagement are
 * the event's time; a consent change is dated when it is applied.
 *
 * A block is a fact about an address, so a bounce or a spam report about
 * mail an address change moved to the person's new row acts on the old
 * address's own row, made bare when it has none, never on the person.
 */
class ApplyFeedbackAction
{
    /**
     * Soft bounces in a row, with no delivery between, that block an address.
     */
    public const SOFT_BOUNCE_LIMIT = 3;

    /**
     * A click this close to the email's delivery, in seconds, or any time
     * before it, is a link scanner checking the email as it arrives.
     */
    public const SCANNER_SECONDS = 10;

    /**
     * An open this close to the email's delivery, in seconds, or any time
     * before it, is a machine's, whatever its user agent: a prefetch, or a
     * scanner loading its images, since no person opens an email that fast.
     */
    public const PREFETCH_SECONDS = 5;

    /**
     * A scanner's or a library's load of the pixel this close to the email's
     * delivery, in seconds, is the email being checked on its way in. One
     * that comes later may be a webmail fetching the images as the person
     * reads, through its own server.
     */
    public const CHECKED_SECONDS = 600;

    /**
     * A click this close to a click on another link of the same email, in
     * seconds, either way, is a scanner opening every link at once.
     */
    public const BURST_SECONDS = 3;

    /** The consent records' source for a bounce's block. */
    public const BOUNCE = 'bounce';

    /** The consent records' source for a spam report's block and opt-out. */
    public const COMPLAINT = 'complaint';

    /** The consent records' source for the provider's own suppression lists. */
    public const SUPPRESSION = 'provider_suppression';

    /**
     * The final failures that say something about the mailbox, which the
     * address's own row keeps as its latest failure: the sender's and the
     * provider's own refusals say nothing about it.
     */
    public const MAILBOX_FAILURES = [DeliveryFailure::HardBounce, DeliveryFailure::SoftBounce, DeliveryFailure::SuppressedBounce];

    /**
     * A final failure on a domain looked up longer ago than this, in hours,
     * has it looked up again at the next check.
     */
    public const RECHECK_AFTER_HOURS = 24;

    /**
     * The domain states that say it takes no mail, which proof after them
     * undoes (reopen()).
     */
    public const DEAD_STATES = [DomainState::Dead->value, DomainState::DeadOnce->value];

    public function __construct(
        protected BlockAction $block,
        protected OptOutAction $optOut,
        protected UnsubscribeAction $unsubscribe,
    ) {}

    public function execute(ProviderEvent $event): AppliedFeedback
    {
        $message = $event->message_id === null
            ? null
            : CampaignMessage::query()->with('subscriber')->find($event->message_id);

        if ($message === null) {
            return new AppliedFeedback;
        }

        $at = $event->occurred_at->isFuture() ? now() : $event->occurred_at;

        $this->wentOut($message, $event, $at);

        if ($event->type === FeedbackType::Delivered) {
            $this->proved($message, $at, ProofSource::Delivered);
        }

        return match ($event->type) {
            FeedbackType::Accepted => new AppliedFeedback($message->campaign_id),
            FeedbackType::Delivered => $this->delivered($message, $at),
            FeedbackType::Failed => $this->failed($message, $event, $at),
            FeedbackType::Complained => $this->complained($message, $event, $at),
            FeedbackType::Unsubscribed => $this->unsubscribed($message, $event),
            FeedbackType::Opened => $this->opened($message, $event, $at),
            FeedbackType::Clicked => $this->clicked($message, $event, $at),
        };
    }

    /**
     * Any event about a message proves the provider took it, so one its send
     * job never marked sent (an unclear answer, a job that died, one that
     * hasn't finished, an answer that read as "taken nothing") is sent, and
     * is never sent again. One put back to pending lost its link token and
     * its claim then, so its email's links open the invalid page and the
     * pace never counted it: rare, and better than sending it twice.
     */
    protected function wentOut(CampaignMessage $message, ProviderEvent $event, CarbonInterface $at): void
    {
        // It went when its job sent it, when that is known: the timing rules
        // count from it, and an open's time would make the person's own
        // click seconds later look like a scanner's.
        $sentAt = $message->sending_at !== null && $message->sending_at->lessThanOrEqualTo($at) ? $message->sending_at : $at;

        $moved = CampaignMessage::query()
            ->whereKey($message->id)
            ->whereIn('status', [MessageStatus::Pending, MessageStatus::Queued, MessageStatus::Sending, MessageStatus::Unknown, MessageStatus::Held])
            ->update([
                'status' => MessageStatus::Sent,
                'sent_at' => $sentAt,
                'failure_reason' => null,
                'failure_code' => null,
                'updated_at' => now(),
            ]);

        $providerMessageId = $event->payload['provider_message_id'] ?? null;

        if (is_string($providerMessageId) && $message->provider_message_id === null) {
            CampaignMessage::query()
                ->whereKey($message->id)
                ->whereNull('provider_message_id')
                ->update(['provider_message_id' => mb_substr($providerMessageId, 0, 255), 'updated_at' => now()]);
        }

        // Not even tried once set: on MySQL the update locks the row before
        // its check, and would wait on a freeze holding its recipients' rows.
        // Mail whose address was forgotten with its person records nothing
        // about them.
        if ($moved > 0 && $message->email !== null && $message->subscriber !== null && $message->subscriber->first_mailed_at === null) {
            Subscriber::query()
                ->whereKey($message->subscriber_id)
                ->whereNull('first_mailed_at')
                ->update(['first_mailed_at' => $sentAt, 'updated_at' => now()]);
        }
    }

    /**
     * Delivered, and the address's soft bounces start over: they block only
     * in a row, with no delivery between. A failure already recorded (a late
     * bounce read first) stays, and so does its soft bounce.
     */
    protected function delivered(CampaignMessage $message, CarbonInterface $at): AppliedFeedback
    {
        $delivered = CampaignMessage::query()
            ->whereKey($message->id)
            ->where('status', MessageStatus::Sent)
            ->update(['status' => MessageStatus::Delivered, 'delivered_at' => $at, 'updated_at' => now()]) > 0;

        $address = $this->addressRow($message, make: false);

        // Read first: most deliveries change nothing here, and on MySQL the
        // update would lock the row before its check.
        if ($delivered && $address !== null && $address->soft_bounces > 0) {
            Subscriber::query()
                ->whereKey($address->id)
                ->where('soft_bounces', '>', 0)
                ->update(['soft_bounces' => 0, 'updated_at' => now()]);
        }

        return new AppliedFeedback($message->campaign_id);
    }

    /**
     * A final failure fails the message, a late bounce after its delivery
     * included, and acts on the address as the failure says. A temporary one
     * changes nothing: the provider is still trying.
     */
    protected function failed(CampaignMessage $message, ProviderEvent $event, CarbonInterface $at): AppliedFeedback
    {
        $failure = DeliveryFailure::tryFrom((string) ($event->payload['failure'] ?? '')) ?? DeliveryFailure::Deferred;

        if (! $failure->isFinal()) {
            return new AppliedFeedback($message->campaign_id);
        }

        // Given up on while the sender was being refused: the address did
        // nothing wrong.
        if ($failure === DeliveryFailure::SoftBounce && $this->lastFailure($message, $event) === DeliveryFailure::SenderDeferred) {
            $failure = DeliveryFailure::SenderBlocked;
        }

        $code = $event->payload['code'] ?? null;
        $severity = $event->payload['severity'] ?? null;
        $status = static::enhancedStatus($event->payload['status'] ?? null);
        $noMail = ($event->payload['no_mail'] ?? false) === true;
        $migrated = Stubs::ran('1.1');

        $failedNow = CampaignMessage::query()
            ->whereKey($message->id)
            ->whereIn('status', [MessageStatus::Sent, MessageStatus::Delivered])
            ->update([
                'status' => MessageStatus::Failed,
                'failed_at' => $at,
                'failure_severity' => is_string($severity) ? mb_substr($severity, 0, 32) : null,
                'failure_reason' => $failure->value,
                'failure_code' => is_int($code) && $code >= 0 && $code <= 65535 ? $code : null,
                ...$migrated ? ['failure_status' => $status, 'failure_no_mail' => $noMail ?: null] : [],
                'updated_at' => now(),
            ]) > 0;

        if ($migrated) {
            $this->failedAddress($message, $failure, $status, $noMail, $at);
            $this->failedDomain($message, $failure, $noMail, $at);
        }

        $bounce = $this->context(static::BOUNCE, $event, $message);
        $suppression = $this->context(static::SUPPRESSION, $event, $message);

        if ($failure === DeliveryFailure::HardBounce) {
            $this->blockAddress($message, BlockReason::HardBounce, $bounce);
        } elseif ($failure === DeliveryFailure::SuppressedBounce) {
            $this->blockAddress($message, BlockReason::HardBounce, $suppression);
        } elseif ($failure === DeliveryFailure::SuppressedComplaint) {
            $this->blockAddress($message, BlockReason::Complaint, $suppression);
        } elseif ($failure === DeliveryFailure::SuppressedUnsubscribe) {
            // The provider holds the address, so the address's row opts out.
            $address = $this->addressRow($message, make: true);

            if ($address !== null) {
                $this->optOut->execute($address, $suppression);
            }
        } elseif ($failure === DeliveryFailure::SoftBounce && $failedNow) {
            // Once per message: only the failure that failed it counts.
            $this->softBounce($message, $bounce);
        }

        return new AppliedFeedback($message->campaign_id, failed: $failedNow ? $failure : null, riskGroup: $failedNow ? static::riskGroup($message) : null);
    }

    /**
     * Mail reached the address then: its provider delivered it, or a person
     * opened it or clicked in it. A machine's hit proves nothing (a scanner
     * may open a returned copy of an email that bounced), nor does anything
     * about an email that failed (its copy in the provider's logs). The
     * address's own row keeps the proof, and a domain found to take no mail
     * before then is looked up again before anyone on it is left out. Mail
     * whose address was forgotten, or an address its person moved from
     * without a row of its own, proves nothing about anyone.
     */
    protected function proved(CampaignMessage $message, CarbonInterface $at, ProofSource $by): void
    {
        if ($message->status === MessageStatus::Failed || ! Stubs::ran('1.1')) {
            return;
        }

        $address = $this->addressRow($message, make: false);

        if ($address === null) {
            return;
        }

        // Read first, and kept to the day, since proof is counted in days: on
        // MySQL the update locks the row before its check, and would wait on
        // a freeze holding its recipients' rows. A failure since the proof
        // makes the next one news.
        $proven = $address->proven_at;
        $failedSince = $proven !== null && $address->failed_at?->greaterThanOrEqualTo($proven) === true;

        if ($proven === null || ($at->greaterThan($proven) && ($proven->lessThan(Engagement::today()) || $failedSince))) {
            $this->onAddress($message, $address)
                ->where(fn (Builder $query): Builder => $query->whereNull('proven_at')->orWhere('proven_at', '<', $at))
                ->update(['proven_at' => $at, 'proven_by' => $by->value]);
        }

        // The email's own, which a row from before the 1.1 migration doesn't
        // hold until a check reads it.
        $name = Address::parse((string) $message->email)->storedDomain();

        if ($name === null) {
            return;
        }

        // Read first, as almost every domain takes mail, and gmail.com's row
        // would otherwise be locked by every delivery.
        $domain = Domain::query()->toBase()->where('domain', $name)->first(['id', 'state', 'dead_at']);

        if ($domain !== null) {
            static::reopen($domain, $at);
        }
    }

    /**
     * Whether mail reaching the domain then undoes its death: it was found
     * dead, or dead once, before then.
     *
     * @param  object{id: int|string, state: string, dead_at: ?string}  $domain  a plain row
     */
    public static function reopens(object $domain, CarbonInterface $at): bool
    {
        $deadAt = (string) $domain->dead_at;

        return in_array($domain->state, static::DEAD_STATES, true) && $deadAt !== '' && $deadAt < $at->format('Y-m-d H:i:s');
    }

    /**
     * A domain found to take no mail (dead, or dead once) that mail reached
     * after it was found so is unknown again, and due, so it is looked up
     * before anyone on it is left out: written only while the row is as
     * read. Whether it was.
     *
     * @param  object{id: int|string, state: string, dead_at: ?string}  $domain  a plain row
     */
    public static function reopen(object $domain, CarbonInterface $at): bool
    {
        if (! static::reopens($domain, $at)) {
            return false;
        }

        return Domain::query()
            ->whereKey($domain->id)
            ->where('state', $domain->state)
            ->where('dead_at', $domain->dead_at)
            ->update(['state' => DomainState::Unknown, 'reason' => null, 'dead_at' => null, 'check_after' => null, 'unknown_count' => 0, 'updated_at' => now()]) > 0;
    }

    /**
     * The message's risk group, read raw: an app that hasn't run the 1.1
     * migration has no such column, which strict models refuse to read.
     */
    public static function riskGroup(CampaignMessage $message): ?string
    {
        $group = $message->getAttributes()['risk_group'] ?? null;

        return is_string($group) ? $group : null;
    }

    /**
     * A final failure about the mailbox is the address's latest, with its
     * enhanced status code, on its own row, only ever moving forward.
     */
    protected function failedAddress(CampaignMessage $message, DeliveryFailure $failure, ?string $status, bool $noMail, CarbonInterface $at): void
    {
        // One saying the domain takes no mail is the domain's: it comes back
        // with the domain.
        if ($noMail || ! in_array($failure, static::MAILBOX_FAILURES, true)) {
            return;
        }

        $address = $this->addressRow($message, make: false);

        if ($address === null || ($address->failed_at instanceof CarbonInterface && $address->failed_at->greaterThanOrEqualTo($at))) {
            return;
        }

        $this->onAddress($message, $address)
            ->where(fn (Builder $query): Builder => $query->whereNull('failed_at')->orWhere('failed_at', '<', $at))
            ->update(['failed_at' => $at, 'failure_status' => $status]);
    }

    /**
     * The address's own row, only while it still holds the address the
     * email went to and the email still names it: an address change or a
     * person forgotten since the job read them would otherwise give one
     * address's news to another, or bring back what leaving cleared.
     *
     * @return Builder<Subscriber>
     */
    protected function onAddress(CampaignMessage $message, Subscriber $address): Builder
    {
        return Subscriber::query()
            ->whereKey($address->id)
            ->where('email', $message->email)
            ->whereExists(CampaignMessage::query()->selectRaw('1')->whereKey($message->id)->whereNotNull('email'));
    }

    /**
     * What a final failure says about the domain. One the driver read as
     * "this domain takes no mail" is the first of the two answers that make
     * a domain dead, never the second: only a lookup confirms it, so the
     * check's run counts everyone a death leaves out. Any other bounce on a
     * domain not looked up for a day has it looked up at the next check.
     * Each is news only when it came after the last lookup (a domain never
     * looked up takes either), and is written only while the row is as
     * read; a domain with no row is left to the check, which makes it.
     */
    protected function failedDomain(CampaignMessage $message, DeliveryFailure $failure, bool $noMail, CarbonInterface $at): void
    {
        $name = $message->email === null ? null : Address::parse($message->email)->storedDomain();

        if ($name === null || ! ($noMail || in_array($failure, [DeliveryFailure::HardBounce, DeliveryFailure::SoftBounce], true))) {
            return;
        }

        $domain = Domain::query()->toBase()->where('domain', $name)->first(['id', 'state', 'checked_at', 'dead_at', 'check_after']);
        $when = $at->format('Y-m-d H:i:s');

        if ($domain === null || ($domain->checked_at !== null && (string) $domain->checked_at >= $when)) {
            return;
        }

        $query = Domain::query()
            ->whereKey($domain->id)
            ->where('state', $domain->state)
            ->where(fn (Builder $query): Builder => $domain->checked_at === null ? $query->whereNull('checked_at') : $query->where('checked_at', $domain->checked_at))
            ->where(fn (Builder $query): Builder => $domain->dead_at === null ? $query->whereNull('dead_at') : $query->where('dead_at', $domain->dead_at));

        // A domain found dead, once or twice, waits for its own next lookup.
        if ($noMail) {
            if (in_array($domain->state, [DomainState::Mail->value, DomainState::AddressOnly->value, DomainState::Unknown->value], true)) {
                $query->update([
                    'state' => DomainState::DeadOnce,
                    'dead_at' => $at,
                    'check_after' => $at->copy()->addHours(DomainCheck::DAY_HOURS),
                    'updated_at' => now(),
                ]);
            }

            return;
        }

        $stale = $domain->checked_at !== null && (string) $domain->checked_at < now()->subHours(static::RECHECK_AFTER_HOURS)->format('Y-m-d H:i:s');

        if ($stale && ($domain->check_after === null || (string) $domain->check_after > now()->format('Y-m-d H:i:s'))) {
            $query->update(['check_after' => now(), 'updated_at' => now()]);
        }
    }

    /**
     * An enhanced status code (RFC 3463) as a driver read it, or null.
     */
    public static function enhancedStatus(mixed $status): ?string
    {
        return is_string($status) && preg_match('/^[245]\.\d{1,3}\.\d{1,3}$/', $status) === 1 ? $status : null;
    }

    /**
     * The failure the provider reported last about the message before this
     * one: what it was still trying through when it gave up.
     */
    protected function lastFailure(CampaignMessage $message, ProviderEvent $event): ?DeliveryFailure
    {
        $previous = ProviderEvent::query()
            ->where('message_id', $message->id)
            ->where('type', FeedbackType::Failed)
            ->whereKeyNot($event->id)
            ->where('occurred_at', '<=', $event->occurred_at)
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->first(['id', 'payload']);

        return DeliveryFailure::tryFrom((string) ($previous?->payload['failure'] ?? ''));
    }

    /**
     * A spam report blocks the address and opts the person out of all the
     * app's marketing. Mail an address change moved blocks only the old
     * address: whoever reads it now may not be the person.
     */
    protected function complained(CampaignMessage $message, ProviderEvent $event, CarbonInterface $at): AppliedFeedback
    {
        $first = CampaignMessage::query()
            ->whereKey($message->id)
            ->whereNull('complained_at')
            ->update(['complained_at' => $at, 'updated_at' => now()]) > 0;

        $context = $this->context(static::COMPLAINT, $event, $message);

        $this->blockAddress($message, BlockReason::Complaint, $context);

        if ($this->isPersonsAddress($message) && $message->subscriber !== null) {
            $this->optOut->execute($message->subscriber, $context);
        }

        return new AppliedFeedback($message->campaign_id, complained: $first);
    }

    /**
     * The provider's own unsubscribe link opts the person out like the
     * package's own, counted against the email when it did.
     */
    protected function unsubscribed(CampaignMessage $message, ProviderEvent $event): AppliedFeedback
    {
        $unsubscribed = $this->unsubscribe->execute($message, $this->context(UnsubscribeAction::PROVIDER, $event, $message));

        return new AppliedFeedback($message->campaign_id, unsubscribed: $unsubscribed);
    }

    /**
     * A person's open: the email's first, and the person's latest. Machines
     * (Apple's privacy prefetch, scanners, and anything that opened it as it
     * arrived, Gmail's proxy included) count for nothing, but any that may
     * be the person's mail app fetching the images is noted: it can show
     * them that copy without loading the pixel again, so the email left
     * unopened isn't an ignored one (Engagement::ignoredEmails()). A scanner
     * checking the email as it arrived hides nothing.
     */
    protected function opened(CampaignMessage $message, ProviderEvent $event, CarbonInterface $at): AppliedFeedback
    {
        if (! $event->is_bot && $this->withinSecondsOfArrival($message, $event, static::PREFETCH_SECONDS)) {
            $event->forceFill(['is_bot' => true])->save();
        }

        if (! $event->is_bot) {
            $this->engaged($message, 'opened_at', 'last_opened_at', $at);
            $this->proved($message, $at, ProofSource::Opened);
        } elseif (($event->payload['bot'] ?? null) !== HitClassifier::GENERIC || ! $this->withinSecondsOfArrival($message, $event, static::CHECKED_SECONDS)) {
            $message->readingUnknown($at);
        } else {
            return new AppliedFeedback($message->campaign_id);
        }

        $unseen = Campaign::query()->whereKey($message->campaign_id)->whereNull('pixel_seen_at')->toBase();

        // Read first: on MySQL the update would lock the campaign's row
        // before its check, for every open after the first. Its updated_at
        // stays: nothing about the campaign changed.
        if ((clone $unseen)->exists()) {
            $unseen->update(['pixel_seen_at' => $at]);
        }

        return new AppliedFeedback($message->campaign_id);
    }

    /**
     * A person's click: the email's first, and the person's latest. A click a
     * link scanner made is marked as a machine's; a click on the package's own
     * pages (unsubscribe, confirmation, web version) is no engagement, since
     * an unsubscribe would otherwise lift a tier or end a sunset.
     */
    protected function clicked(CampaignMessage $message, ProviderEvent $event, CarbonInterface $at): AppliedFeedback
    {
        if (! $event->is_bot && $this->isScanner($message, $event)) {
            $event->forceFill(['is_bot' => true])->save();
        }

        $url = $event->payload['url'] ?? null;

        if (! $event->is_bot && ! (is_string($url) && static::isOwnPage($url))) {
            $this->engaged($message, 'clicked_at', 'last_clicked_at', $at);
        }

        // A person who clicks the unsubscribe link got the email too.
        if (! $event->is_bot) {
            $this->proved($message, $at, ProofSource::Clicked);
        }

        return new AppliedFeedback($message->campaign_id);
    }

    /**
     * Whether a stored link leads to one of the package's own pages, whose
     * token the store replaced with {token}.
     */
    public static function isOwnPage(string $url): bool
    {
        return preg_match('#/campaigns/[ucv]/\{token\}(?:[/?\#]|$)#', $url) === 1;
    }

    /**
     * A click right as the email arrived (or before), or beside a click on
     * another of its links: a scanner checking the email, not a person
     * reading it. Clicks wait a minute before they are applied, so a burst's
     * later clicks are stored by the time its first is checked.
     */
    protected function isScanner(CampaignMessage $message, ProviderEvent $event): bool
    {
        if ($this->withinSecondsOfArrival($message, $event, static::SCANNER_SECONDS)) {
            return true;
        }

        $url = $event->payload['url'] ?? null;

        return ProviderEvent::query()
            ->where('message_id', $message->id)
            ->where('type', FeedbackType::Clicked)
            ->whereKeyNot($event->id)
            ->whereBetween('occurred_at', [
                $event->occurred_at->copy()->subSeconds(static::BURST_SECONDS),
                $event->occurred_at->copy()->addSeconds(static::BURST_SECONDS),
            ])
            ->get(['id', 'payload'])
            ->contains(fn (ProviderEvent $sibling): bool => ($sibling->payload['url'] ?? null) !== $url);
    }

    /**
     * Whether the event came at most $seconds after the email arrived, or
     * before it did. Without a delivery (a driver that reads nothing back
     * never reports one), the email arrived when it was sent; an email that
     * was neither (its send unclear) has nothing to count from.
     */
    protected function withinSecondsOfArrival(CampaignMessage $message, ProviderEvent $event, int $seconds): bool
    {
        $arrived = $message->delivered_at ?? $message->sent_at;

        return $arrived !== null && $arrived->diffInSeconds($event->occurred_at) <= $seconds;
    }

    /**
     * A person read the email: its first open or click is the earliest one
     * seen, and the person's own date moves forward only, which is all it
     * takes to lift their tier or end a sunset. Mail of a person who left
     * (its address gone) records nothing about them.
     */
    protected function engaged(CampaignMessage $message, string $messageColumn, string $subscriberColumn, CarbonInterface $at): void
    {
        CampaignMessage::query()
            ->whereKey($message->id)
            ->where(fn (Builder $query): Builder => $query->whereNull($messageColumn)->orWhere($messageColumn, '>', $at))
            ->update([$messageColumn => $at, 'updated_at' => now()]);

        $latest = $message->subscriber?->getAttribute($subscriberColumn);

        // Read first, as most opens and clicks repeat one already counted:
        // on MySQL the update would lock the row before its check.
        if ($message->email === null || $message->subscriber_id === null || ($latest instanceof CarbonInterface && $latest->greaterThanOrEqualTo($at))) {
            return;
        }

        Subscriber::query()
            ->whereKey($message->subscriber_id)
            ->where(fn (Builder $query): Builder => $query->whereNull($subscriberColumn)->orWhere($subscriberColumn, '<', $at))
            ->update([$subscriberColumn => $at, 'updated_at' => now()]);
    }

    /**
     * One soft bounce against the address; the limit in a row blocks it.
     */
    protected function softBounce(CampaignMessage $message, ConsentContext $context): void
    {
        $address = $this->addressRow($message, make: false);

        if ($address === null) {
            return;
        }

        $counted = Subscriber::query()
            ->whereKey($address->id)
            ->whereNull('blocked_at')
            ->increment('soft_bounces', 1, ['updated_at' => now()]);

        if ($counted === 0) {
            return;
        }

        $count = (int) Subscriber::query()->whereKey($address->id)->value('soft_bounces');

        if ($count >= static::SOFT_BOUNCE_LIMIT) {
            $this->block->execute($address, BlockReason::SoftBounces, $context->withMeta(['soft_bounces' => $count]));
        }
    }

    protected function blockAddress(CampaignMessage $message, BlockReason $reason, ConsentContext $context): void
    {
        $address = $this->addressRow($message, make: true);

        if ($address !== null) {
            $this->block->execute($address, $reason, $context);
        }
    }

    /**
     * Whether the message went to the address its subscriber holds: false
     * for mail an address change moved to the person's new row, which keeps
     * the old address, and for mail whose address was forgotten with its
     * person, since which address it went to is unknown then.
     */
    protected function isPersonsAddress(CampaignMessage $message): bool
    {
        return $message->subscriber !== null && $message->email === $message->subscriber->email;
    }

    /**
     * The row of the address the message went to: its subscriber's, unless
     * an address change moved it there, or the person is gone; then the old
     * address's own row, made holding only the address when $make, so a
     * block stays with the address. Null when the message's address was
     * forgotten with its person: its row is suppressed already.
     */
    protected function addressRow(CampaignMessage $message, bool $make): ?Subscriber
    {
        if ($this->isPersonsAddress($message)) {
            return $message->subscriber;
        }

        if ($message->email === null) {
            return null;
        }

        return Subscriber::findByEmail($message->email)
            ?? ($make ? Rows::firstOrCreate(Subscriber::query(), ['email' => $message->email]) : null);
    }

    protected function context(string $source, ProviderEvent $event, CampaignMessage $message): ConsentContext
    {
        return new ConsentContext(source: $source, meta: [
            'event' => $event->provider_event_id,
            'message' => $message->uuid,
        ]);
    }
}
