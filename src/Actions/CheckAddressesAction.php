<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Actions;

use Closure;
use Generator;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Mozex\Campaigns\Addresses\Address;
use Mozex\Campaigns\Addresses\AddressRules;
use Mozex\Campaigns\Addresses\AddressScope;
use Mozex\Campaigns\Addresses\CheckResult;
use Mozex\Campaigns\Addresses\DomainCheck;
use Mozex\Campaigns\Addresses\DomainMarks;
use Mozex\Campaigns\Addresses\InboxTally;
use Mozex\Campaigns\Addresses\Verdicts;
use Mozex\Campaigns\Addresses\VerdictTally;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Enums\AddressState;
use Mozex\Campaigns\Enums\AddressVerdict;
use Mozex\Campaigns\Enums\DeliveryFailure;
use Mozex\Campaigns\Enums\ProofSource;
use Mozex\Campaigns\Enums\SubscriptionStatus;
use Mozex\Campaigns\Enums\Throwaway;
use Mozex\Campaigns\Events\AddressesUndeliverableEvent;
use Mozex\Campaigns\Models\AddressRun;
use Mozex\Campaigns\Models\CampaignMessage;
use Mozex\Campaigns\Models\Domain;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Models\Subscription;
use Mozex\Campaigns\Sending\Feedback;
use Mozex\Campaigns\Support\AfterCommit;
use Mozex\Campaigns\Support\DatabaseErrors;
use stdClass;
use Throwable;

/**
 * Reads what can be known about subscribers' addresses without mailing
 * them, for whom the scope says, and writes it beside them: facts only,
 * from which the verdict on each address follows (Addresses\Verdicts).
 *
 * Three passes. The addresses first, since they ask nothing of the network:
 * each one new, changed or read by other rules is read by the address
 * checks, and its row gets the domain and Gmail inbox it lacks. Every row
 * is held against its own address, so one changed by code that doesn't know
 * these columns (a query, a model loaded before they were written, a worker
 * still on an older version) is read again too. Then the domains due a
 * lookup, in batches each behind a canary, until the time runs out: what is
 * left stays due. Then the marks the lists give every domain, looked up now
 * or not.
 *
 * The addresses pass also runs by itself over the rows no check has read
 * yet (unread()), so a sign-up needn't wait for the daily run.
 *
 * Without $write it reads and looks up the same and keeps nothing, the
 * domains' answers in memory, and counts what the same run would. Every
 * write is short and stands by itself, so a run may be stopped anywhere and
 * run again, and it lands only on the row as it was read: an address or a
 * domain that changed meanwhile is left for the next run. People made
 * undeliverable are counted with the write that did it, so a run stopped
 * half way keeps its count and two runs at once count nobody twice. No
 * message here names an address, but a database error's does, so callers
 * pass it through DatabaseErrors::scrubbed().
 */
class CheckAddressesAction
{
    /**
     * Rows read at a time.
     */
    protected const CHUNK = 500;

    /**
     * Addresses written in one transaction: few, so an app's save of one of
     * them waits for milliseconds.
     */
    protected const WRITES = 100;

    /**
     * Tries at a block of addresses another writer's lock got in the way of.
     */
    protected const ATTEMPTS = 3;

    /**
     * More people than this many, and than this percentage of everyone not
     * opted out, blocked or sunset, made undeliverable by one run are told
     * of (AddressesUndeliverableEvent).
     */
    public const TOLD_OVER = 100;

    public const TOLD_OVER_PERCENT = 1;

    /**
     * The people this run made undeliverable only because their domain took
     * no mail when it found them, by domain.
     *
     * @var array<string, int>
     */
    protected array $through = [];

    /**
     * Why each domain takes no mail, as the run found it.
     *
     * @var array<string, string>
     */
    protected array $deadBecause = [];

    /**
     * What the rows don't say of who is on a domain, by domain (correct()).
     *
     * @var array<string, int>
     */
    protected array $corrections = [];

    /**
     * The latest time this run found mail reached an address on each
     * domain, from the messages it read.
     *
     * @var array<string, string>
     */
    protected array $provenOn = [];

    /**
     * The rows whose stored proof this run clears or moves to another
     * domain, which the database must not count under the one they held.
     *
     * @var list<int>
     */
    protected array $cleared = [];

    public function __construct(
        protected AddressRules $rules,
        protected DomainCheck $check,
        protected DomainMarks $marks,
    ) {}

