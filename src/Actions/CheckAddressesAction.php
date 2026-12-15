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
use Mozex\Campaigns\Addresses\Verdicts;
use Mozex\Campaigns\Addresses\VerdictTally;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Enums\AddressState;
use Mozex\Campaigns\Enums\AddressVerdict;
use Mozex\Campaigns\Enums\SubscriptionStatus;
use Mozex\Campaigns\Enums\Throwaway;
use Mozex\Campaigns\Models\AddressRun;
use Mozex\Campaigns\Models\Domain;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Models\Subscription;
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
     * The people this run made undeliverable only because their domain took
     * no mail when it found them, by domain.
     *
     * @var array<string, int>
     */
    protected array $through = [];

    /**
     * What the rows don't say of who is on a domain, by domain (correct()).
     *
     * @var array<string, int>
     */
    protected array $corrections = [];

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

        try {
            return $this->run($write, $scope, $seconds ?? static::minutes() * 60, $run, $progress);
        } catch (Throwable $exception) {
            // Its row would otherwise read as running for an hour.
            rescue(fn () => $run?->fail($exception), report: false);

            throw $exception;
        }
    }

    /**
     * @param  ?Closure(int, int): void  $progress
     */
    protected function run(bool $write, AddressScope $scope, int $seconds, ?AddressRun $run, ?Closure $progress): CheckResult
    {
        $result = new CheckResult;
        $lists = $scope->lists();
        $this->through = $this->corrections = [];

        foreach ($lists as $key) {
            $result->lists[$key] = ['people' => 0, 'undeliverable_before' => 0, 'undeliverable_after' => 0, 'unconfirmed' => 0];
        }

        $tally = new VerdictTally($lists);
        $people = $this->addresses($scope->query()->select([
            'id', ...AddressRules::READ_COLUMNS, ...Verdicts::ADDRESS_COLUMNS,
        ])->toBase(), array_keys($lists), $write, $tally, $result, $run);
        $looked = $this->lookUp(array_map(strval(...), array_keys($people)), $write, $seconds, $result, $run, $progress);
        $this->mark($people, $looked, $write, $tally, $result, $run);
        $tally->settleRest($result);

        $run?->update([
            'audience' => null,
            'addresses' => $result->read,
            'domains' => $result->lookedUp,
            'domains_left' => $result->left,
            'canary_failed' => $result->canaryFailed,
            'finished_at' => now(),
        ]);

        return $result;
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
    protected function addresses(Builder $subscribers, array $listIds, bool $write, VerdictTally $tally, CheckResult $result, ?AddressRun $run): array
    {
        $rules = $this->rules->fingerprint();
        $people = [];

        // Plain rows: a model for each would cost more than the checks.
        $subscribers->chunkById(static::CHUNK, function (Collection $rows) use ($rules, $listIds, $write, $tally, $result, $run, &$people): void {
            $addresses = $rows->mapWithKeys(fn (object $row): array => [(int) $row->id => Address::parse((string) $row->email)])->all();
            $this->findDomains([...$rows->pluck('domain')->all(), ...array_map(fn (Address $address): ?string => $address->storedDomain(), $addresses)], $tally);
            $counted = $this->counted(array_keys($addresses), $listIds);
            $changes = [];

            foreach ($rows as $row) {
                $address = $addresses[(int) $row->id];
                $domain = $address->storedDomain();
                $own = $after = Verdicts::ofAddress($row);
                // By the domain the row holds, which an address changed by a
                // query has left.
                $before = $tally->asFound($row->domain, $own);
                $result->people++;

                if ($domain !== null) {
                    $people[$domain] = ($people[$domain] ?? 0) + 1;
                }

                if (! $this->rules->haveRead($row, $address)) {
                    $read = $this->rules->read($address);
                    $result->address($read['state'], $read['reasons']);

                    $values = [
                        'domain' => $domain,
                        'inbox' => $address->inbox(),
                        'address_state' => $read['state']->value,
                        'address_reasons' => json_encode($read['reasons']),
                        'address_rules' => $rules,
                        'address_checksum' => $address->checksum(),
                        'address_checked_at' => now(),
                    ];
                    $after = Verdicts::ofAddress((object) $values);

                    $changes[] = [
                        'row' => $row,
                        'values' => $values,
                        'left_out' => isset($counted[(int) $row->id])
                            && $before !== AddressVerdict::Undeliverable
                            && $tally->asFound($domain, $after) === AddressVerdict::Undeliverable,
                        // Its domain alone does it, which this run's lookup
                        // may yet take back.
                        'through' => $after === AddressVerdict::Undeliverable ? null : $domain,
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
            }

            foreach (array_chunk($changes, static::WRITES) as $block) {
                $leftOut = $write ? $this->writeAddresses($block) : array_filter($block, fn (array $change): bool => $change['left_out']);
                $this->leftOut(count($leftOut), $result, $run);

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
            $tally->find($name, Verdicts::ofDomain($domains[$name] ?? null));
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
     * old address's facts for good. Their updated_at stays, since nothing
     * about the person changed. Returns the changes written that made
     * someone undeliverable.
     *
     * @param  list<array{row: object, values: array<string, mixed>, left_out: bool, through: ?string}>  $block
     * @return list<array{row: object, values: array<string, mixed>, left_out: bool, through: ?string}>
     */
    protected function writeAddresses(array $block): array
    {
        return (new Subscriber)->getConnection()->transaction(function () use ($block): array {
            $leftOut = [];

            foreach ($block as $change) {
                $row = $change['row'];
                $written = Subscriber::query()->toBase()
                    ->where('id', $row->id)
                    ->where('email', $row->email)
                    ->where('address_rules', $row->address_rules)
                    ->where('address_checksum', $row->address_checksum)
                    ->update($change['values']);

                if ($written > 0 && $change['left_out']) {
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
     */
    protected function leftOut(int $people, CheckResult $result, ?AddressRun $run): void
    {
        if ($people !== 0) {
            $result->newlyUndeliverable += $people;
            $run?->increment('newly_undeliverable', $people);
        }
    }

    /**
     * Counts out again, once, the people counted through a domain found
     * dead that takes mail after all.
     */
    protected function takeBack(string $domain, CheckResult $result, ?AddressRun $run): void
    {
        $this->leftOut(-($this->through[$domain] ?? 0), $result, $run);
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
            ->where(fn (EloquentBuilder $query): EloquentBuilder => $query->whereNull('address_state')->orWhere('address_state', '!=', AddressState::Fail))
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
            $rows = $this->rows(array_map(strval(...), array_keys($findings)));

            foreach ($findings as $name => $finding) {
                $domain = $rows[$name] ?? Domain::unchecked((string) $name);
                $before = Verdicts::ofDomain((object) $domain->getAttributes());
                DomainCheck::settle($domain, $finding, now());
                $after = Verdicts::ofDomain((object) $domain->getAttributes());

                if (! $write) {
                    $looked[(string) $name] = $domain->getAttributes();
                } elseif (! $this->writeDomain($domain)) {
                    continue;
                }

                if ($after === AddressVerdict::Undeliverable && $before !== $after) {
                    $this->leftOut($this->onDeadDomain((string) $name), $result, $run);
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
