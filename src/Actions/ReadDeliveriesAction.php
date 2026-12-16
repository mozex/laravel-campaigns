<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Actions;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Mozex\Campaigns\Addresses\Address;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Contracts\Drivers\ReadsDeliveries;
use Mozex\Campaigns\Enums\DeliveryFailure;
use Mozex\Campaigns\Enums\ProofSource;
use Mozex\Campaigns\Fetching\Fetcher;
use Mozex\Campaigns\Models\DeliveryRead;
use Mozex\Campaigns\Models\Domain;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Sending\DeliveriesRead;
use Mozex\Campaigns\Sending\Delivery;
use Mozex\Campaigns\Sending\Drivers\DriverManager;
use Mozex\Campaigns\Support\DatabaseErrors;
use Mozex\Campaigns\Support\EmailAddress;
use Mozex\Campaigns\Support\Engagement;
use Mozex\Campaigns\Support\Rows;
use Throwable;

/**
 * Reads the app's other mail (sign-in links, receipts, password resets)
 * from the sending service's logs, for each domain in
 * campaigns.addresses.evidence_domains, and proves the addresses it reached:
 * a delivery moves the address's proof later, a hard bounce its latest
 * failure (MAILBOX_FAILURES), each on the address's own row only while it holds the address,
 * only ever forward. Nothing is blocked (campaigns:import-provider-suppressions
 * does that) and no domain is judged by a failure, which the address
 * checks' lookups decide; a delivery after a domain was found dead reopens
 * it, as a campaign's does.
 *
 * Each driver whose logs reach that mail (ReadsDeliveries, set up) keeps a
 * bookmark per domain: the next run starts there, so each day is read about
 * once. A domain without one is read only by a run by hand, which starts as
 * far back as the logs reach. A run stops after RUN_SECONDS, its bookmark at
 * the last batch it handled, and the next carries on.
 *
 * A dry run reads the same and writes nothing, judging each later batch as
 * the run would after its own writes, so its counts are the run's.
 */
class ReadDeliveriesAction
{
    /**
     * How long a run keeps reading, in seconds, under its schedule's
     * 30-minute overlap lock.
     */
    public const RUN_SECONDS = 1200;

    /**
     * The failures of the app's other mail that count against an address:
     * hard bounces alone. The read can't tell a soft bounce given up on while
     * the service refused the sender, which ApplyFeedbackAction::lastFailure()
     * reads from a campaign email's own events, so a block of the
     * transactional domain would make everyone it mails risky; and a
     * suppressed bounce is the service repeating an old bounce at each send,
     * dated the send, which would undo newer proof every day.
     */
    public const MAILBOX_FAILURES = [DeliveryFailure::HardBounce];

    /**
     * How many deliveries are matched to subscribers in one query.
     */
    protected const BATCH = 500;

    protected float $deadline = 0;

    /**
     * What this run wrote (or, dry, would have), by subscriber id, so a later
     * batch judges each row as it then stands.
     *
     * @var array<int, array{proven_at?: string, failed_at?: string}>
     */
    protected array $written = [];

    /**
     * The latest delivery to each subscriber that proof at most once a day
     * left unwritten, by id: written once a bounce makes it news.
     *
     * @var array<int, string>
     */
    protected array $skipped = [];

    /**
     * The domains this run reopened (or, dry, would have), by name.
     *
     * @var array<string, true>
     */
    protected array $reopened = [];

    public function __construct(
        protected DriverManager $drivers,
    ) {}

    /**
     * The evidence domains as configured, lower-cased.
     *
     * @return list<string>
     *
     * @throws CampaignsException for one that isn't a domain name
     */
    public static function domains(): array
    {
        $domains = [];

        foreach (array_values((array) config('campaigns.addresses.evidence_domains', [])) as $position => $domain) {
            $name = is_string($domain) ? strtolower(trim($domain)) : '';

            if ($name === '') {
                continue;
            }

            if (preg_match(Fetcher::HOST_NAME, $name) !== 1) {
                // By its place, never its text, which an answer would carry.
                throw new CampaignsException('The '.static::ordinal($position + 1).' of campaigns.addresses.evidence_domains isn\'t a domain name. List the domains the app\'s other mail is sent through, such as mg.example.com.');
            }

            $domains[] = $name;
        }

        return array_values(array_unique($domains));
    }