    /**
     * @param  bool  $byHand  whether a person started it, rather than the schedule
     * @param  ?int  $seconds  how long it may look domains up (default: campaigns.addresses.minutes)
     * @param  ?AddressRun  $run  the row of a run asked for, which this one fills in; else it makes its own
     * @param  ?Closure(int, int): void  $progress  told how many of the domains due were looked up, after each batch
     *
     * @throws CampaignsException when campaigns.addresses holds something that can't be used, or a part of the audience is gone
     */
    public function execute(
        bool $write,
        ?AddressScope $scope = null,
        bool $byHand = true,
        ?int $seconds = null,
        ?AddressRun $run = null,
        ?Closure $progress = null,
    ): CheckResult {
        $scope ??= AddressScope::everyone();

        if ($write && $scope->kind !== null) {
            $run ??= AddressRun::query()->create(['by_hand' => $byHand, 'scope' => $scope->kind, 'started_at' => now()]);
        }

        $result = new CheckResult;

        try {
            $this->run($write, $scope, $seconds ?? static::minutes() * 60, $result, $run, $progress);
        } catch (Throwable $exception) {
            // Its row would otherwise read as running for an hour.
            rescue(fn () => $run?->fail($exception), report: false);
            $this->tell($result, $run);

            throw $exception;
        }

        $this->tell($result, $run);

        return $result;
    }

    /**
     * Reads the addresses no check has read, such as a sign-up's, an
     * import's or one just changed, and gives each domain never seen a row,
     * due a lookup at the next run. Nothing is looked up, so it takes
     * moments. It leaves a run's row only when it made so many people
     * undeliverable that the app is told, stopped by an error or not.
     * Returns how many it read.
     *
     * Its caller asks AddressRun::startedByHand() first, as the daily run
     * does.
     *
     * @throws CampaignsException when campaigns.addresses holds something that can't be used
     */
    public function unread(): int
    {
        $this->forget();
        $result = new CheckResult;
        $started = now();

        $run = fn (): AddressRun => AddressRun::query()->create([
            'by_hand' => false,
            'scope' => AddressRun::AUDIENCE,
            'addresses' => $result->read,
            'newly_undeliverable' => $result->newlyUndeliverable,
            'started_at' => $started,
        ]);

        try {
            $domains = $this->addresses(
                Subscriber::query()->whereNull('address_checked_at')->select(static::columns())->toBase(),
                [], true, new VerdictTally([]), new InboxTally([]), $result, null,
            );
            $this->due(array_map(strval(...), array_keys($domains)), true);
        } catch (Throwable $exception) {
            $this->tell($result, function () use ($run, $exception): AddressRun {
                $stopped = $run();
                $stopped->fail($exception);

                return $stopped;
            });

            throw $exception;
        }

        $this->tell($result, fn (): AddressRun => tap($run(), fn (AddressRun $run) => $run->update(['finished_at' => now()])));

        return $result->read;
    }

    /**
     * Forgets what an earlier run of this instance found.
     */
    protected function forget(): void
    {
        $this->through = $this->deadBecause = $this->corrections = $this->provenOn = $this->cleared = [];
    }

    /**
     * Tells the app of a run that made far more people undeliverable than a
     * day brings, whether it ended or stopped with an error: they are left
     * out of campaigns, and no later run counts them again. What stops it
     * from telling is reported and never fails the run.
     *
     * @param  AddressRun|(Closure(): AddressRun)|null  $run  the run, or what makes its row once there is something to tell
     */
    protected function tell(CheckResult $result, AddressRun|Closure|null $run): void
    {
        if ($run === null || $result->newlyUndeliverable <= static::TOLD_OVER) {
            return;
        }

        rescue(function () use ($result, $run): void {
            $among = DatabaseErrors::scrubbed('counting the people the address check is about', fn (): int => Subscriber::query()->notStopped()->count());

            if ($result->newlyUndeliverable <= $among * static::TOLD_OVER_PERCENT / 100) {
                return;
            }

            $run = $run instanceof Closure ? $run() : $run;
            $reasons = $result->undeliverableBy;
            arsort($reasons);

            AfterCommit::dispatch($run->getConnection(), new AddressesUndeliverableEvent($run, $result->newlyUndeliverable, $reasons, $among));
        });
    }

