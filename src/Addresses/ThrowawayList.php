<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The domains that hand out throwaway addresses: the copy the package
 * ships, or the one RefreshThrowawayDomainsAction fetched since, whichever
 * is newer. The fetched one lives in campaigns.cache_store, which every
 * server of the app reads; when that loses it, the shipped one holds again.
 */
class ThrowawayList
{
    public const CACHE_KEY = 'campaigns:throwaway-domains';

    /**
     * The list read last, its domains as keys.
     *
     * @var array{date: string, domains: array<string, true>}|null
     */
    protected ?array $read = null;

    /**
     * Whether the list names the domain, or one above it.
     */
    public function names(string $domain): bool
    {
        $domains = $this->current()['domains'];

        foreach (DomainLists::withParents($domain) as $name) {
            if (isset($domains[$name])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The newer copy, and its day (2026-01-31).
     *
     * @return array{date: string, domains: array<string, true>}
     */
    public function current(): array
    {
        if ($this->read !== null) {
            return $this->read;
        }

        $text = DomainLists::contents('throwaway');
        $shipped = ['date' => static::date($text), 'text' => $text];
        $fetched = $this->fetched();
        $newer = $fetched !== null && $fetched['date'] >= $shipped['date'] ? $fetched : $shipped;

        return $this->read = ['date' => $newer['date'], 'domains' => array_fill_keys(DomainLists::names($newer['text']), true)];
    }

    /**
     * Keeps a fetched copy, with no expiry. As text, since a store may be
     * told which objects it may read back, and one string costs the least.
     *
     * @param  list<string>  $domains
     */
    public function keep(array $domains, string $date): void
    {
        Cache::store($this->store())->forever(static::CACHE_KEY, ['date' => $date, 'text' => implode("\n", $domains)]);

        $this->read = null;
    }

    /**
     * @return array{date: string, text: string}|null
     */
    protected function fetched(): ?array
    {
        try {
            $kept = Cache::store($this->store())->get(static::CACHE_KEY);
        } catch (Throwable) {
            // The shipped copy does.
            return null;
        }

        return is_array($kept) && is_string($kept['date'] ?? null) && is_string($kept['text'] ?? null) && $kept['text'] !== ''
            ? ['date' => $kept['date'], 'text' => $kept['text']]
            : null;
    }

    protected function store(): ?string
    {
        $store = config('campaigns.cache_store');

        return is_string($store) && $store !== '' ? $store : null;
    }

    /**
     * The day in the shipped file's first line ("as of 2026-01-31").
     */
    protected static function date(string $text): string
    {
        return preg_match('/\A#.* as of (\d{4}-\d{2}-\d{2})\s*$/m', $text, $match) === 1 ? $match[1] : '';
    }
}
