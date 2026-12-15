<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Actions;

use Mozex\Campaigns\Addresses\DomainLists;
use Mozex\Campaigns\Addresses\ThrowawayList;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Fetching\Fetcher;

/**
 * Fetches the list of throwaway domains again
 * (disposable-email-domains/disposable-email-domains, CC0), which names new
 * ones every day. Nobody reads it before it is used, so a copy that could
 * mark ordinary people is refused, and the one in use stays: one naming a
 * big mailbox provider or a mail server many domains share, or whose size
 * moved further than a list's own growth would.
 */
class RefreshThrowawayDomainsAction
{
    public const SOURCE = 'https://raw.githubusercontent.com/disposable-email-domains/disposable-email-domains/main/disposable_email_blocklist.conf';

    /**
     * How far the number of domains may move from the copy in use, in
     * percent.
     */
    public const MAX_MOVE = 20;

    protected const MAX_BYTES = 4 * 1024 * 1024;

    public function __construct(
        protected Fetcher $fetcher,
        protected DomainLists $lists,
        protected ThrowawayList $throwaway,
    ) {}

    /**
     * Returns how many domains the copy in use held and the fetched one
     * holds. Without $write nothing is kept.
     *
     * @return array{before: int, after: int}
     *
     * @throws CampaignsException when the list can't be fetched, or isn't safe to use
     */
    public function execute(bool $write): array
    {
        $response = $this->fetcher->fetch(static::SOURCE, static::MAX_BYTES);

        if ($response->status !== 200) {
            throw CampaignsException::throwawayListRefused("its address answered {$response->status}");
        }

        $domains = array_values(array_unique(array_filter(
            DomainLists::names($response->body),
            fn (string $line): bool => preg_match(Fetcher::HOST_NAME, $line) === 1,
        )));
        $named = array_fill_keys($domains, true);

        foreach ([...$this->lists->bigProviders(), ...$this->lists->sharedHosts()] as $kept) {
            foreach (DomainLists::withParents($kept) as $name) {
                if (isset($named[$name])) {
                    throw CampaignsException::throwawayListRefused("it names {$name}, which ordinary people's addresses use");
                }
            }
        }

        $before = count($this->throwaway->current()['domains']);
        $after = count($domains);

        if (abs($after - $before) * 100 > $before * static::MAX_MOVE) {
            throw CampaignsException::throwawayListRefused("it holds {$after} domains where the copy in use holds {$before}, further apart than ".static::MAX_MOVE.'%');
        }

        if ($write) {
            $this->throwaway->keep($domains, now()->utc()->toDateString());
        }

        return ['before' => $before, 'after' => $after];
    }
}