    /**
     * @param  ?Closure(int, int): void  $progress
     */
    protected function run(bool $write, AddressScope $scope, int $seconds, CheckResult $result, ?AddressRun $run, ?Closure $progress): void
    {
        $lists = $scope->lists();
        $this->forget();
        $this->marks->prepare();

        foreach ($lists as $key) {
            $result->lists[$key] = ['people' => 0, 'undeliverable_before' => 0, 'undeliverable_after' => 0, 'unconfirmed' => 0, 'inbox_stopped' => 0, 'inbox_repeated' => 0];
        }

        $tally = new VerdictTally($lists);
        $inboxes = new InboxTally($lists);
        $people = $this->addresses($scope->query()->select(static::columns())->toBase(), array_keys($lists), $write, $tally, $inboxes, $result, $run);
        $looked = $this->lookUp(array_map(strval(...), array_keys($people)), $write, $seconds, $result, $run, $progress);
        $this->mark($people, $looked, $write, $tally, $result, $run);
        $tally->settleRest($result);
        $this->stopElsewhere($scope, $inboxes);
        $inboxes->settle($result);

        $run?->update([
            'audience' => null,
            'addresses' => $result->read,
            'domains' => $result->lookedUp,
            'domains_left' => $result->left,
            'canary_failed' => $result->canaryFailed,
            'finished_at' => now(),
        ]);
    }

    /**
     * The columns a run reads of each subscriber.
     *
     * @return list<string>
     */
    protected static function columns(): array
    {
        return array_values(array_unique(['id', 'opted_out_at', 'blocked_at', ...AddressRules::READ_COLUMNS, ...Verdicts::addressColumns()]));
    }

    /**
     * How long one run may look domains up (campaigns.addresses.minutes).
     */
    public static function minutes(): int
    {
        $minutes = config('campaigns.addresses.minutes');

        return is_numeric($minutes) ? max(1, (int) $minutes) : 60;
    }

