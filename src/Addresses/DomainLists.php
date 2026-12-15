<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses;

use Mozex\Campaigns\CampaignsException;

/**
 * The lists of domains and mail servers the package ships
 * (resources/addresses/): one name a line, "#" starting a comment. A mail
 * server is listed by the end of its name, matched on a whole label, so
 * google.com covers aspmx.l.google.com and never notgoogle.com.
 */
class DomainLists
{
    /** @var array<string, list<string>> */
    protected array $read = [];

    /**
     * The big mailbox providers' domains, the commonest first.
     *
     * @return list<string>
     */
    public function bigProviders(): array
    {
        return $this->read('big-providers');
    }

    /**
     * Servers carrying mail for many unrelated domains.
     *
     * @return list<string>
     */
    public function sharedHosts(): array
    {
        return $this->read('shared-hosts');
    }

    /**
     * Servers of parked domains, which give their mail to nobody.
     *
     * @return list<string>
     */
    public function parkedHosts(): array
    {
        return $this->read('parked-hosts');
    }

    public function isShared(string $host): bool
    {
        return static::covers($this->sharedHosts(), $host);
    }

    public function isParked(string $host): bool
    {
        return static::covers($this->parkedHosts(), $host);
    }

    /**
     * Whether a list names this name or one above it (example.com for
     * mail.example.com).
     *
     * @param  list<string>  $names
     */
    public static function covers(array $names, string $name): bool
    {
        foreach (static::withParents($name) as $candidate) {
            if (in_array($candidate, $names, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A name and every name above it: mail.example.com, example.com, com.
     *
     * @return list<string>
     */
    public static function withParents(string $name): array
    {
        $labels = explode('.', $name);

        return array_map(fn (int $from): string => implode('.', array_slice($labels, $from)), array_keys($labels));
    }

    /**
     * Where a shipped list is.
     */
    public static function path(string $list): string
    {
        return dirname(__DIR__, 2)."/resources/addresses/{$list}.txt";
    }

    /**
     * A list's names: its lines, lower-cased, without blanks and comments.
     *
     * @return list<string>
     */
    public static function names(string $text): array
    {
        $lines = preg_split('/\R/', strtolower($text));

        return array_values(array_filter(
            array_map('trim', $lines === false ? [] : $lines),
            fn (string $line): bool => $line !== '' && ! str_starts_with($line, '#'),
        ));
    }

    /**
     * @return list<string>
     */
    protected function read(string $list): array
    {
        return $this->read[$list] ??= static::names(static::contents($list));
    }

    public static function contents(string $list): string
    {
        $text = file_get_contents(static::path($list));

        return $text === false ? throw CampaignsException::domainListUnreadable($list) : $text;
    }
}
