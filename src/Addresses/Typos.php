<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses;

/**
 * Which big mailbox provider a domain was probably meant to be: the first
 * within one edit of it, a letter missing, added, changed, or swapped with
 * its neighbour. Asked only about a domain that takes no mail or is parked,
 * since a working one a letter from gmail.com may be real, and only ever a
 * suggestion: nothing changes an address.
 */
class Typos
{
    public function __construct(protected DomainLists $lists) {}

    public function meant(string $domain): ?string
    {
        $providers = $this->lists->bigProviders();

        if (in_array($domain, $providers, true)) {
            return null;
        }

        foreach ($providers as $provider) {
            if (static::oneEditApart($domain, $provider)) {
                return $provider;
            }
        }

        return null;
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