    /**
     * The people on each domain that can be looked up.
     *
     * @param  list<int>  $listIds  the lists whose people are counted apart
     * @return array<string, int>
     */
    protected function addresses(Builder $subscribers, array $listIds, bool $write, VerdictTally $tally, InboxTally $inboxes, CheckResult $result, ?AddressRun $run): array
    {
        $leavesOut = Verdicts::leavesOut();
        $rules = $this->rules->fingerprint();
        $people = [];

        // Plain rows: a model for each would cost more than the checks.
        $subscribers->chunkById(static::CHUNK, function (Collection $rows) use ($rules, $leavesOut, $listIds, $write, $tally, $inboxes, $result, $run, &$people): void {
            $addresses = $rows->mapWithKeys(fn (object $row): array => [(int) $row->id => Address::parse((string) $row->email)])->all();
            $this->findDomains([...$rows->pluck('domain')->all(), ...array_map(fn (Address $address): ?string => $address->storedDomain(), $addresses)], $tally);
            $counted = $this->counted(array_keys($addresses), $listIds);
            $unread = $rows->filter(fn (object $row): bool => ! $this->rules->haveRead($row, $addresses[(int) $row->id]))->keyBy(fn (object $row): int => (int) $row->id);
            $mail = $this->mail($unread);
            $changes = [];

            foreach ($rows as $row) {
                $address = $addresses[(int) $row->id];
                $domain = $address->storedDomain();
                $own = $after = Verdicts::ofAddress($row, $tally->provider($row->domain));
                // By the domain the row holds, which an address changed by a
                // query has left.
                $before = $tally->asFound($row->domain, $own);
                $result->people++;

                if ($domain !== null) {
                    $people[$domain] = ($people[$domain] ?? 0) + 1;
                }

                if ($unread->has((int) $row->id)) {
                    $read = $this->rules->read($address);
                    $result->address($read['state'], $read['reasons']);
                    // Facts kept for another address, which a query changed
                    // since: what showed mail reached it is about that one.
                    $stale = $row->address_checksum !== null && (int) $row->address_checksum !== $address->checksum();
                    $found = $mail[(int) $row->id] ?? [];

                    $values = [
                        'domain' => $domain,
                        'inbox' => $address->inbox(),
                        'address_state' => $read['state']->value,
                        'address_reasons' => json_encode($read['reasons']),
                        'address_rules' => $rules,
                        'address_checksum' => $address->checksum(),
                        'address_checked_at' => now(),
                        ...$stale ? Subscriber::UNPROVEN : [],
                    ];
                    $proof = static::later($stale ? null : $row->proven_at, $found['proven_at'] ?? null);
                    $after = Verdicts::ofAddress((object) [
                        ...$values,
                        'proven_at' => $proof,
                        'failed_at' => static::later($stale ? null : $row->failed_at, $found['failed_at'] ?? null),
                        'real_person_at' => $stale ? null : $row->real_person_at,
                        // It counts for the address it was about alone, by
                        // the checksum just read.
                        'validation' => $row->validation ?? null,
                        'validation_checksum' => $row->validation_checksum ?? null,
                        'validated_at' => $row->validated_at ?? null,
                    ], $tally->provider($domain));
                    $this->proven($domain, $proof);

                    // Its stored proof is about to move with it, or go: the
                    // database half of recentlyProven() must not find it
                    // under the domain it held.
                    if ($row->proven_at !== null && ($stale || ($row->domain !== null && $row->domain !== $domain))) {
                        $this->cleared[] = (int) $row->id;
                    }

                    $changes[] = [
                        'row' => $row,
                        'values' => $values,
                        'stale' => $stale,
                        'mail' => $found,
                        'left_out' => isset($counted[(int) $row->id])
                            && $before !== AddressVerdict::Undeliverable
                            && $tally->asFound($domain, $after) === AddressVerdict::Undeliverable,
                        // Its domain alone does it, which this run's lookup
                        // may yet take back.
                        'through' => $after === AddressVerdict::Undeliverable ? null : $domain,
                        'because' => $after === AddressVerdict::Undeliverable ? $read['failed_by'] : $this->deadBecause[$domain ?? ''] ?? null,
                    ];

                    if (isset($counted[(int) $row->id])) {
                        // Undeliverable all along, for another reason.
                        $before !== AddressVerdict::Undeliverable || $this->correct($domain, $after, -1);

                        if (! $write) {
                            $this->correct($domain, $after, 1);
                            $this->correct($row->domain, $own, -1);
                        }
                    }
                }

                if (isset($counted[(int) $row->id])) {
                    $tally->add($domain, $before, $after, $counted[(int) $row->id]);
                }

                if ($inboxes->counts() && ($inbox = $address->inbox()) !== null) {
                    if ($row->opted_out_at !== null || $row->blocked_at !== null) {
                        $inboxes->stop($inbox);
                    } elseif (isset($counted[(int) $row->id]) && ! ($leavesOut && $after === AddressVerdict::Undeliverable)) {
                        $inboxes->add($inbox, $counted[(int) $row->id]);
                    }
                }
            }

            foreach (array_chunk($changes, static::WRITES) as $block) {
                $leftOut = $write ? $this->writeAddresses($block) : array_filter($block, fn (array $change): bool => $change['left_out']);
                $this->leftOut(count($leftOut), array_count_values(array_map(fn (array $change): string => $change['because'] ?? 'unknown', $leftOut)), $result, $run);

                foreach ($leftOut as ['through' => $domain]) {
                    if ($domain !== null) {
                        $this->through[$domain] = ($this->through[$domain] ?? 0) + 1;
                    }
                }
            }
        });

        return $people;
    }

    /**
     * Stops the inboxes a row the run isn't about stops, as that row holds
     * them: one no check has read holds none, and stops nothing yet.
     */
    protected function stopElsewhere(AddressScope $scope, InboxTally $inboxes): void
    {
        if (! $inboxes->counts() || $scope->kind === AddressRun::EVERYONE) {
            return;
        }

        Subscriber::query()
            ->whereNotNull('inbox')
            ->where(fn (EloquentBuilder $query): EloquentBuilder => $query->whereNotNull('opted_out_at')->orWhereNotNull('blocked_at'))
            ->whereNotIn('id', $scope->query()->select('id'))
            ->toBase()
            ->select(['id', 'inbox'])
            ->chunkById(static::CHUNK, function (Collection $rows) use ($inboxes): void {
                foreach ($rows as $row) {
                    $inboxes->stop((string) $row->inbox);
                }
            });
    }

