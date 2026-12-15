<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses\Dns;

/**
 * A domain's MX records as a resolver's answer, whichever resolver read
 * them.
 */
class MxRecords
{
    protected const MAX_LENGTH = 253;

    /**
     * @param  list<array{preference: int, host: string}>  $records
     */
    public static function answer(array $records, bool $missing = false): DnsAnswer
    {
        if ($records === []) {
            return DnsAnswer::none($missing);
        }

        // By name within a preference too, since DNS gives those in another
        // order each time.
        usort($records, fn (array $one, array $other): int => [$one['preference'], $one['host']] <=> [$other['preference'], $other['host']]);

        $hosts = array_values(array_unique(array_map(fn (array $record): string => static::host($record['host']), $records)));
        $named = array_values(array_filter($hosts, fn (string $host): bool => $host !== ''));

        // A record naming no host means "no mail" only when it stands alone.
        return DnsAnswer::records($named === [] ? [''] : $named);
    }

    /**
     * A host without the dot that ends a full name. The root, which says a
     * domain takes no mail, reads as '': PHP gives it as "." on Windows and
     * as nothing on Linux. DNS allows any byte in a name, so what no host
     * name holds becomes "?", which the database can keep.
     */
    protected static function host(string $host): string
    {
        return substr(strtolower((string) preg_replace('/[^\x21-\x7E]/', '?', rtrim(trim($host), '.'))), 0, static::MAX_LENGTH);
    }
}
