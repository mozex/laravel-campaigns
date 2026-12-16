<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses;

use Mozex\Campaigns\Enums\DomainState;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Support\Stubs;

/**
 * Which big mailbox provider, or which of the app's own commonest domains
 * that mail reached, a domain was probably meant to be: the first within one
 * edit of it, a letter missing, added, changed, or swapped with its
 * neighbour. Asked only about a domain that takes no mail or is parked,
 * since a working one a letter from gmail.com may be real, and only ever a
 * suggestion: nothing changes an address.
 */
class Typos
{
    /**
     * How many of the app's own domains are suggested.
     */
    public const APP_DOMAINS = 20;

    /** @var ?list<string> */
    protected ?array $proven = null;

    public function __construct(protected DomainLists $lists) {}

    public function meant(string $domain): ?string
    {
        return static::nearest($domain, [...$this->lists->bigProviders(), ...$this->proven()]);
    }

    /**
     * meant() among the big providers alone, which reads no table, for a
     * sign-up form.
     */
    public function ofBigProvider(string $domain): ?string
    {
        return static::nearest($domain, $this->lists->bigProviders());
    }

    /**
     * @param  list<string>  $targets
     */
    protected static function nearest(string $domain, array $targets): ?string
    {
        if (in_array($domain, $targets, true)) {
            return null;
        }

        foreach ($targets as $target) {
            if (static::oneEditApart($domain, $target)) {
                return $target;
            }
        }

        return null;
    }

    /**
     * Reads the app's own targets now, so a run that writes and one that
     * doesn't both suggest from the table as it was before either wrote.
     */
    public function prepare(): void
    {
        $this->proven = null;
        $this->proven();
    }

    /**
     * The app's commonest domains among addresses mail ever reached that
     * take mail and are neither throwaway nor parked, each on at least as
     * many proven addresses as a domain must be to be named anywhere
     * (ListHealth::LEAST_PEOPLE), read once.
     *
     * @return list<string>
     */
    protected function proven(): array
    {
        if ($this->proven !== null) {
            return $this->proven;
        }

        if (! Stubs::ran('1.1')) {
            return $this->proven = [];
        }

        $domain = 'campaign_subscribers.domain';

        return $this->proven = array_values(array_map(strval(...), Subscriber::query()->toBase()
            ->join('campaign_domains', 'campaign_domains.domain', '=', $domain)
            ->where('campaign_domains.state', DomainState::Mail->value)
            ->whereNull('campaign_domains.throwaway')
            ->where('campaign_domains.parked', false)
            ->whereNotNull('campaign_subscribers.proven_at')
            ->groupBy($domain)
            ->havingRaw('count(*) >= ?', [ListHealth::LEAST_PEOPLE])
            ->orderByRaw('count(*) desc')
            ->orderBy($domain)
            ->limit(static::APP_DOMAINS)
            ->pluck($domain)
            ->all()));
    }

    public static function oneEditApart(string $one, string $other): bool
    {
        if (abs(strlen($one) - strlen($other)) > 1 || $one === $other) {
            return false;
        }

        // Past what they share at the start, one edit leaves them the same
        // to the end.
        $at = strspn($one ^ $other, "\0");
        $one = substr($one, $at);
        $other = substr($other, $at);

        return match (strlen($one) <=> strlen($other)) {
            -1 => substr($other, 1) === $one,
            1 => substr($one, 1) === $other,
            default => substr($one, 1) === substr($other, 1)
                || (strlen($one) > 1 && $one[0] === $other[1] && $one[1] === $other[0] && substr($one, 2) === substr($other, 2)),
        };
    }
}
