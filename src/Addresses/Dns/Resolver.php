<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses\Dns;

/**
 * Looks up domains' mail servers and the addresses of hosts. Resolved from
 * the container, the one campaigns.addresses.resolver names, so a test can
 * bind StaticResolver and never touch real DNS.
 *
 * Names are asked for exactly as given, never under the server's search
 * domains, and answered for by the name they were given as. An answer of
 * none must be one the DNS gave: a lookup that failed, timed out or was
 * refused is couldn't tell.
 */
interface Resolver
{
    /**
     * Each domain's mail servers, the most preferred first. A domain that
     * says it takes no mail (RFC 7505) answers one server named ''.
     *
     * @param  list<string>  $domains
     * @return array<string, DnsAnswer>
     */
    public function mx(array $domains): array;

    /**
     * Each host's IPv4 and IPv6 addresses.
     *
     * @param  list<string>  $hosts
     * @return array<string, DnsAnswer>
     */
    public function addresses(array $hosts): array;

    /**
     * How many names it looks up side by side: a caller with a time limit
     * asks for this many at once and looks at the clock in between.
     */
    public function atOnce(): int;
}