    /**
     * 1st, 2nd, 3rd, 4th, ...
     */
    protected static function ordinal(int $number): string
    {
        $suffix = in_array($number % 100, [11, 12, 13], true) ? 'th' : (['th', 'st', 'nd', 'rd'][$number % 10] ?? 'th');

        return $number.$suffix;
    }

    /**
     * The configured drivers whose logs of the app's other mail can be read
     * now, by name.
     *
     * @return array<string, ReadsDeliveries>
     */
    public function readers(): array
    {
        $readers = [];

        foreach ($this->drivers->names() as $name) {
            // One that can't be built leaves the others read: a setting it
            // refuses is its own note elsewhere, anything else a bug.
            try {
                $driver = $this->drivers->configured($name);
            } catch (CampaignsException) {
                continue;
            } catch (Throwable $exception) {
                report($exception);

                continue;
            }

            $reader = $driver === null ? null : DriverManager::ability($driver, ReadsDeliveries::class);

            if ($reader !== null) {
                $readers[$name] = $reader;
            }
        }

        return $readers;
    }

    /**
     * Reads each domain through each reader: from its bookmark, or as far
     * back as the logs reach for a run by hand, up to the logs' trusted
     * edge. With $only, only that subscriber's address, as far back as the
     * logs reach, and no bookmark is made or moved.
     *
     * @param  list<string>  $domains
     * @param  array<string, ReadsDeliveries>  $readers
     * @return list<DeliveriesRead>
     */
    public function execute(array $domains, array $readers, bool $scheduled, bool $dryRun, ?Subscriber $only = null): array
    {
        $this->deadline = microtime(true) + static::RUN_SECONDS;
        $this->written = $this->skipped = $this->reopened = [];
        $results = [];

        foreach ($readers as $name => $reader) {
            foreach ($domains as $domain) {
                $results[] = $this->readDomain($name, $reader, $domain, $scheduled, $dryRun, $only);
            }
        }

        return $results;
    }

    protected function readDomain(string $name, ReadsDeliveries $reader, string $domain, bool $scheduled, bool $dryRun, ?Subscriber $only): DeliveriesRead
    {
        $read = new DeliveriesRead($name, $domain);
        $reach = now()->subDays($reader->deliveryDays())->addMinute();
        $bookmark = $only === null ? DeliveryRead::query()->where('driver', $name)->where('domain', $domain)->first() : null;

        if ($only === null && $bookmark === null && $scheduled) {
            $read->skipped = 'never read by hand, so the schedule leaves it until someone runs campaigns:read-deliveries';

            return $read;
        }

        $from = $bookmark->read_until ?? $reach;
        $to = $only === null ? now()->subSeconds(ReconcileCampaignsAction::TRUSTED_AFTER) : now();

        if ($from->lessThan($reach)) {
            $read->unreadSince = CarbonImmutable::instance($from);
            $from = $reach;
        }

        $read->from = CarbonImmutable::instance($from);

        if ($from->greaterThanOrEqualTo($to)) {
            $read->reached = CarbonImmutable::instance($to);

            return $read;
        }

        $batch = [];

        try {
            foreach ($reader->deliveriesBetween($domain, $from, $to, $only?->email) as $delivery) {
                $batch[] = $delivery;

                if (count($batch) < static::BATCH) {
                    continue;
                }

                $this->handle($batch, $read, $dryRun, $only);
                $batch = [];

                // Each batch handled is read for good: a run killed later
                // starts after it.
                if ($only === null && ! $dryRun && $read->reachedBatch !== null) {
                    DatabaseErrors::scrubbed('the deliveries read\'s bookmark', fn () => $this->bookmark($name, $domain, $read->reachedBatch));
                }

                if (microtime(true) >= $this->deadline) {
                    $read->stoppedEarly = true;

                    break;
                }
            }

            if ($batch !== []) {
                $this->handle($batch, $read, $dryRun, $only);
            }

            if (! $read->stoppedEarly) {
                $read->reached = CarbonImmutable::instance($to);
            }
        } catch (CampaignsException $exception) {
            $read->error = $exception->getMessage();

            $read->exception = $exception;
        }

        // A read stopped by time or a failure starts again after its last
        // batch; a dry run and one address's read move nothing.
        $until = $read->reached ?? $read->reachedBatch;

        if ($only === null && ! $dryRun && $until !== null) {
            DatabaseErrors::scrubbed('the deliveries read\'s bookmark', fn () => $this->bookmark($name, $domain, $until));
        }

        return $read;
    }