    /**
     * What the campaigns' mail showed about each of these addresses: the
     * latest time mail reached it (a delivery, a person's open or click)
     * and the latest final failure about its mailbox, from the messages
     * that went to the address the row holds now, never one an address
     * change left behind.
     *
     * @param  Collection<int, stdClass>  $rows
     * @return array<int, array{proven_at?: string, proven_by?: string, failed_at?: string, failure_status?: ?string}>
     */
    protected function mail(Collection $rows): array
    {
        if ($rows->isEmpty()) {
            return [];
        }

        $emails = $rows->mapWithKeys(fn (object $row): array => [(int) $row->id => (string) $row->email])->all();
        $found = [];

        // A person's opens and clicks only, as the feedback proves them, and
        // none on an email that had failed by then (someone reading its
        // copy in the provider's logs).
        $latest = CampaignMessage::query()->toBase()
            ->whereIntegerInRaw('subscriber_id', array_keys($emails))
            ->whereNotNull('email')
            ->groupBy('subscriber_id', 'email')
            ->select(['subscriber_id', 'email'])
            ->selectRaw('max(delivered_at) as delivered')
            ->selectRaw('max(case when failed_at is null or opened_at < failed_at then opened_at end) as opened')
            ->selectRaw('max(case when failed_at is null or clicked_at < failed_at then clicked_at end) as clicked')
            ->get();

        foreach ($latest as $messages) {
            $id = (int) $messages->subscriber_id;

            if (($emails[$id] ?? null) !== $messages->email) {
                continue;
            }

            foreach (['delivered' => ProofSource::Delivered, 'opened' => ProofSource::Opened, 'clicked' => ProofSource::Clicked] as $column => $by) {
                $at = static::date($messages->{$column});

                if ($at !== null && $at > ($found[$id]['proven_at'] ?? '')) {
                    $found[$id]['proven_at'] = $at;
                    $found[$id]['proven_by'] = $by->value;
                }
            }
        }

        // The latest failure about each mailbox with its code, one saying
        // the domain takes no mail left to the domain.
        $failed = CampaignMessage::query()->toBase()
            ->whereIntegerInRaw('subscriber_id', array_keys($emails))
            ->whereIn('failure_reason', array_map(fn (DeliveryFailure $failure): string => $failure->value, ApplyFeedbackAction::MAILBOX_FAILURES))
            ->whereNotNull('failed_at')
            ->where(fn (Builder $query): Builder => $query->whereNull('failure_no_mail')->orWhere('failure_no_mail', false))
            ->get(['subscriber_id', 'email', 'failed_at', 'failure_status']);

        foreach ($failed as $message) {
            $id = (int) $message->subscriber_id;
            $at = static::date($message->failed_at);

            if (($emails[$id] ?? null) === $message->email && $at !== null && $at > ($found[$id]['failed_at'] ?? '')) {
                $found[$id]['failed_at'] = $at;
                $found[$id]['failure_status'] = $message->failure_status === null ? null : (string) $message->failure_status;
            }
        }

        return $found;
    }

    /**
     * The later of two dates, as the database writes them.
     */
    protected static function later(mixed $one, ?string $other): ?string
    {
        $one = static::date($one);

        return $one === null || ($other !== null && $other > $one) ? $other : $one;
    }

    protected static function date(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? substr($value, 0, 19) : null;
    }

    /**
     * Notes that an address on the domain holds proof from then, which
     * keeps it from being found dead while recent (DomainCheck::settle()):
     * the run that writes nothing knows it only here.
     */
    protected function proven(?string $domain, ?string $at): void
    {
        if ($domain !== null && $at !== null && $at > ($this->provenOn[$domain] ?? '')) {
            $this->provenOn[$domain] = $at;
        }
    }

    /**
     * Keeps what these domains say now, before anything in this run changes
     * them.
     *
     * @param  array<array-key, ?string>  $domains
     */
    protected function findDomains(array $domains, VerdictTally $tally): void
    {
        $names = [];

        foreach ($domains as $domain) {
            if ($domain !== null && ! $tally->knows($domain)) {
                $names[$domain] = true;
            }
        }

        $names = array_map(strval(...), array_keys($names));
        $domains = Verdicts::domains($names);

        foreach ($names as $name) {
            $row = $domains[$name] ?? null;
            $tally->find($name, Verdicts::ofDomain($row), $row === null ? Domain::providerOf($name) : $row->provider);

            if ($row !== null && Verdicts::ofDomain($row) === AddressVerdict::Undeliverable) {
                $this->deadBecause[$name] = (string) ($row->reason ?? $row->state);
            }
        }
    }

