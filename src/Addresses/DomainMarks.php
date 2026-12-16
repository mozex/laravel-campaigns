<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses;

use Mozex\Campaigns\Enums\DomainState;
use Mozex\Campaigns\Enums\MailboxProvider;
use Mozex\Campaigns\Enums\Throwaway;
use Mozex\Campaigns\Models\Domain;

/**
 * What the package's lists and the app's own say about a domain, worked out
 * from the mail servers kept in its row, so a list that changed reaches
 * every domain at the next run with no lookup: whether it hands out
 * throwaway addresses, whether it is parked, what it was probably meant to
 * be, and who runs its mail.
 *
 * Throwaway services hide behind new domains on the mail servers they have,
 * so a server at least two listed domains use marks every other domain on
 * it (learn()). Never one that carries mail for strangers: two throwaway
 * domains on Google's servers say nothing about a company there.
 */
class DomainMarks
{
    /**
     * How many listed domains must use a mail server before it marks others.
     */
    protected const LEARNED_FROM = 2;

    /**
     * The listed domains on each mail server, counted.
     *
     * @var array<string, array<string, true>>
     */
    protected array $servers = [];

    public function __construct(
        protected DomainLists $lists,
        protected ThrowawayList $throwaway,
        protected Typos $typos,
    ) {}

    /**
     * Reads what marking needs from the tables before a run writes to them.
     */
    public function prepare(): void
    {
        $this->typos->prepare();
    }

    /**
     * Counts the domain's mail servers among those throwaway domains use,
     * when the list names it.
     */
    public function learn(Domain $domain): void
    {
        $listed = $this->isListed($domain->domain);

        foreach ($domain->mx_hosts ?? [] as $host) {
            if ($listed && ! $this->lists->isShared($host) && ! $this->lists->isParked($host)) {
                $this->servers[$host][$domain->domain] = true;
            }
        }
    }

    /**
     * Writes the marks into the domain's row, unsaved. learn() comes first,
     * for every domain.
     */
    public function mark(Domain $domain): void
    {
        $hosts = $domain->mx_hosts ?? [];
        $provider = $hosts === [] ? MailboxProvider::Other : MailboxProvider::fromMailServer($hosts[0]);

        $domain->mail_provider = $provider === MailboxProvider::Other ? null : $provider;
        $domain->throwaway = $this->throwaway($domain->domain, $hosts);
        $domain->parked = $hosts !== [] && $this->lists->isParked($hosts[0]);
        $domain->typo_of = $domain->parked || $domain->throwaway !== null || in_array($domain->state, [DomainState::Dead, DomainState::AddressOnly], true)
            ? $this->typos->meant($domain->domain)
            : null;
    }

    /**
     * What the lists say of the domain by its name alone: the app's own two,
     * then the package's. The app's allow list wins.
     */
    public function named(string $domain): ?Throwaway
    {
        return match (true) {
            static::isAllowed($domain) => null,
            DomainLists::covers(static::configured('deny_domains'), $domain) => Throwaway::Denied,
            $this->throwaway->names($domain) => Throwaway::Listed,
            default => null,
        };
    }

    /**
     * @param  list<string>  $hosts
     */
    protected function throwaway(string $domain, array $hosts): ?Throwaway
    {
        return $this->named($domain) ?? match (true) {
            static::isAllowed($domain) => null,
            array_filter($hosts, fn (string $host): bool => count($this->servers[$host] ?? []) >= static::LEARNED_FROM) !== [] => Throwaway::MailServer,
            default => null,
        };
    }

    protected function isListed(string $domain): bool
    {
        return $this->throwaway->names($domain) && ! static::isAllowed($domain);
    }

    protected static function isAllowed(string $domain): bool
    {
        return DomainLists::covers(static::configured('allow_domains'), $domain);
    }

    /**
     * One of the app's own lists of domains.
     *
     * @return list<string>
     */
    protected static function configured(string $key): array
    {
        return array_values(array_map(
            fn (string $domain): string => strtolower(trim($domain)),
            array_filter((array) config("campaigns.addresses.{$key}"), 'is_string'),
        ));
    }
}