    /**
     * One batch: each address's latest delivery and latest bounce, matched
     * to the rows holding those addresses, each written only when it moves
     * the row's own forward.
     *
     * @param  non-empty-list<Delivery>  $batch
     */
    protected function handle(array $batch, DeliveriesRead $read, bool $dryRun, ?Subscriber $only): void
    {
        $timezone = (string) config('app.timezone');

        /** @var array<string, array{delivered?: CarbonImmutable, failed?: CarbonImmutable, status?: ?string}> $latest */
        $latest = [];

        foreach ($batch as $delivery) {
            if ($delivery->ignored) {
                $read->ignored++;

                continue;
            }

            // A route's forward to a web address: no mailbox to prove.
            if (! str_contains($delivery->recipient, '@')) {
                $read->forwards++;

                continue;
            }

            $address = EmailAddress::normalize($delivery->recipient);

            if ($address === null) {
                $read->unreadable++;

                continue;
            }

            // The service matched one address its own way; only the address
            // itself counts.
            if ($only !== null && $address !== $only->email) {
                continue;
            }

            $at = CarbonImmutable::instance($delivery->occurredAt)->setTimezone($timezone)->startOfSecond();
            $at = $at->greaterThan(now()) ? CarbonImmutable::instance(now())->startOfSecond() : $at;
            $read->addresses[$address] = true;

            if ($delivery->delivered) {
                $read->delivered++;

                if (! isset($latest[$address]['delivered']) || $at->greaterThan($latest[$address]['delivered'])) {
                    $latest[$address]['delivered'] = $at;
                }
            } elseif ($delivery->final && ! $delivery->noMail && in_array($delivery->failure, static::MAILBOX_FAILURES, true)) {
                $read->bounced++;

                if (! isset($latest[$address]['failed']) || $at->greaterThanOrEqualTo($latest[$address]['failed'])) {
                    $latest[$address]['failed'] = $at;
                    $latest[$address]['status'] = ApplyFeedbackAction::enhancedStatus($delivery->enhancedStatus);
                }
            } else {
                $read->other++;
            }
        }

        if ($latest !== []) {
            DatabaseErrors::scrubbed('the deliveries read', function () use ($latest, $read, $dryRun): void {
                $this->prove($latest, $read, $dryRun);
                $this->reopenDomains($latest, $read, $dryRun);
            });
        }

        $last = CarbonImmutable::instance($batch[count($batch) - 1]->occurredAt);

        // Where the next run starts if this one stops here.
        if ($read->reachedBatch === null || $last->greaterThan($read->reachedBatch)) {
            $read->reachedBatch = $last;
        }
    }

    /**
     * @param  array<string, array{delivered?: CarbonImmutable, failed?: CarbonImmutable, status?: ?string}>  $latest
     */
    protected function prove(array $latest, DeliveriesRead $read, bool $dryRun): void
    {
        $rows = static::people()
            ->whereIn('email', array_map('strval', array_keys($latest)))
            ->toBase()
            ->get(['id', 'email', 'proven_at', 'failed_at']);

        $today = Engagement::today()->format('Y-m-d H:i:s');

        foreach ($rows as $row) {
            $id = (int) $row->id;
            $email = (string) $row->email;
            $news = $latest[$email] ?? null;

            if ($news === null) {
                continue;
            }

            $read->matched[$id] = true;
            $proven = $this->written[$id]['proven_at'] ?? ($row->proven_at === null ? null : (string) $row->proven_at);
            $failed = $this->written[$id]['failed_at'] ?? ($row->failed_at === null ? null : (string) $row->failed_at);

            // The bounce first: a delivery after it is news the same day.
            if (isset($news['failed'])) {
                $at = $news['failed']->format('Y-m-d H:i:s');

                if (($failed === null || $at > $failed)
                    && ($dryRun || $this->write($id, $email, 'failed_at', $at, ['failed_at' => $at, 'failure_status' => $news['status'] ?? null]))) {
                    $read->bounces[$id] = true;
                    $this->written[$id]['failed_at'] = $failed = $at;
                }
            }

            // This batch's delivery, or an earlier one the day's proof left
            // unwritten, whichever is later.
            $delivered = isset($news['delivered']) ? $news['delivered']->format('Y-m-d H:i:s') : null;
            $at = max($delivered ?? '', $this->skipped[$id] ?? '');

            if ($at === '') {
                continue;
            }

            $failedSince = $proven !== null && $failed !== null && $failed >= $proven;

            if ($proven !== null && ($at <= $proven || ($proven >= $today && ! $failedSince))) {
                if ($at > $proven) {
                    $this->skipped[$id] = $at;
                }

                continue;
            }

            if ($dryRun || $this->write($id, $email, 'proven_at', $at, ['proven_at' => $at, 'proven_by' => ProofSource::AppMail->value])) {
                if (! isset($read->newlyProven[$id])) {
                    $proven === null ? $read->newlyProven[$id] = true : $read->proofMoved[$id] = true;
                }

                $this->written[$id]['proven_at'] = $at;
                unset($this->skipped[$id]);
            }
        }
    }

