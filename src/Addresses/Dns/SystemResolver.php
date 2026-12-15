<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses\Dns;

use Mozex\Campaigns\Fetching\PublicAddress;

/**
 * The server's own resolver, through PHP: no other company learns which
 * domains are on the app's lists. It looks up one name at a time and has no
 * time limit of its own (resolv.conf's, 5 seconds twice for each server by
 * default), which is why nothing but the address check's own runs uses it.
 *
 * PHP answers an empty list both for a name that doesn't exist and for one
 * without such records, and false with a warning when the lookup failed, so
 * false is couldn't tell and only an empty list is none. (Windows gives
 * false for a missing name it has cached, so a check there tells less.)
 */
class SystemResolver implements Resolver
{
    public function mx(array $domains): array
    {
        $answers = [];

        foreach ($domains as $domain) {
            $records = $this->lookup($domain, DNS_MX);

            $answers[$domain] = $records === false ? DnsAnswer::unknown() : MxRecords::answer(array_values(array_map(
                fn (array $record): array => ['preference' => (int) $record['pri'], 'host' => (string) $record['target']],
                array_filter($records, fn (array $record): bool => isset($record['pri'], $record['target'])),
            )));
        }

        return $answers;
    }

    public function addresses(array $hosts): array
    {
        $answers = [];

        foreach ($hosts as $host) {
            $ipv4 = $this->one($host, DNS_A, 'ip');

            // One public address is enough to reach the host. Asked apart,
            // since PHP fails a lookup for both when either fails.
            $answers[$host] = array_filter($ipv4->records ?? [], PublicAddress::isPublic(...)) !== []
                ? $ipv4
                : DnsAnswer::both($ipv4, $this->one($host, DNS_AAAA, 'ipv6'));
        }

        return $answers;
    }

    public function atOnce(): int
    {
        return 1;
    }

    protected function one(string $host, int $type, string $key): DnsAnswer
    {
        $records = $this->lookup($host, $type);

        if ($records === false) {
            return DnsAnswer::unknown();
        }

        $addresses = array_values(array_filter(array_column($records, $key), 'is_string'));

        return $addresses === [] ? DnsAnswer::none() : DnsAnswer::records($addresses);
    }

    /**
     * PHP's own lookup, the name ended with a dot so the server's search
     * domains are never tried after it.
     *
     * @return list<array<string, mixed>>|false
     */
    protected function lookup(string $name, int $type): array|false
    {
        // A failed lookup warns, which is an answer here.
        return @dns_get_record($name.'.', $type);
    }
}
