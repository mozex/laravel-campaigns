<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses;

use Illuminate\Support\Collection;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Enums\AddressState;
use Mozex\Campaigns\Enums\AddressVerdict;
use Mozex\Campaigns\Enums\DomainState;
use Mozex\Campaigns\Enums\MailboxProvider;
use Mozex\Campaigns\Models\Domain;
use stdClass;

/**
 * How reachable a list's or an audience's people are, in counts: by
 * verdict, by what is against them, how many would bounce hard, the Gmail
 * inboxes several addresses share, the domains behind the trouble, and what
 * a check would read and look up now.
 *
 * Everyone not opted out, blocked or sunset is counted, the undeliverable
 * included, since what can't be reached is what the numbers are for; only
 * the expected bounces go without them while campaigns leave them out. One
 * pass over plain rows, each domain's half of the verdict worked out once:
 * asking the database for each number apart would work out who is sunset
 * again every time.
 *
 * A domain is named only when at least LEAST_PEOPLE people are on it: a
 * family's or a one-person company's names its person.
 */
class ListHealth
{
    /**
     * How many people must be on a domain before an answer names it.
     */
    public const LEAST_PEOPLE = 5;

    /** The most domains and reasons named, the largest first. */
    public const DOMAINS = 20;

    public const REASONS = 30;

    /**
     * People read at a time, and domains.
     */
    protected const ROW_CHUNK = 5000;

    protected const DOMAIN_CHUNK = 500;

    /**
     * Where people whose domain can't be stored are counted.
     */
    protected const NO_DOMAIN = '';

    public function __construct(protected AddressRules $rules) {}

    /**
     * @return array{targeted: int, people: int, by_verdict: array<value-of<AddressVerdict>, int>, by_reason: list<array{reason: string, people: int}>, expected_hard_bounces: float, shared_inboxes: ?array{inboxes: int, addresses: int}, domains: list<array{domain: string, people: int, verdict: string, reasons: list<string>, typo_of: ?string}>, domains_total: int, small_domains: array{domains: int, people: int}, due: array{addresses: int, undeliverable: int, domains: int, unconfirmed: int}}
     *
     * @throws CampaignsException when campaigns.addresses.checks names something that isn't a check, or a part of the audience is gone
     */
    public function of(AddressScope $scope): array
    {
        ['groups' => $groups, 'names' => $names, 'inboxes' => $inboxesKept] = $this->people($scope);
        $verdicts = array_fill_keys(array_column(AddressVerdict::cases(), 'value'), 0);
        $due = ['addresses' => 0, 'undeliverable' => 0, 'domains' => 0, 'unconfirmed' => 0];
        $small = ['domains' => 0, 'people' => 0];
        $reasons = [];
        $rates = BounceRates::current();
        $leavesOut = Verdicts::leavesOut();
        $expected = 0;

        /** @var list<array{domain: string, people: int, verdict: string, reasons: list<string>, typo_of: ?string}> $domains */
        $domains = [];

        foreach ($this->domains($names) as $name => $domain) {
            $half = Verdicts::ofDomain($domain);
            $reserved = DomainCheck::isReserved($name);
            $isDue = $name !== static::NO_DOMAIN && ($domain === null || $domain->check_after === null || (string) $domain->check_after <= now()->format('Y-m-d H:i:s'));
            $due['domains'] += $isDue ? 1 : 0;
            $on = 0;
            $provider = MailboxProvider::fromEmail($name);
            $noMail = Risks::noMail($domain);

            foreach ($groups as $group) {
                $people = $group['people'][$name] ?? 0;

                if ($people === 0) {
                    continue;
                }

                $on += $people;
                $verdict = Verdicts::combined($group['verdict'], $half);
                $verdicts[$verdict->value] += $people;
                $due['addresses'] += $group['unread'] ? $people : 0;
                $against = $verdict === AddressVerdict::Unchecked ? [] : Verdicts::reasons($group['reasons'], $domain);
                $expected += $leavesOut && $verdict === AddressVerdict::Undeliverable ? 0 : $people * ($rates->risk($provider, $verdict, $against, $noMail)->chance ?? 0);

                foreach ($against as $reason) {
                    $reasons[$reason] = ($reasons[$reason] ?? 0) + $people;
                }

                // Those a check changes: whatever DNS answers, once it reads
                // the address or settles a domain nobody can register, or
                // only when the lookup agrees with the one before.
                if ($verdict !== AddressVerdict::Undeliverable) {
                    $lost = $group['fails'] || $half === AddressVerdict::Undeliverable || ($isDue && $reserved);
                    $due['undeliverable'] += $lost ? $people : 0;
                    $due['unconfirmed'] += ! $lost && $isDue && $domain?->state === DomainState::DeadOnce->value ? $people : 0;
                }
            }

            if ($half === AddressVerdict::Unknown) {
                continue;
            }

            if ($on < static::LEAST_PEOPLE) {
                $small['domains']++;
                $small['people'] += $on;
            } else {
                $domains[] = ['domain' => $name, 'people' => $on, 'verdict' => $half->value, 'reasons' => Verdicts::reasons([], $domain), 'typo_of' => $domain?->typo_of];
            }
        }

        arsort($reasons);
        $largest = array_values(collect($domains)->sortBy([['people', 'desc'], ['domain', 'asc']])->take(static::DOMAINS)->all());

        return [
            'targeted' => $scope->query()->count(),
            'people' => array_sum($verdicts),
            'by_verdict' => $verdicts,
            'by_reason' => array_map(
                fn (string $reason, int $people): array => ['reason' => $reason, 'people' => $people],
                array_map(strval(...), array_slice(array_keys($reasons), 0, static::REASONS)),
                array_slice(array_values($reasons), 0, static::REASONS),
            ),
            'expected_hard_bounces' => round($expected / 10_000, 1),
            'shared_inboxes' => $inboxesKept ? $this->sharedInboxes($scope) : null,
            'domains' => $largest,
            'domains_total' => count($domains),
            'small_domains' => $small,
            'due' => $due,
        ];
    }

