<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses;

use Illuminate\Support\Collection;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Enums\AddressState;
use Mozex\Campaigns\Enums\AddressVerdict;
use Mozex\Campaigns\Enums\DomainState;
use Mozex\Campaigns\Models\Domain;

/**
 * How reachable a list's or an audience's people are, in counts: by
 * verdict, by what is against them, the Gmail inboxes several addresses
 * share, the domains behind the trouble, and what a check would read and
 * look up now.
 *
 * Everyone not opted out, blocked or sunset is counted, the undeliverable
 * included, since what can't be reached is what the numbers are for. One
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
     * @return array{targeted: int, people: int, by_verdict: array<value-of<AddressVerdict>, int>, by_reason: list<array{reason: string, people: int}>, shared_inboxes: ?array{inboxes: int, addresses: int}, domains: list<array{domain: string, people: int, verdict: value-of<AddressVerdict>, reasons: list<string>, typo_of: ?string}>, domains_total: int, small_domains: array{domains: int, people: int}, due: array{addresses: int, undeliverable: int, domains: int, unconfirmed: int}}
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

        /** @var list<array{domain: string, people: int, verdict: value-of<AddressVerdict>, reasons: list<string>, typo_of: ?string}> $domains */
        $domains = [];

        foreach ($this->domains($names) as $name => $domain) {
            $half = Verdicts::ofDomain($domain);
            $reserved = $name !== static::NO_DOMAIN && DomainCheck::isReserved($name);
            $isDue = $name !== static::NO_DOMAIN && ($domain === null || $domain->check_after === null || (string) $domain->check_after <= now()->format('Y-m-d H:i:s'));
            $due['domains'] += $isDue ? 1 : 0;
            $on = 0;

            foreach ($groups as $group) {
                $people = $group['people'][$name] ?? 0;

                if ($people === 0) {
                    continue;
                }

                $on += $people;
                $verdict = Verdicts::combined($group['verdict'], $half);
                $verdicts[$verdict->value] += $people;
                $unread = $verdict === AddressVerdict::Unchecked;
                // What it says whatever DNS does: the check reads it, or its
                // domain is known for dead or can't be registered.
                $lost = $group['fails'] || $half === AddressVerdict::Undeliverable || $reserved;

                if ($unread) {
                    $due['addresses'] += $people;
                    $due['undeliverable'] += $lost ? $people : 0;
                } else {
                    foreach (Verdicts::reasons($group['reasons'], $domain) as $reason) {
                        $reasons[$reason] = ($reasons[$reason] ?? 0) + $people;
                    }
                }

                if ($isDue && ! $lost && $domain?->state === DomainState::DeadOnce->value) {
                    $due['unconfirmed'] += $people;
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
        usort($domains, fn (array $a, array $b): int => [$b['people'], $a['domain']] <=> [$a['people'], $b['domain']]);

        return [
            'targeted' => $scope->query()->count(),
            'people' => array_sum($verdicts),
            'by_verdict' => $verdicts,
            'by_reason' => array_map(
                fn (string $reason, int $people): array => ['reason' => $reason, 'people' => $people],
                array_map(strval(...), array_slice(array_keys($reasons), 0, static::REASONS)),
                array_slice(array_values($reasons), 0, static::REASONS),
            ),
            'shared_inboxes' => $inboxesKept ? $this->sharedInboxes($scope) : null,
            'domains' => array_slice($domains, 0, static::DOMAINS),
            'domains_total' => count($domains),
            'small_domains' => $small,
            'due' => $due,
        ];
    }

    /**
     * The people by what their own address says and by domain, the domains'
     * names, and whether every row holds its Gmail inbox: one from before
     * the 1.1 migration holds neither domain nor inbox until a check reads
     * it, so its domain is read from the address here.
     *
     * @return array{groups: array<string, array{verdict: AddressVerdict, fails: bool, reasons: list<string>, people: array<string, int>}>, names: list<string>, inboxes: bool}
     */
    protected function people(AddressScope $scope): array
    {
        $groups = $names = [];
        $inboxes = true;

        $scope->query()->notStopped()->toBase()->select(['id', 'email', 'domain', 'inbox', 'address_reasons', ...Verdicts::ADDRESS_COLUMNS])->chunkById(static::ROW_CHUNK, function (Collection $rows) use (&$groups, &$names, &$inboxes): void {
            foreach ($rows as $row) {
                $verdict = Verdicts::ofAddress($row);
                $domain = $row->domain;
                $reasons = '[]';
                $fails = $verdict === AddressVerdict::Undeliverable;

                if ($verdict === AddressVerdict::Unchecked) {
                    $address = Address::parse((string) $row->email);
                    $domain = $address->storedDomain();
                    $inboxes = $inboxes && $row->inbox === $address->inbox();
                    $fails = $this->rules->read($address)['state'] === AddressState::Fail;
                } else {
                    $reasons = (string) ($row->address_reasons ?? '[]');
                }

                $domain = (string) ($domain ?? static::NO_DOMAIN);
                $key = "{$verdict->value}|{$fails}|{$reasons}";
                $groups[$key] ??= ['verdict' => $verdict, 'fails' => $fails, 'reasons' => static::decoded($reasons), 'people' => []];
                $groups[$key]['people'][$domain] = ($groups[$key]['people'][$domain] ?? 0) + 1;
                $names[$domain] = true;
            }
        });

        return ['groups' => $groups, 'names' => array_map(strval(...), array_keys($names)), 'inboxes' => $inboxes];
    }

    /**
     * Each domain's row by its name, null for one with none.
     *
     * @param  list<string>  $names
     * @return iterable<string, ?object>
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

    /**
     * @return list<string>
     */
    protected static function decoded(string $reasons): array
    {
        $decoded = json_decode($reasons, true);

        return is_array($decoded) ? array_values(array_filter($decoded, is_string(...))) : [];
    }
}