    /**
     * Which of the subscribers the verdicts are counted among, with the
     * lists counted apart that each is on.
     *
     * @param  list<int>  $ids
     * @param  list<int>  $listIds
     * @return array<int, list<int>>
     */
    protected function counted(array $ids, array $listIds): array
    {
        $counted = [];

        foreach (Subscriber::query()->whereIntegerInRaw('id', $ids)->notStopped()->toBase()->pluck('id') as $id) {
            $counted[(int) $id] = [];
        }

        $subscriptions = $listIds === [] || $counted === [] ? [] : Subscription::query()
            ->whereIn('list_id', $listIds)
            ->where('status', SubscriptionStatus::Subscribed)
            ->whereIntegerInRaw('subscriber_id', array_keys($counted))
            ->toBase()
            ->get(['subscriber_id', 'list_id']);

        foreach ($subscriptions as $subscription) {
            $counted[(int) $subscription->subscriber_id][] = (int) $subscription->list_id;
        }

        return $counted;
    }

    /**
     * Each row only while it still holds the address that was read and
     * nothing else has read it since: one changed meanwhile would keep the
     * old address's facts for good. A stale row's proof is cleared only as
     * it was read, since news of mail to its new address may have come
     * since. Then what the messages showed, each date only moving forward.
     * Their updated_at stays, since nothing about the person changed.
     * Returns the changes written that made someone undeliverable.
     *
     * @param  list<array{row: object, values: array<string, mixed>, stale: bool, mail: array{proven_at?: string, proven_by?: string, failed_at?: string, failure_status?: ?string}, left_out: bool, through: ?string, because: ?string}>  $block
     * @return list<array{row: object, values: array<string, mixed>, stale: bool, mail: array{proven_at?: string, proven_by?: string, failed_at?: string, failure_status?: ?string}, left_out: bool, through: ?string, because: ?string}>
     */
    protected function writeAddresses(array $block): array
    {
        return (new Subscriber)->getConnection()->transaction(function () use ($block): array {
            $leftOut = [];

            foreach ($block as $change) {
                $row = $change['row'];
                $query = fn (): Builder => Subscriber::query()->toBase()->where('id', $row->id)->where('email', $row->email);
                $written = $query()
                    ->where('address_rules', $row->address_rules)
                    ->where('address_checksum', $row->address_checksum)
                    ->when($change['stale'], function (Builder $query) use ($row): void {
                        foreach (['proven_at', 'failed_at', 'real_person_at'] as $column) {
                            $row->{$column} === null ? $query->whereNull($column) : $query->where($column, $row->{$column});
                        }
                    })
                    ->update($change['values']);

                if ($written === 0) {
                    continue;
                }

                $mail = $change['mail'];

                if (isset($mail['proven_at'])) {
                    $query()->where(fn (Builder $query): Builder => $query->whereNull('proven_at')->orWhere('proven_at', '<', $mail['proven_at']))
                        ->update(['proven_at' => $mail['proven_at'], 'proven_by' => $mail['proven_by'] ?? null]);
                }

                if (isset($mail['failed_at'])) {
                    $query()->where(fn (Builder $query): Builder => $query->whereNull('failed_at')->orWhere('failed_at', '<', $mail['failed_at']))
                        ->update(['failed_at' => $mail['failed_at'], 'failure_status' => $mail['failure_status'] ?? null]);
                }

                if ($change['left_out']) {
                    $leftOut[] = $change;
                }
            }

            return $leftOut;
        }, static::ATTEMPTS);
    }

    /**
     * Counts people this run made undeliverable, in its row at once: a run
     * stopped half way leaves them undeliverable, and no later one would
     * count them. A negative number takes back those found reachable after
     * all.
     *
     * @param  array<string, int>  $reasons  them by why
     */
    protected function leftOut(int $people, array $reasons, CheckResult $result, ?AddressRun $run): void
    {
        if ($people === 0) {
            return;
        }

        $result->newlyUndeliverable += $people;
        $run?->increment('newly_undeliverable', $people);

        foreach ($reasons as $reason => $count) {
            $result->undeliverableBy[$reason] = ($result->undeliverableBy[$reason] ?? 0) + $count;

            if ($result->undeliverableBy[$reason] === 0) {
                unset($result->undeliverableBy[$reason]);
            }
        }
    }