    /**
     * One conditional update on the address's own row: still holding the
     * address, still someone's, and its column still earlier.
     *
     * @param  array<string, ?string>  $values
     */
    protected function write(int $id, string $email, string $column, string $at, array $values): bool
    {
        return static::people()
            ->whereKey($id)
            ->where('email', $email)
            ->where(fn (Builder $query): Builder => $query->whereNull($column)->orWhere($column, '<', $at))
            ->update($values) > 0;
    }

    /**
     * A delivery after a domain was found to take no mail shows the lookup
     * was wrong: the domain is looked up again before anyone on it is left
     * out, as ApplyFeedbackAction::proved() does for a campaign's.
     *
     * @param  array<string, array{delivered?: CarbonImmutable, failed?: CarbonImmutable, status?: ?string}>  $latest
     */
    protected function reopenDomains(array $latest, DeliveriesRead $read, bool $dryRun): void
    {
        $reached = [];

        foreach ($latest as $address => $news) {
            $name = isset($news['delivered']) ? Address::parse((string) $address)->storedDomain() : null;

            if ($name !== null && (! isset($reached[$name]) || $news['delivered']->greaterThan($reached[$name]))) {
                $reached[$name] = $news['delivered'];
            }
        }

        if ($reached === []) {
            return;
        }

        $domains = Domain::query()
            ->toBase()
            ->whereIn('domain', array_map('strval', array_keys($reached)))
            ->whereIn('state', ApplyFeedbackAction::DEAD_STATES)
            ->get(['id', 'domain', 'state', 'dead_at']);

        foreach ($domains as $domain) {
            $name = (string) $domain->domain;
            $at = $reached[$name] ?? null;

            if ($at === null || isset($this->reopened[$name]) || ! ApplyFeedbackAction::reopens($domain, $at)) {
                continue;
            }

            if ($dryRun || ApplyFeedbackAction::reopen($domain, $at)) {
                $read->domainsReopened++;
                $this->reopened[$name] = true;
            }
        }
    }

    /**
     * Subscribers the evidence may be written on: linked to an app record
     * or on a list. A row kept only for its opt-out or block belongs to a
     * person who left, whose proof leaving cleared.
     *
     * @return Builder<Subscriber>
     */
    protected static function people(): Builder
    {
        return Subscriber::query()->where(fn (Builder $query): Builder => $query
            ->whereNotNull('subscribable_type')
            ->orWhereHas('subscriptions'));
    }

    /**
     * Moves the domain's bookmark forward to $until, making it on a first
     * run, in the app's timezone, as stored timestamps are.
     */
    protected function bookmark(string $driver, string $domain, CarbonInterface $until): void
    {
        $until = CarbonImmutable::instance($until)->setTimezone((string) config('app.timezone'));

        $row = Rows::firstOrCreate(DeliveryRead::query(), ['driver' => $driver, 'domain' => $domain]);

        DeliveryRead::query()
            ->whereKey($row->id)
            ->where(fn (Builder $query): Builder => $query->whereNull('read_until')->orWhere('read_until', '<', $until))
            ->toBase()
            ->update(['read_until' => $until, 'updated_at' => now()]);
    }
}