    /**
     * The people by what their own address says and by domain, the domains'
     * names, and whether every row holds its Gmail inbox: one from before
     * the 1.1 migration holds neither domain nor inbox until a check reads
     * it, so its domain is read from the address here. An address a check
     * would read (a new one, a changed one, or one other rules read) is read
     * here too, for what it will say.
     *
     * @return array{groups: array<string, array{verdict: AddressVerdict, unread: bool, fails: bool, reasons: list<string>, people: array<string, int>}>, names: list<string>, inboxes: bool}
     */
    protected function people(AddressScope $scope): array
    {
        $groups = $names = $providers = [];
        $inboxes = true;
        $verdictOf = Verdicts::ofRows();

        $scope->query()->notStopped()->toBase()->select(array_unique(['id', 'address_reasons', ...AddressRules::READ_COLUMNS, ...Verdicts::addressColumns()]))->chunkById(static::ROW_CHUNK, function (Collection $rows) use (&$groups, &$names, &$inboxes, &$providers, $verdictOf): void {
            $addresses = $rows->mapWithKeys(fn (object $row): array => [(int) $row->id => Address::parse((string) $row->email)])->all();
            $this->providers(array_map(fn (Address $address): ?string => $address->storedDomain(), $addresses), $providers);

            foreach ($rows as $row) {
                $address = $addresses[(int) $row->id];
                $domain = $address->storedDomain() ?? static::NO_DOMAIN;
                // Facts read in another address, which a query changed since,
                // say nothing about this one, and nor does its proof.
                $stale = $row->address_checksum !== null && (int) $row->address_checksum !== $address->checksum();
                $verdict = $stale ? AddressVerdict::Unchecked : $verdictOf($row, $providers[$domain] ?? null);
                $unread = ! $this->rules->haveRead($row, $address);
                $fails = $unread && ($stale || $row->proven_at === null) && $this->rules->read($address)['state'] === AddressState::Fail;
                $reasons = $verdict === AddressVerdict::Unchecked ? '[]' : json_encode(Verdicts::reasons(Risks::decoded($row->address_reasons), null, $row));
                $inboxes = $inboxes && $row->inbox === $address->inbox();
                $key = "{$verdict->value}|{$unread}|{$fails}|{$reasons}";
                $groups[$key] ??= ['verdict' => $verdict, 'unread' => $unread, 'fails' => $fails, 'reasons' => Risks::decoded($reasons), 'people' => []];
                $groups[$key]['people'][$domain] = ($groups[$key]['people'][$domain] ?? 0) + 1;
                $names[$domain] = true;
            }
        });

        return ['groups' => $groups, 'names' => array_map(strval(...), array_keys($names)), 'inboxes' => $inboxes];
    }

    /**
     * Keeps the provider each new domain's row names, for the proof's
     * lifetime: one query per chunk, for the domains not seen yet.
     *
     * @param  array<array-key, ?string>  $domains
     * @param  array<string, ?string>  $providers
     */
    protected function providers(array $domains, array &$providers): void
    {
        $new = array_values(array_unique(array_filter($domains, fn (?string $domain): bool => $domain !== null && ! array_key_exists($domain, $providers))));

        foreach (array_chunk($new, static::DOMAIN_CHUNK) as $chunk) {
            $named = Domain::query()->toBase()->whereIn('domain', $chunk)->pluck('provider', 'domain')->all();

            foreach ($chunk as $domain) {
                $providers[$domain] = isset($named[$domain]) ? (string) $named[$domain] : null;
            }
        }
    }

    /**
     * Each domain's row by its name, null for one with none.
     *
     * @param  list<string>  $names
     * @return iterable<string, ?stdClass>
     */
    protected function domains(array $names): iterable
    {
        foreach (array_chunk($names, static::DOMAIN_CHUNK) as $chunk) {
            $rows = Domain::query()->toBase()->select(['domain', 'check_after', ...Verdicts::DOMAIN_COLUMNS])->whereIn('domain', $chunk)->get()->keyBy('domain');

            foreach ($chunk as $name) {
                yield $name => $rows[$name] ?? null;
            }
        }
    }

    /**
     * The Gmail inboxes more than one of the addresses reach, and how many
     * addresses that is.
     *
     * @return array{inboxes: int, addresses: int}
     */
    protected function sharedInboxes(AddressScope $scope): array
    {
        $query = $scope->query()->notStopped()->toBase();
        $shared = $query->newQuery()->fromSub($query
            ->whereNotNull('inbox')
            ->groupBy('inbox')
            ->havingRaw('count(*) > 1')
            ->select('inbox')
            ->selectRaw('count(*) as addresses'), 'shared')
            ->selectRaw('count(*) as inboxes, coalesce(sum(addresses), 0) as addresses')
            ->first();

        return ['inboxes' => (int) ($shared->inboxes ?? 0), 'addresses' => (int) ($shared->addresses ?? 0)];
    }
}