    /**
     * Counts out again, once, the people counted through a domain found
     * dead that takes mail after all.
     */
    protected function takeBack(string $domain, CheckResult $result, ?AddressRun $run): void
    {
        $people = $this->through[$domain] ?? 0;
        $this->leftOut(-$people, [$this->deadBecause[$domain] ?? 'unknown' => -$people], $result, $run);
        unset($this->through[$domain]);
    }

    /**
     * Keeps what onDeadDomain(), which reads the rows, can't see in them: a
     * person undeliverable before for another reason, and in a run that
     * writes nothing, those its writes would have put on the domain or
     * taken off it. Only an address that doesn't fail by itself counts.
     */
    protected function correct(?string $domain, AddressVerdict $address, int $people): void
    {
        if ($domain !== null && ! in_array($address, [AddressVerdict::Unchecked, AddressVerdict::Undeliverable], true)) {
            $this->corrections[$domain] = ($this->corrections[$domain] ?? 0) + $people;
        }
    }

    /**
     * Everyone a domain that died makes undeliverable who wasn't, whether or
     * not this run is about them: no later one finds the domain changed.
     */
    protected function onDeadDomain(string $domain): int
    {
        return Subscriber::query()->notStopped()->where('domain', $domain)->whereNotNull('address_checked_at')
            ->where(fn (EloquentBuilder $query): EloquentBuilder => $query->whereNull('address_state')->orWhere('address_state', '!=', AddressState::Fail)->orWhereNotNull('proven_at'))
            ->count() + ($this->corrections[$domain] ?? 0);
    }

    /**
     * Looks up the domains that are due, those never looked up first, then
     * the longest due. Returns the rows a run that writes nothing would
     * have written, as their columns.
     *
     * @param  list<string>  $domains
     * @param  ?Closure(int, int): void  $progress
     * @return array<string, array<string, mixed>>
     */
    protected function lookUp(array $domains, bool $write, int $seconds, CheckResult $result, ?AddressRun $run, ?Closure $progress): array
    {
        $until = microtime(true) + $seconds;
        $outOfTime = fn (): bool => microtime(true) >= $until;
        $due = $this->due($domains, $write);
        $looked = [];

        foreach (array_chunk($due, DomainCheck::BATCH) as $batch) {
            if ($outOfTime()) {
                break;
            }

            if (! $this->check->canaryAnswers()) {
                $result->canaryFailed = true;

                break;
            }

            $findings = $this->check->look($batch, $outOfTime);
            $names = array_map(strval(...), array_keys($findings));
            $rows = $this->rows($names);
            $proven = $this->recentlyProven($names);

            foreach ($findings as $name => $finding) {
                $domain = $rows[$name] ?? Domain::unchecked((string) $name);
                $before = Verdicts::ofDomain((object) $domain->getAttributes());
                DomainCheck::settle($domain, $finding, now(), isset($proven[(string) $name]));
                $after = Verdicts::ofDomain((object) $domain->getAttributes());

                if (! $write) {
                    $looked[(string) $name] = $domain->getAttributes();
                } elseif (! $this->writeDomain($domain)) {
                    continue;
                }

                if ($after === AddressVerdict::Undeliverable && $before !== $after) {
                    $people = $this->onDeadDomain((string) $name);
                    $this->leftOut($people, [$domain->reason->value ?? $domain->state->value => $people], $result, $run);
                } elseif ($after !== AddressVerdict::Undeliverable) {
                    $this->takeBack((string) $name, $result, $run);
                }
            }

            $result->lookedUp += count($findings);
            $progress?->__invoke($result->lookedUp, count($due));
        }

        $result->left = count($due) - $result->lookedUp;

        return $looked;
    }

    /**
     * The domains among these that mail reached an address on within
     * DomainCheck::PROVEN_DAYS: as each address this run read will hold it,
     * and as the database says for the rest, never by proof this run
     * clears, so a run that writes nothing finds the same.
     *
     * @param  list<string>  $domains
     * @return array<string, true>
     */
    protected function recentlyProven(array $domains): array
    {
        $since = DomainCheck::provenSince()->format('Y-m-d H:i:s');
        $proven = [];

        foreach ($domains as $domain) {
            if (($this->provenOn[$domain] ?? '') >= $since) {
                $proven[$domain] = true;
            }
        }

        $ask = array_values(array_filter($domains, fn (string $domain): bool => ! isset($proven[$domain])));

        $query = Subscriber::query()->toBase()->whereIn('domain', $ask)->where('proven_at', '>=', $since)
            ->when($this->cleared !== [], fn (Builder $query): Builder => $query->whereIntegerNotInRaw('id', collect($this->cleared)));

        foreach ($ask === [] ? [] : $query->distinct()->pluck('domain') as $domain) {
            $proven[(string) $domain] = true;
        }

        return $proven;
    }

