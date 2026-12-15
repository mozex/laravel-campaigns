<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses;

use Mozex\Campaigns\Enums\AddressVerdict;
use Mozex\Campaigns\Enums\DomainState;

/**
 * Counts the people a run of the address check is about by their verdict,
 * as the run found them and as it left them. A domain's answer reaches
 * everyone on it at once and is known only after its lookup, so people are
 * kept as counts per domain, by the verdict they had and what their
 * address's own row says now, until the domain is settled.
 *
 * Only people not opted out, blocked or sunset are counted: the others are
 * mailed nothing whatever the verdict. The counts hold no address, and
 * their domains stay in memory.
 */
class VerdictTally
{
    /**
     * Where people whose domain can't be stored are counted (an IP address,
     * letters outside ASCII): no lookup is about them.
     */
    protected const NO_DOMAIN = '';

    /** The count of everyone, beside each list's. */
    protected const EVERYONE = 0;

    /**
     * By the verdict before and the address's own after, by list, by domain.
     *
     * @var array<string, array<int, array<string, int>>>
     */
    protected array $people = [];

    /**
     * Each domain's half of the verdict as the run found it.
     *
     * @var array<string, AddressVerdict>
     */
    protected array $found = [];

    /**
     * The provider each domain's row names, or will name once the run makes
     * it, null for none.
     *
     * @var array<string, ?string>
     */
    protected array $providers = [];

    /**
     * @param  array<int, string>  $lists  the keys by id of the lists counted apart
     */
    public function __construct(protected array $lists) {}

    /**
     * Whether the domain's half has been found yet.
     */
    public function knows(string $domain): bool
    {
        return isset($this->found[$domain]);
    }

    public function find(string $domain, AddressVerdict $verdict, ?string $provider = null): void
    {
        $this->found[$domain] = $verdict;
        $this->providers[$domain] = $provider;
    }

    /**
     * The provider the domain's row names, or will once the run makes it.
     */
    public function provider(?string $domain): ?string
    {
        return $this->providers[$domain ?? static::NO_DOMAIN] ?? null;
    }

    /**
     * The verdict on an address that says so itself, its domain being as
     * the run found it.
     */
    public function asFound(?string $domain, AddressVerdict $address): AddressVerdict
    {
        return Verdicts::combined($address, $this->found[$domain ?? static::NO_DOMAIN] ?? AddressVerdict::Unknown);
    }

    /**
     * @param  AddressVerdict  $before  the whole verdict, by the domain the row held
     * @param  AddressVerdict  $after  the address's own
     * @param  list<int>  $listIds  the lists counted apart that the person is on
     */
    public function add(?string $domain, AddressVerdict $before, AddressVerdict $after, array $listIds): void
    {
        $domain ??= static::NO_DOMAIN;

        foreach ([static::EVERYONE, ...$listIds] as $list) {
            $this->people["{$before->value}|{$after->value}"][$list][$domain] = ($this->people["{$before->value}|{$after->value}"][$list][$domain] ?? 0) + 1;
        }
    }

    /**
     * Counts a domain's people into the result, now that nothing more will
     * change the domain in this run.
     *
     * @param  object  $now  holding Verdicts::DOMAIN_COLUMNS
     */
    public function settle(string $domain, object $now, CheckResult $result): void
    {
        $this->count($domain, Verdicts::ofDomain($now), $now->state === DomainState::DeadOnce->value, $result);
    }

    /**
     * Counts the people no domain is kept for.
     */
    public function settleRest(CheckResult $result): void
    {
        $this->count(static::NO_DOMAIN, AddressVerdict::Unknown, false, $result);
    }

    protected function count(string $domain, AddressVerdict $now, bool $unconfirmed, CheckResult $result): void
    {
        foreach ($this->people as $verdicts => $lists) {
            [$before, $after] = static::verdicts($verdicts);
            $after = Verdicts::combined($after, $now);

            foreach ($lists as $list => $domains) {
                if (isset($domains[$domain])) {
                    $result->verdict($before, $after, $unconfirmed, $domains[$domain], $this->lists[$list] ?? null);
                }
            }
        }
    }

    /**
     * @return array{0: AddressVerdict, 1: AddressVerdict}
     */
    protected static function verdicts(string $key): array
    {
        [$before, $after] = explode('|', $key);

        return [AddressVerdict::from($before), AddressVerdict::from($after)];
    }
}
