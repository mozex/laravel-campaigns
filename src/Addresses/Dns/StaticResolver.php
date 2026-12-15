<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses\Dns;

/**
 * Fixed answers for tests: bind it in place of Resolver, so code that runs
 * the address checks never makes a real lookup. Each name maps to its
 * records, [] for none, or null for a lookup that couldn't tell, which is
 * also what a name neither list holds answers. A mail server may be given
 * as one name, and a domain that says it takes no mail as [''].
 */
class StaticResolver implements Resolver
{
    /**
     * Every name asked for, in order, such as ['mx example.org'].
     *
     * @var list<string>
     */
    public array $asked = [];

    /**
     * @param  array<string, string|list<string>|null>  $mx  each domain's mail servers, the most preferred first
     * @param  array<string, string|list<string>|null>  $addresses  each host's addresses
     */
    public function __construct(protected array $mx = [], protected array $addresses = []) {}

    public function mx(array $domains): array
    {
        return $this->answers('mx', $this->mx, $domains);
    }

    public function addresses(array $hosts): array
    {
        return $this->answers('addresses', $this->addresses, $hosts);
    }

    public function atOnce(): int
    {
        return 50;
    }

    /**
     * @param  array<string, string|list<string>|null>  $known
     * @param  list<string>  $names
     * @return array<string, DnsAnswer>
     */
    protected function answers(string $kind, array $known, array $names): array
    {
        $answers = [];

        foreach ($names as $name) {
            $this->asked[] = "{$kind} {$name}";
            $records = $known[$name] ?? null;

            $answers[$name] = match (true) {
                $records === null => DnsAnswer::unknown(),
                $records === [] => DnsAnswer::none(),
                default => DnsAnswer::records((array) $records),
            };
        }

        return $answers;
    }
}
