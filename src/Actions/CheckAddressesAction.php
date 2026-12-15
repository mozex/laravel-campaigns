<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Actions;

use Closure;
use Generator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Mozex\Campaigns\Addresses\Address;
use Mozex\Campaigns\Addresses\AddressRules;
use Mozex\Campaigns\Addresses\CheckResult;
use Mozex\Campaigns\Addresses\DomainCheck;
use Mozex\Campaigns\Addresses\DomainMarks;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Enums\SubscriptionStatus;
use Mozex\Campaigns\Enums\Throwaway;
use Mozex\Campaigns\Models\AddressRun;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\Domain;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Models\Subscription;

/**
 * Reads what can be known about subscribers' addresses without mailing
 * them, for everyone, one list's subscribers or one subscriber, and writes
 * it beside them: facts only, which say nothing yet about who is mailed.
 *
 * Three passes. The addresses first, since they ask nothing of the network:
 * each one new, changed or read by other rules is read by the address
 * checks, and its row gets the domain and Gmail inbox it lacks. Every row
 * is held against its own address, so one changed by code that doesn't know
 * these columns (a query, a model loaded before they were written, a worker
 * still on an older version) is read again too. Then the domains due a lookup, in batches each behind a canary,
 * until the time runs out: what is left stays due. Then the marks the lists
 * give every domain, looked up now or not.
 *
 * Without $write it reads and looks up the same and keeps nothing: each
 * block of addresses is written and rolled back, the domains' answers stay
 * in memory. Every write is short and stands by itself, so a run may be
 * stopped anywhere and run again, and it lands only on the row as it was
 * read: an address or a domain that changed meanwhile is left for the next
 * run. No message here names an address, but a database error's does, so
 * callers pass it through DatabaseErrors::scrubbed().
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

    public function __construct(
        protected AddressRules $rules,
        protected DomainCheck $check,
        protected DomainMarks $marks,
    ) {}

    /**
     * @param  bool  $byHand  whether a person started it, rather than the schedule
     * @param  ?int  $seconds  how long it may look domains up (default: campaigns.addresses.minutes)
     * @param  ?Closure(int, int): void  $progress  told how many of the domains due were looked up, after each batch
     *
     * @throws CampaignsException when campaigns.addresses holds something that can't be used
     */
    public function execute(
        bool $write,
        ?CampaignList $list = null,
        ?int $subscriberId = null,
        bool $byHand = true,
        ?int $seconds = null,
        ?Closure $progress = null,
    ): CheckResult {
        $result = new CheckResult;
        $run = $write && $subscriberId === null ? AddressRun::query()->create([
            'by_hand' => $byHand,
            'scope' => $list === null ? AddressRun::EVERYONE : AddressRun::ONE_LIST,
            'started_at' => now(),
        ]) : null;

        $people = $this->addresses($this->subscribers($list, $subscriberId), $write, $result);
        $looked = $this->lookUp(array_map(strval(...), array_keys($people)), $write, $seconds ?? static::minutes() * 60, $result, $progress);
        $this->mark($people, $looked, $write, $result);

        $run?->update([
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
     * The rows the run is about.
     */
    protected function subscribers(?CampaignList $list, ?int $subscriberId): Builder
    {
        $query = Subscriber::query()->select(['id', 'email', 'domain', 'inbox', 'address_rules', 'address_checksum']);

        if ($subscriberId !== null) {
            $query->whereKey($subscriberId);
        }

        if ($list !== null) {
            $query->whereIn('id', Subscription::query()
                ->select('subscriber_id')
                ->where('list_id', $list->id)
                ->where('status', SubscriptionStatus::Subscribed));
        }

        // Plain rows: a model for each would cost more than the checks.
        return $query->toBase();
    }

    /**
     * The people on each domain that can be looked up.
     *
     * @return array<string, int>
     */
    protected function addresses(Builder $subscribers, bool $write, CheckResult $result): array
    {
        $rules = $this->rules->fingerprint();
        $people = [];

        $subscribers->chunkById(static::CHUNK, function (Collection $rows) use ($rules, $write, $result, &$people): void {
            $changes = [];

            foreach ($rows as $row) {
                $address = Address::parse((string) $row->email);
                $domain = $address->storedDomain();
                $inbox = $address->inbox();
                $result->people++;

                if ($domain !== null) {
                    $people[$domain] = ($people[$domain] ?? 0) + 1;
                }

                if ($row->address_rules !== null && (int) $row->address_rules === $rules
                    && $row->address_checksum !== null && (int) $row->address_checksum === $address->checksum()
                    && $row->domain === $domain && $row->inbox === $inbox) {
                    continue;
                }

                $read = $this->rules->read($address);
                $result->address($read['state'], $read['reasons']);

                $changes[] = [
                    'id' => $row->id,
                    'email' => $row->email,
                    'values' => [
                        'domain' => $domain,
                        'inbox' => $inbox,
                        'address_state' => $read['state']->value,
                        'address_reasons' => json_encode($read['reasons']),
                        'address_rules' => $rules,
                        'address_checksum' => $address->checksum(),
                        'address_checked_at' => now(),
                    ],
                ];
            }

            foreach (array_chunk($changes, static::WRITES) as $block) {
                $this->writeAddresses($block, $write);
            }
        });

        return $people;
    }

    /**
     * Each row only while it still holds the address that was read: one
     * changed meanwhile would keep the old address's facts for good. Their
     * updated_at stays, since nothing about the person changed.
     *
     * @param  list<array{id: int|string, email: string, values: array<string, mixed>}>  $block
     */
    protected function writeAddresses(array $block, bool $write): void
    {
        $connection = (new Subscriber)->getConnection();
        $update = function () use ($block): void {
            foreach ($block as $change) {
                Subscriber::query()->toBase()->where('id', $change['id'])->where('email', $change['email'])->update($change['values']);
            }
        };

        if ($write) {
            $connection->transaction($update, static::ATTEMPTS);

            return;
        }

        $connection->beginTransaction();

        try {
            $update();
        } finally {
            $connection->rollBack();
        }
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
    protected function lookUp(array $domains, bool $write, int $seconds, CheckResult $result, ?Closure $progress): array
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
                DomainCheck::settle($domain, $finding, now());

                if ($write) {
                    $this->writeDomain($domain);
                } else {
                    $looked[(string) $name] = $domain->getAttributes();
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
     */
    protected function writeDomain(Domain $domain): void
    {
        if (! $domain->exists) {
            return;
        }

        Domain::query()
            ->whereKey($domain->id)
            ->where('state', $domain->getRawOriginal('state'))
            ->where('checked_at', $domain->getRawOriginal('checked_at'))
            ->where('dead_at', $domain->getRawOriginal('dead_at'))
            ->update($domain->getDirty());
    }

    /**
     * Marks every domain the run is about. What throwaway domains' mail
     * servers are is learned from the whole table, so a run over one list
     * marks as a run over everyone does.
     *
     * @param  array<string, int>  $people
     * @param  array<string, array<string, mixed>>  $looked
     */
    protected function mark(array $people, array $looked, bool $write, CheckResult $result): void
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