    /**
     * The domains due a lookup, in the order they are looked up, a row made
     * for each new one when the run writes.
     *
     * @param  list<string>  $domains
     * @return list<string>
     */
    protected function due(array $domains, bool $write): array
    {
        $now = now()->format('Y-m-d H:i:s');
        $due = [];

        foreach (array_chunk($domains, static::CHUNK) as $chunk) {
            $known = Domain::query()->toBase()->whereIn('domain', $chunk)->pluck('check_after', 'domain')->all();
            $new = [];

            foreach ($chunk as $domain) {
                $after = $known[$domain] ?? null;

                if ($after === null) {
                    $due[$domain] = '';
                } elseif ((string) $after <= $now) {
                    $due[$domain] = (string) $after;
                }

                if (! array_key_exists($domain, $known)) {
                    $new[] = [...Domain::unchecked($domain)->getAttributes(), 'created_at' => $now, 'updated_at' => $now];
                }
            }

            if ($write && $new !== []) {
                // Another run may be making the same ones.
                Domain::query()->insertOrIgnore($new);
            }
        }

        asort($due);

        return array_map(strval(...), array_keys($due));
    }

    /**
     * A domain's answer, only while its row says what it was held against:
     * a run beside this one, or news of a delivery, may have changed it.
     * Returns whether it was written.
     */
    protected function writeDomain(Domain $domain): bool
    {
        return $domain->exists && Domain::query()
            ->whereKey($domain->id)
            ->where('state', $domain->getRawOriginal('state'))
            ->where('checked_at', $domain->getRawOriginal('checked_at'))
            ->where('dead_at', $domain->getRawOriginal('dead_at'))
            ->update($domain->getDirty()) > 0;
    }

    /**
     * Marks every domain the run is about. What throwaway domains' mail
     * servers are is learned from the whole table, so a run over one list
     * marks as a run over everyone does.
     *
     * @param  array<string, int>  $people
     * @param  array<string, array<string, mixed>>  $looked
     */
    protected function mark(array $people, array $looked, bool $write, VerdictTally $tally, CheckResult $result, ?AddressRun $run): void
    {
        $domains = array_map(strval(...), array_keys($people));

        foreach (Domain::query()->where('throwaway', Throwaway::Listed)->whereNotNull('mx_hosts')->lazyById(static::CHUNK) as $domain) {
            if (! isset($people[$domain->domain])) {
                $this->marks->learn($domain);
            }
        }

        foreach ($this->known($domains, $looked) as $domain) {
            $this->marks->learn($domain);
        }

        foreach ($this->known($domains, $looked) as $domain) {
            $this->marks->mark($domain);

            if ($write && $domain->exists && $domain->isDirty()) {
                Domain::query()->whereKey($domain->id)->update($domain->getDirty());
            }

            $result->domain($domain, $people[$domain->domain]);
            $row = (object) $domain->getAttributes();
            $tally->settle($domain->domain, $row, $result);

            // Another run may have found it alive before this one looked.
            if (Verdicts::ofDomain($row) !== AddressVerdict::Undeliverable) {
                $this->takeBack($domain->domain, $result, $run);
            }
        }
    }

    /**
     * The domains as this run knows them: its own answers over the rows.
     *
     * @param  list<string>  $domains
     * @param  array<string, array<string, mixed>>  $looked
     * @return Generator<int, Domain>
     */
    protected function known(array $domains, array $looked): Generator
    {
        foreach (array_chunk($domains, static::CHUNK) as $chunk) {
            $rows = $this->rows($chunk);

            foreach ($chunk as $name) {
                yield isset($looked[$name])
                    ? (new Domain)->newFromBuilder($looked[$name])
                    : $rows[$name] ?? Domain::unchecked($name);
            }
        }
    }

    /**
     * @param  list<string>  $domains
     * @return array<string, Domain>
     */
    protected function rows(array $domains): array
    {
        return $domains === [] ? [] : Domain::query()->whereIn('domain', $domains)->get()->keyBy('domain')->all();
    }
}
